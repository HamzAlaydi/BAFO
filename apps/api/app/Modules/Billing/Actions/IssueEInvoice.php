<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Contracts\EInvoicing;
use App\Modules\Billing\Data\EInvoiceResult;
use App\Modules\Billing\Enums\EInvoiceStatus;
use App\Modules\Billing\Events\InvoiceIssued;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\EInvoicing\EInvoicingNotConfigured;
use App\Modules\Billing\Services\EInvoicing\SellerProfile;
use App\Modules\Billing\Services\InvoiceDocument;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Actor;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileStorage;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Issues an invoice with the e-invoicing driver and renders its PDF (ARCHITECTURE §13.7
 * steps 2–4). Used after the invoice is created, by `billing:retry-einvoices` and by the
 * admin "Retry e-invoice".
 *
 * - generated (phase 1), cleared or reported: the ids and QR are stored, `billing::pdf.invoice`
 *   is rendered and saved (purpose `invoice_pdf`) and InvoiceIssued dispatched; `cleared_at` is
 *   set only when ZATCA accepted it (cleared/reported), never for a locally generated invoice;
 * - held (a `pending` result, or a driver that cannot run here such as `fake` in production):
 *   it stays `pending` with the reason in `einvoice_last_error`, a warning is logged, an
 *   `invoice.einvoice_held` audit entry is written when the reason changes, and no attempt is
 *   spent: `billing:retry-einvoices` issues it once the configuration is fixed;
 * - rejected or an error: `einvoice_status = rejected | failed`, attempts + 1, the error kept.
 *
 * The seller snapshot of an invoice that was never issued is refreshed from `bafo.billing.seller`
 * when it is not usable (SellerProfile), so fixing SELLER_* releases the held invoices.
 *
 * The driver is resolved per call, so a driver that cannot be resolved never prevents the
 * invoice row itself from being created (InvoicePayment).
 */
final readonly class IssueEInvoice
{
    public const int MAX_ATTEMPTS = 10;

    public function __construct(
        private Application $app,
        private InvoiceDocument $document,
        private FileStorage $files,
    ) {}

    public function handle(Invoice $invoice, Actor $actor): Invoice
    {
        return DB::transaction(function () use ($invoice, $actor): Invoice {
            /** @var Invoice $locked */
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->einvoice_status->isIssued()) {
                // Already issued: only a missing PDF is (re-)rendered.
                if ($locked->pdf_file_id === null) {
                    $this->storePdf($locked);
                }

                return $locked;
            }

            $this->refreshSeller($locked);

            try {
                /** @var EInvoicing $provider */
                $provider = $this->app->make(EInvoicing::class);
                $result = $provider->issue($locked);
            } catch (EInvoicingNotConfigured $e) {
                return $this->held($locked, $e->describe(), $actor);
            } catch (Throwable $e) {
                Log::warning('E-invoice issue failed.', ['invoice_id' => $locked->public_id, 'error' => $e->getMessage()]);

                return $this->failed($locked, EInvoiceStatus::Failed, $e->getMessage(), $actor);
            }

            if ($result->isHeld()) {
                return $this->held($locked, $result->error ?? 'pending', $actor, $result->provider);
            }

            if (! $result->isAccepted()) {
                return $this->failed($locked, EInvoiceStatus::Rejected, $result->error, $actor);
            }

            $this->issued($locked, $result);

            $this->storePdf($locked);

            AuditLogger::log('invoice.issued', $locked, meta: [
                'number' => $locked->number,
                'einvoice_provider' => $locked->einvoice_provider,
                'einvoice_status' => $locked->einvoice_status->value,
            ], actor: $actor, organizationId: $locked->organization_id);

            InvoiceIssued::dispatch($locked);

            return $locked;
        });
    }

    private function issued(Invoice $invoice, EInvoiceResult $result): void
    {
        $invoice->forceFill([
            'einvoice_status' => $result->status,
            'einvoice_provider' => $result->provider ?? $invoice->einvoice_provider,
            'einvoice_document_id' => $result->documentId,
            'zatca_uuid' => $result->zatcaUuid,
            'qr_payload' => $result->qrPayload,
            'einvoice_attempts' => $invoice->einvoice_attempts + 1,
            'einvoice_last_error' => null,
            'cleared_at' => $result->status->isAcceptedByZatca() ? CarbonImmutable::now() : null,
        ])->save();
    }

    /**
     * A seller snapshot that cannot carry a tax invoice (taken while SELLER_* was missing) is
     * replaced by the current configuration: the invoice was never issued, nothing printed it.
     */
    private function refreshSeller(Invoice $invoice): void
    {
        if (SellerProfile::problems($invoice->seller_snapshot, $this->app->isProduction()) === []) {
            return;
        }

        $current = InvoicePayment::sellerSnapshot();

        if ($current !== $invoice->seller_snapshot) {
            $invoice->forceFill(['seller_snapshot' => $current])->save();
        }
    }

    /**
     * Renders and stores the PDF. A rendering error does not undo the e-invoice: the PDF
     * endpoint answers 409 until `billing:retry-einvoices` renders it.
     */
    private function storePdf(Invoice $invoice): void
    {
        try {
            $pdf = $this->files->storeContents(
                $this->document->render($invoice),
                $invoice->number.'.pdf',
                'application/pdf',
                FilePurpose::InvoicePdf,
                $invoice->organization_id,
            );
            $invoice->forceFill(['pdf_file_id' => $pdf->id])->save();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Not issued because of the configuration: stays `pending` (retried, no attempt spent) and
     * is surfaced to ops through the log, the audit log and the invoice's last error.
     */
    private function held(Invoice $invoice, string $reason, Actor $actor, ?string $provider = null): Invoice
    {
        $reason = mb_substr($reason, 0, 2000);
        $changed = $invoice->einvoice_status !== EInvoiceStatus::Pending || $invoice->einvoice_last_error !== $reason;

        $invoice->forceFill([
            'einvoice_status' => EInvoiceStatus::Pending,
            'einvoice_provider' => $provider ?? $invoice->einvoice_provider,
            'einvoice_last_error' => $reason,
        ])->save();

        Log::warning('E-invoice held: the tax invoice is not issued until the e-invoicing configuration is fixed.', [
            'invoice_id' => $invoice->public_id,
            'number' => $invoice->number,
            'reason' => $reason,
        ]);

        if ($changed) {
            AuditLogger::log('invoice.einvoice_held', $invoice, meta: [
                'number' => $invoice->number,
                'reason' => $reason,
            ], actor: $actor, organizationId: $invoice->organization_id);
        }

        return $invoice;
    }

    private function failed(Invoice $invoice, EInvoiceStatus $status, ?string $error, Actor $actor): Invoice
    {
        $invoice->forceFill([
            'einvoice_status' => $status,
            'einvoice_attempts' => $invoice->einvoice_attempts + 1,
            'einvoice_last_error' => $error === null ? null : mb_substr($error, 0, 2000),
        ])->save();

        AuditLogger::log('invoice.einvoice_failed', $invoice, meta: [
            'einvoice_status' => $status->value,
            'attempts' => $invoice->einvoice_attempts,
        ], actor: $actor, organizationId: $invoice->organization_id);

        return $invoice;
    }
}
