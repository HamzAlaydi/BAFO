<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers\AppV1;

use App\Modules\Billing\Actions\ReconcilePayment;
use App\Modules\Billing\Models\Payment;
use App\Modules\Billing\Services\Gateways\PaymentGatewayManager;
use App\Support\Auth\Actor;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `POST /billing/gateway-webhooks/{gateway}` (guest; the driver authenticates the call),
 * API.md §1.7. A verified call re-reads the payment from the gateway (never trusting the
 * body) and answers 200 `{}` whether or not anything changed, so a repeated delivery is a
 * no-op. It also re-reads a payment the gateway had failed, so money taken for it later is never
 * ignored (ReconcilePayment `$recheckFailed`). A call that cannot be authenticated is 400
 * `invalid_webhook`; an authentic call while the gateway is not configured is 503
 * `payments_unavailable` (the gateway retries later); an unknown gateway is 404.
 */
final class GatewayWebhookController extends BillingController
{
    public function __invoke(Request $request, string $gateway, PaymentGatewayManager $gateways, ReconcilePayment $reconcile): JsonResponse
    {
        if (! $gateways->has($gateway)) {
            throw new NotFoundHttpException;
        }

        $webhook = $gateways->driver($gateway)->parseWebhook($request);

        if ($webhook === null) {
            throw new ApiException('invalid_webhook', 'billing.errors.invalid_webhook', 400);
        }

        if (! $webhook->concernsPayment()) {
            return $this->ok(new stdClass);
        }

        $payment = Payment::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $webhook->reference)
            ->first();

        if ($payment !== null) {
            $reconcile->handle($payment, Actor::system(), recheckFailed: true);
        }

        return $this->ok(new stdClass);
    }
}
