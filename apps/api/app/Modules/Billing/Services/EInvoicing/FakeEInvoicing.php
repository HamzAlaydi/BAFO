<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\EInvoicing;

use App\Modules\Billing\Contracts\EInvoicing;
use App\Modules\Billing\Data\EInvoiceResult;
use App\Modules\Billing\Enums\EInvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use Illuminate\Support\Str;

/**
 * The `fake` e-invoicing provider (ARCHITECTURE §13.7, D18): every invoice is `cleared`, with
 * ZATCA-shaped identifiers and a real TLV QR payload built from the invoice's own snapshot.
 * Development and the demo only: EInvoicingManager refuses it in production.
 */
final class FakeEInvoicing implements EInvoicing
{
    public const string NAME = 'fake';

    public function issue(Invoice $invoice): EInvoiceResult
    {
        return new EInvoiceResult(
            status: EInvoiceStatus::Cleared,
            documentId: 'fake-'.$invoice->public_id,
            zatcaUuid: (string) Str::uuid(),
            qrPayload: ZatcaQr::forInvoice($invoice),
            provider: self::NAME,
        );
    }
}
