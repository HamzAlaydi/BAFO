<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Enums\GatewayPaymentStatus;
use App\Modules\Billing\Enums\PaymentStatus;
use App\Modules\Billing\Models\Payment;
use App\Modules\Billing\Services\Gateways\PaymentGatewayManager;
use App\Modules\Billing\Services\PaymentFulfiller;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Actor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Asks the gateway about one payment and applies the answer (ARCHITECTURE §12
 * `billing:reconcile-payments`, §16 "Reconcile now", and `POST …/payments/{id}/verify`):
 *
 * - paid or failed → HandleGatewayResult;
 * - still not paid after `expires_at` → `expired` (`failure_code = expired`), with the pending
 *   subscription cancelled and the pending passes voided; flagged `needs_manual_review` when the
 *   gateway still holds an authorised transaction for its own review (PayTabs `H`);
 * - an expired payment the gateway now reports paid → the late confirmation;
 * - with `$recheckFailed` (an authentic gateway webhook or callback): also a payment the gateway
 *   itself failed after its checkout opened (HandleGatewayResult::mayStillBePaid()), so money
 *   taken for it later is applied as a late confirmation (fulfilled if still possible, otherwise
 *   `needs_manual_review` and an error log) instead of being ignored.
 *
 * Any other settled payment is returned untouched, without a gateway call.
 */
final readonly class ReconcilePayment
{
    public function __construct(
        private PaymentGatewayManager $gateways,
        private HandleGatewayResult $handleResult,
        private PaymentFulfiller $fulfiller,
    ) {}

    public function handle(Payment $payment, Actor $actor, bool $recheckFailed = false): Payment
    {
        $afterGatewayFailure = $recheckFailed && HandleGatewayResult::mayStillBePaid($payment);

        if (! $afterGatewayFailure && ! in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Expired], true)) {
            return $payment;
        }

        $state = $this->gateways->for($payment)->fetch($payment);

        // An expired or gateway-failed payment only changes on a late confirmation (§6.4
        // `expired → succeeded`).
        if ($payment->status !== PaymentStatus::Pending) {
            return $state->status === GatewayPaymentStatus::Paid
                ? $this->handleResult->handle($payment, $state, $actor, afterGatewayFailure: $afterGatewayFailure)
                : $payment;
        }

        if ($state->status !== GatewayPaymentStatus::Pending) {
            return $this->handleResult->handle($payment, $state, $actor);
        }

        if ($payment->expires_at->greaterThan(CarbonImmutable::now())) {
            return $payment;
        }

        return $this->expire($payment, $actor, $state->onHold);
    }

    /**
     * `$heldByGateway`: the gateway still holds an authorised transaction for its own review (PayTabs
     * `H`). The order is released like any expiry, but the payment is flagged for review: money
     * taken once the gateway accepts the transaction comes back as a late confirmation (Reconcile
     * now, or the gateway's callback).
     */
    private function expire(Payment $payment, Actor $actor, bool $heldByGateway = false): Payment
    {
        return DB::transaction(function () use ($payment, $actor, $heldByGateway): Payment {
            /** @var Payment $locked */
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($locked->status !== PaymentStatus::Pending) {
                return $locked;
            }

            $now = CarbonImmutable::now();
            $locked->forceFill(['status' => PaymentStatus::Expired, 'failure_code' => 'expired']);

            if ($heldByGateway) {
                $locked->metadata = [...$locked->metadata, 'needs_manual_review' => true, 'gateway_on_hold' => true];
                Log::error('Payment expired while the gateway holds an authorised transaction for review; accept or reject it at the gateway, then Reconcile now.', [
                    'payment_id' => $locked->public_id,
                    'gateway' => $locked->gateway,
                    'gateway_reference' => $locked->gateway_reference,
                ]);
            }

            $locked->save();
            $this->fulfiller->abandon($locked, $now);

            AuditLogger::log('payment.expired', $locked, [
                'status' => ['from' => PaymentStatus::Pending->value, 'to' => PaymentStatus::Expired->value],
            ], actor: $actor, organizationId: $locked->organization_id);

            return $locked;
        });
    }
}
