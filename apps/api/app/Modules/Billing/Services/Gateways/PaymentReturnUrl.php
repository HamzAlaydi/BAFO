<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Gateways;

use App\Modules\Billing\Models\Payment;

/**
 * Where the payer's browser comes back after a hosted checkout (CONVENTIONS §4.3 "Payment
 * return"): the web page given as `return_url` (allow-listed by CheckoutGuard against
 * BILLING_ALLOWED_RETURN_ORIGINS), with `payment={public_id}` added. The return page reads only
 * that parameter, polls `GET /billing/payments/{id}` and then calls `verify`; nothing the
 * gateway adds to the URL is trusted.
 *
 * `$trailing` parameters go after `payment`. A gateway that appends its own query with a second
 * `?` instead of `&` (`…?payment=X&gateway=moyasar?id=…&status=…`) then only changes the last
 * trailing value, never `payment`.
 */
final class PaymentReturnUrl
{
    /**
     * @param  array<string, string>  $trailing
     */
    public static function for(Payment $payment, ?string $returnUrl = null, array $trailing = []): string
    {
        $returnUrl ??= $payment->return_url;
        [$base, $fragment] = array_pad(explode('#', $returnUrl, 2), 2, null);
        $url = $base.(str_contains($base, '?') ? '&' : '?').http_build_query(['payment' => $payment->public_id] + $trailing);

        return $fragment === null ? $url : $url.'#'.$fragment;
    }
}
