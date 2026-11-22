<?php

declare(strict_types=1);

namespace App\Modules\Billing\Contracts;

use App\Modules\Billing\Data\EInvoiceResult;
use App\Modules\Billing\Models\Invoice;

/**
 * The ZATCA e-invoicing provider (ARCHITECTURE §13.7). Drivers (EInvoicingManager): `phase1`
 * (production default: ZATCA generation phase, QR generated locally, nothing sent to ZATCA) and
 * `fake` (development only, refused in production).
 */
interface EInvoicing
{
    /**
     * Issues the invoice: generates it (phase 1) or clears/reports it with the provider. Never
     * throws for a provider-side rejection (a `rejected` result with an error) or for missing
     * configuration (a `pending` result with an error: the invoice is held and retried).
     */
    public function issue(Invoice $invoice): EInvoiceResult;
}
