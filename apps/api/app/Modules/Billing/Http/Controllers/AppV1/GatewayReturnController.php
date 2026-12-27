<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers\AppV1;

use App\Modules\Billing\Contracts\RedirectsBrowserReturn;
use App\Modules\Billing\Services\Gateways\PaymentGatewayManager;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET|POST /billing/gateway-returns/{gateway}` (guest; the driver authenticates the call),
 * API.md §1.7. This is where the payer's browser lands after the hosted page of a gateway that
 * returns to the API (RedirectsBrowserReturn: PayTabs, which sends a form POST). It answers 303 to
 * the payment's web return page. Nothing posted is trusted or stored: the return page polls the
 * payment and calls `verify`, which re-reads it from the gateway. An unsigned or tampered call is
 * 400 `invalid_webhook`. A gateway without a browser return (fake, moyasar) or an unknown gateway
 * is 404.
 */
final class GatewayReturnController extends BillingController
{
    public function __invoke(Request $request, string $gateway, PaymentGatewayManager $gateways): RedirectResponse
    {
        // Checked on the class, before resolving: the fake driver refuses to resolve in production.
        if (! $gateways->has($gateway) || ! is_subclass_of(PaymentGatewayManager::DRIVERS[$gateway], RedirectsBrowserReturn::class)) {
            throw new NotFoundHttpException;
        }

        $driver = $gateways->driver($gateway);
        $target = $driver instanceof RedirectsBrowserReturn ? $driver->browserReturnTarget($request) : null;

        if ($target === null) {
            throw new ApiException('invalid_webhook', 'billing.errors.invalid_webhook', 400);
        }

        return new RedirectResponse($target, 303);
    }
}
