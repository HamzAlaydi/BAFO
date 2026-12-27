<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Data\GatewayPaymentState;
use App\Modules\Billing\Enums\PaymentStatus;
use App\Modules\Billing\Models\Payment;
use App\Modules\Billing\Services\Gateways\FakePaymentGateway;
use App\Modules\Billing\Services\Gateways\PaymentGatewayManager;
use App\Support\Auth\Actor;
use App\Support\Exceptions\ApiException;

/**
 * The after-commit half of checkout creation (ARCHITECTURE §13.1 steps 2–4):
 *
 * - a zero total (e.g. covered by a voucher) is fulfilled at once without the gateway: status
 *   `succeeded`, gateway `fake`, reference `internal:{public_id}`, no redirect;
 * - otherwise `PaymentGateway::createCheckout()` gives the reference and the hosted page URL. A
 *   gateway error fails the payment (its pending rows are released) and is rethrown.
 *
 * replayFor() is the checkout actions' `Idempotency-Key` lookup.
 */
final readonly class OpenGatewayCheckout
{
    public function __construct(
        private PaymentGatewayManager $gateways,
        private HandleGatewayResult $handleResult,
    ) {}

    /**
     * The payment an `Idempotency-Key` replay of a checkout returns, or null to create a new one.
     *
     * A payment whose hosted checkout never opened (the gateway call failed: 502 `gateway_error`
     * or 503 `payments_unavailable`, no gateway reference) gives its key up: the idempotency
     * middleware does not store 5xx answers, so the client retries with the same key, and that
     * retry must open a new checkout rather than replay the failure. Any other payment with the
     * key (pending, paid, declined …) is replayed as it is.
     */
    public function replayFor(int $organizationId, string $idempotencyKey): ?Payment
    {
        $existing = Payment::query()
            ->where('organization_id', $organizationId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing === null || ! self::neverOpened($existing)) {
            return $existing;
        }

        $existing->forceFill([
            'idempotency_key' => null,
            'metadata' => [...$existing->metadata, 'released_idempotency_key' => $idempotencyKey],
        ])->save();

        return null;
    }

    /**
     * Failed before the gateway gave it a reference: nothing can ever be paid on it.
     */
    public static function neverOpened(Payment $payment): bool
    {
        return $payment->status === PaymentStatus::Failed
            && ($payment->gateway_reference === null || $payment->gateway_reference === '')
            && in_array($payment->failure_code, ['gateway_error', PaymentGatewayManager::UNAVAILABLE], true);
    }

    public function handle(Payment $payment, Actor $actor): Payment
    {
        if ($payment->total_minor === 0) {
            $payment->forceFill([
                'gateway' => FakePaymentGateway::NAME,
                'gateway_reference' => 'internal:'.$payment->public_id,
            ])->save();

            return $this->handleResult->handle($payment, GatewayPaymentState::paid(0, $payment->currency), $actor);
        }

        try {
            $session = $this->gateways->for($payment)->createCheckout($payment, $payment->return_url);
        } catch (ApiException $e) {
            $this->handleResult->handle($payment, GatewayPaymentState::failed($e->errorCode), $actor);

            throw $e;
        }

        $payment->forceFill([
            'gateway_reference' => $session->reference,
            'redirect_url' => $session->redirectUrl,
        ])->save();

        return $payment;
    }
}
