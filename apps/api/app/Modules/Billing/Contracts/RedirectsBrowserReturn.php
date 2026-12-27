<?php

declare(strict_types=1);

namespace App\Modules\Billing\Contracts;

use Illuminate\Http\Request;

/**
 * A payment gateway that sends the payer's browser back to this API, not to the web app
 * (ARCHITECTURE §13.6). PayTabs does this because it returns with a form POST, which a web page
 * cannot take. `GET|POST /billing/gateway-returns/{gateway}` then answers 303 to the target, so the
 * browser lands on the web return page with a plain GET.
 */
interface RedirectsBrowserReturn
{
    /**
     * The web page to send the browser to: the payment's own return page, already allow-listed by
     * CheckoutGuard. Null when the call cannot be authenticated (→ 400 invalid_webhook).
     */
    public function browserReturnTarget(Request $request): ?string;
}
