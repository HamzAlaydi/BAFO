<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Data\GatewayPaymentState;
use App\Modules\Billing\Enums\GatewayPaymentStatus;
use App\Modules\Billing\Enums\PaymentPurpose;
use App\Modules\Billing\Enums\PaymentStatus;
use App\Modules\Billing\Events\PaymentFailed;
use App\Modules\Billing\Events\PaymentSucceeded;
use App\Modules\Billing\Models\Payment;
use App\Modules\Billing\Services\PaymentFulfiller;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Actor;
use App\Support\Auth\CurrentActor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The single place a payment's outcome lands (ARCHITECTURE §13.1): the gateway webhook, the
 * verify endpoint, the fake page, the reconciler and the admin all call it. Under
 * `SELECT … FOR UPDATE` on the payment:
 *
 * - a terminal payment does not change, except a late paid confirmation: `expired → succeeded`
 *   always, and `failed → succeeded` when the caller re-read a payment the gateway itself had
 *   failed after its hosted checkout opened (`$afterGatewayFailure`, see mayStillBePaid()). The
 *   order is fulfilled if it still can be; otherwise the payment keeps the money on record with
 *   `needs_manual_review` and an error is logged for the admins;
 * - paid, with the exact amount and currency → `succeeded`, fulfil, redeem the coupon,
 *   PaymentSucceeded; any other amount or currency → `failed` (`amount_mismatch`), flagged
 *   `needs_manual_review` with what the gateway reported (a payment that had already failed
 *   only gets the flag and the code: no second PaymentFailed);
 * - failed → `failed`, the pending subscription is cancelled and the pending passes voided,
 *   PaymentFailed.
 *
 * After the commit, a fulfilled sponsorship payment publishes the competition or sends the
 * invitations it paid for (CompleteSponsorshipIntent).
 */
final readonly class HandleGatewayResult
{
    public const string AMOUNT_MISMATCH = 'amount_mismatch';

    public function __construct(
        private PaymentFulfiller $fulfiller,
        private CompleteSponsorshipIntent $completeSponsorship,
    ) {}

    /**
     * A payment the gateway itself failed (declined, cancelled, voided …) after its hosted checkout
     * opened, so the gateway may still report money for it later, e.g. the payer retried on the
     * same hosted page. Not a checkout that never opened (no gateway reference), not a zero total
     * (`internal:`), not an amount mismatch (already flagged for review).
     */
    public static function mayStillBePaid(Payment $payment): bool
    {
        $reference = (string) $payment->gateway_reference;

        return $payment->status === PaymentStatus::Failed
            && $reference !== ''
            && ! str_starts_with($reference, 'internal:')
            && $payment->failure_code !== self::AMOUNT_MISMATCH;
    }

    /**
     * @param  bool  $afterGatewayFailure  the caller re-read a failed payment from the gateway
     *                                     (ReconcilePayment on an authentic webhook or callback):
     *                                     a paid answer is then a late confirmation
     */
    public function handle(Payment $payment, GatewayPaymentState $state, ?Actor $actor = null, ?string $manualReference = null, bool $afterGatewayFailure = false): Payment
    {
        $actor ??= CurrentActor::get();

        /** @var array{0: Payment, 1: bool} $result */
        $result = DB::transaction(function () use ($payment, $state, $actor, $manualReference, $afterGatewayFailure): array {
            /** @var Payment $locked */
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $now = CarbonImmutable::now();
            $late = $locked->status === PaymentStatus::Expired
                || ($afterGatewayFailure && self::mayStillBePaid($locked));

            if ($state->status === GatewayPaymentStatus::Pending
                || ($locked->status->isTerminal() && ! $late)
                || ($late && $state->status !== GatewayPaymentStatus::Paid)) {
                return [$locked, false];
            }

            if ($late && $locked->status === PaymentStatus::Failed) {
                // The gateway failed this payment and now reports money for it: never ignored.
                Log::error('Gateway reported a payment it had failed as paid; applying it as a late confirmation.', [
                    'payment_id' => $locked->public_id,
                    'failure_code' => $locked->failure_code,
                    'gateway_minor' => $state->amountMinor,
                    'gateway_currency' => $state->currency,
                ]);
            }

            if ($state->status === GatewayPaymentStatus::Paid) {
                if ($state->amountMinor !== $locked->total_minor || strtoupper((string) $state->currency) !== $locked->currency) {
                    // The gateway took money, but not this payment's amount: nothing is fulfilled and
                    // the admins resolve it (refund in the gateway dashboard).
                    $locked->metadata = [
                        ...$locked->metadata,
                        'needs_manual_review' => true,
                        'gateway_amount_minor' => $state->amountMinor,
                        'gateway_currency' => $state->currency,
                    ];
                    Log::error('Gateway reported a paid amount that does not match the payment; manual review needed.', [
                        'payment_id' => $locked->public_id,
                        'expected_minor' => $locked->total_minor,
                        'expected_currency' => $locked->currency,
                        'gateway_minor' => $state->amountMinor,
                        'gateway_currency' => $state->currency,
                    ]);

                    if ($locked->status === PaymentStatus::Failed) {
                        // Already failed and abandoned: record the review, without a second PaymentFailed.
                        $locked->forceFill(['failure_code' => self::AMOUNT_MISMATCH])->save();

                        return [$locked, false];
                    }

                    $this->fail($locked, self::AMOUNT_MISMATCH, null, $now, $actor);

                    return [$locked, false];
                }

                return [$locked, $this->succeed($locked, $now, $actor, $manualReference, $late)];
            }

            $this->fail($locked, $state->failureCode ?? 'declined', $state->failureMessage, $now, $actor);

            return [$locked, false];
        });

        [$payment, $fulfilled] = $result;

        if ($fulfilled && $payment->purpose === PaymentPurpose::Sponsorship) {
            $this->completeSponsorship->handle($payment);
        }

        return $payment->refresh();
    }

    private function succeed(Payment $payment, CarbonImmutable $now, Actor $actor, ?string $manualReference, bool $late): bool
    {
        $from = $payment->status;
        $payment->forceFill([
            'status' => PaymentStatus::Succeeded,
            'paid_at' => $now,
            'failure_code' => null,
            'failure_message' => null,
            'manual_reference' => $manualReference ?? $payment->manual_reference,
        ]);

        $fulfilled = $this->fulfiller->fulfil($payment, $now);

        if (! $fulfilled) {
            // A late confirmation whose order was already abandoned: keep the money on record and
            // let the admins resolve it (ARCHITECTURE §6.4 `expired → succeeded`, and `failed →
            // succeeded` after a gateway failure). Money without delivery: an error, not a warning.
            $payment->metadata = [...$payment->metadata, 'needs_manual_review' => true];
            Log::error('Payment succeeded but could not be fulfilled; manual review needed.', [
                'payment_id' => $payment->public_id,
                'late' => $late,
                'from' => $from->value,
            ]);
        }

        $payment->save();
        $this->fulfiller->redeemCoupon($payment, $now);

        AuditLogger::log('payment.succeeded', $payment, ['status' => ['from' => $from->value, 'to' => PaymentStatus::Succeeded->value]], [
            'total_minor' => $payment->total_minor,
            'late' => $late,
            'manual_reference' => $manualReference,
        ], $actor, $payment->organization_id);

        PaymentSucceeded::dispatch($payment);

        return $fulfilled;
    }

    private function fail(Payment $payment, string $code, ?string $message, CarbonImmutable $now, Actor $actor): void
    {
        $from = $payment->status;
        $payment->forceFill([
            'status' => PaymentStatus::Failed,
            'failed_at' => $now,
            'failure_code' => mb_substr($code, 0, 60),
            'failure_message' => $message === null ? null : mb_substr($message, 0, 500),
        ])->save();

        $this->fulfiller->abandon($payment, $now);

        AuditLogger::log('payment.failed', $payment, ['status' => ['from' => $from->value, 'to' => PaymentStatus::Failed->value]], [
            'failure_code' => $code,
        ], $actor, $payment->organization_id);

        PaymentFailed::dispatch($payment);
    }
}
