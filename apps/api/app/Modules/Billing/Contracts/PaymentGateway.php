<?php

declare(strict_types=1);

namespace App\Modules\Billing\Contracts;

use App\Modules\Billing\Data\CheckoutSession;
use App\Modules\Billing\Data\GatewayPaymentState;
use App\Modules\Billing\Data\GatewayWebhook;
use App\Modules\Billing\Models\Payment;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\Request;

/**
 * A payment gateway driver (ARCHITECTURE §13.6): `fake` (default), `paytabs` or `moyasar`.
 */
interface PaymentGateway
{
    /**
     * Whether the driver can take payments in this deployment (its keys are set; the fake driver
     * only outside production). Checkouts that need the gateway are refused with 503
     * `payments_unavailable` otherwise (PaymentGatewayManager::ensureAvailable()).
     */
    public function available(): bool;

    /**
     * Opens the hosted checkout for the payment. `$returnUrl` is the web page the payer's browser
     * comes back to (already allow-listed by CheckoutGuard).
     *
     * @throws ApiException gateway_error (502) or payments_unavailable (503)
     */
    public function createCheckout(Payment $payment, string $returnUrl): CheckoutSession;

    /**
     * The payment's state at the gateway now.
     *
     * @throws ApiException gateway_error (502) or payments_unavailable (503)
     */
    public function fetch(Payment $payment): GatewayPaymentState;

    /**
     * A verified webhook, or null when it cannot be authenticated (→ 400 invalid_webhook).
     */
    public function parseWebhook(Request $request): ?GatewayWebhook;
}
