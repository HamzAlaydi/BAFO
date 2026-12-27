<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\EInvoicing;

use App\Modules\Billing\Contracts\EInvoicing;
use App\Modules\Billing\Data\EInvoiceResult;
use App\Modules\Billing\Enums\EInvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use Illuminate\Contracts\Foundation\Application;

/**
 * The `phase1` e-invoicing driver: ZATCA phase 1 (generation). BAFO generates the tax invoice
 * itself: the QR (TLV tags 1–5, ZatcaQr) is stored and drawn on the PDF. Nothing is sent to
 * ZATCA, so the status is `generated`, never `cleared` or `reported`, and there is no provider
 * document id or ZATCA UUID.
 *
 * Without a usable seller (SellerProfile: no VAT number, an invalid one, or the shipped
 * placeholders in production) the invoice is not issued: the result is `pending` with the reason,
 * and IssueEInvoice holds it until the seller configuration is fixed.
 *
 * Phase 2 (integration: UBL 2.1 XML, CSID signature, hash chain, clearance/reporting) needs a
 * provider driver; see docs/build/PRODUCTION_READINESS.json.
 */
final readonly class Phase1EInvoicing implements EInvoicing
{
    public const string NAME = 'phase1';

    public function __construct(private Application $app) {}

    public function issue(Invoice $invoice): EInvoiceResult
    {
        $problems = SellerProfile::problems($invoice->seller_snapshot, $this->app->isProduction());

        if ($problems !== []) {
            return new EInvoiceResult(
                status: EInvoiceStatus::Pending,
                error: SellerProfile::describe($problems),
                provider: self::NAME,
            );
        }

        return new EInvoiceResult(
            status: EInvoiceStatus::Generated,
            qrPayload: ZatcaQr::forInvoice($invoice),
            provider: self::NAME,
        );
    }
}
