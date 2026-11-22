<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\EInvoicing;

use App\Support\Exceptions\ApiException;

/**
 * 503 `einvoicing_not_configured`: the configured e-invoicing driver cannot be used here: the
 * `fake` driver in production (`refused`, like PaymentGatewayManager refuses the fake gateway) or
 * an unknown driver name (`unknown`). IssueEInvoice holds the invoice as `pending` with this
 * message instead of issuing it.
 */
final class EInvoicingNotConfigured extends ApiException
{
    public const string REFUSED = 'refused';

    public const string UNKNOWN = 'unknown';

    public function __construct(public readonly string $driver, public readonly string $reason = self::REFUSED)
    {
        parent::__construct(
            'einvoicing_not_configured',
            messageKey: 'billing.errors.einvoicing_not_configured',
            status: 503,
            details: ['driver' => $driver, 'reason' => $reason],
        );
    }

    /** The held-invoice message (app locale) stored in `einvoice_last_error`. */
    public function describe(): string
    {
        $message = __('billing.einvoicing.held.driver_'.$this->reason, ['driver' => $this->driver]);

        return is_string($message) ? $message : 'einvoicing_not_configured';
    }
}
