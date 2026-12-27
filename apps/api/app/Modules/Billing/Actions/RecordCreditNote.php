<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Enums\EInvoiceStatus;
use App\Modules\Billing\Enums\InvoiceType;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Billing\Services\EInvoicing\SellerProfile;
use App\Modules\Billing\Services\EInvoicing\ZatcaQr;
use App\Modules\Billing\Services\InvoiceDocument;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Actor;
use App\Support\Exceptions\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Admin "Record credit note" (ARCHITECTURE §13.7, §16): the MVP issues credit notes in the
 * e-invoicing provider's portal; this records one against a tax invoice, with the provider's
 * document reference. Automatic credit notes are out of scope (§18).
 *
 * CONTRACT-GAP: the contract does not say how much a credit note covers; the MVP records a full
 * credit of the original invoice (lines and amounts copied), once per invoice.
 *
 * - Only an issued tax invoice can be credited (409 `invalid_state_transition`): a pending (held),
 *   rejected or failed invoice was never a tax invoice, and would otherwise be issued after it was
 *   credited.
 * - Original accepted by ZATCA (cleared/reported): the note is `reported` (the provider reported
 *   it).
 * - Original generated locally (ZATCA phase 1): nothing was reported to ZATCA, so BAFO generates
 *   the note itself like the invoice: `generated`, with its own QR (ZatcaQr, tags 1–5 of the
 *   note), and only with a usable seller (SellerProfile, the same checks as the phase1 driver;
 *   503 `einvoicing_not_configured` otherwise).
 *
 * The note's PDF (`billing::pdf.invoice`, titled as a credit note with the original invoice's
 * number and date) is rendered right away through IssueEInvoice; a rendering error leaves it to
 * `billing:retry-einvoices`.
 */
final readonly class RecordCreditNote
{
    public function __construct(
        private Application $app,
        private InvoiceDocument $document,
        private IssueEInvoice $issueEInvoice,
    ) {}

    public function handle(Invoice $original, string $providerDocumentId, Actor $actor): Invoice
    {
        $reference = trim($providerDocumentId);

        if ($reference === '') {
            $message = __('billing.validation.reference_required');

            throw ValidationException::withMessages(['reference' => [is_string($message) ? $message : 'reference']]);
        }

        $note = DB::transaction(function () use ($original, $reference, $actor): Invoice {
            /** @var Invoice $locked */
            $locked = Invoice::query()->lockForUpdate()->findOrFail($original->id);

            if ($locked->type !== InvoiceType::TaxInvoice || $locked->creditNotes()->exists()) {
                throw new ApiException('invalid_state_transition', status: 409, details: ['status' => $locked->type->value]);
            }

            if (! $locked->einvoice_status->isIssued()) {
                throw new ApiException(
                    'invalid_state_transition',
                    messageKey: 'billing.errors.credit_note_not_issued',
                    status: 409,
                    details: ['einvoice_status' => $locked->einvoice_status->value],
                );
            }

            $reported = $locked->einvoice_status->isAcceptedByZatca();

            if (! $reported) {
                $problems = SellerProfile::problems($locked->seller_snapshot, $this->app->isProduction());

                if ($problems !== []) {
                    throw new ApiException(
                        'einvoicing_not_configured',
                        messageKey: SellerProfile::describe($problems),
                        status: 503,
                        details: ['problems' => $problems],
                    );
                }
            }

            $now = CarbonImmutable::now()->setTimezone(InvoiceDocument::TIMEZONE);

            $note = Invoice::query()->create([
                'number' => $this->document->nextNumber((int) $now->format('Y')),
                'organization_id' => $locked->organization_id,
                'payment_id' => null,
                'type' => InvoiceType::CreditNote,
                'original_invoice_id' => $locked->id,
                'issue_date' => $now->toDateString(),
                'supply_date' => $locked->supply_date->toDateString(),
                'currency' => $locked->currency,
                'subtotal_minor' => $locked->subtotal_minor,
                'discount_minor' => $locked->discount_minor,
                'vat_minor' => $locked->vat_minor,
                'total_minor' => $locked->total_minor,
                'vat_rate_bp' => $locked->vat_rate_bp,
                'seller_snapshot' => $locked->seller_snapshot,
                'buyer_snapshot' => $locked->buyer_snapshot,
                'einvoice_provider' => $locked->einvoice_provider,
                'einvoice_status' => $reported ? EInvoiceStatus::Reported : EInvoiceStatus::Generated,
                'einvoice_document_id' => mb_substr($reference, 0, 120),
                'issued_at' => $now,
                'cleared_at' => $reported ? $now : null,
            ]);

            if (! $reported) {
                $note->forceFill(['qr_payload' => ZatcaQr::forInvoice($note)])->save();
            }

            $locked->lines->each(static function (InvoiceLine $line) use ($note): void {
                $note->lines()->create([
                    'description' => $line->description,
                    'quantity' => $line->quantity,
                    'unit_price_minor' => $line->unit_price_minor,
                    'net_minor' => $line->net_minor,
                ]);
            });

            AuditLogger::log('invoice.credit_note_recorded', $note, meta: [
                'original' => $locked->number,
                'reference' => $reference,
                'einvoice_status' => $note->einvoice_status->value,
            ], actor: $actor, organizationId: $locked->organization_id);

            return $note;
        });

        // An issued document: IssueEInvoice only renders and stores its PDF.
        return $this->issueEInvoice->handle($note, $actor);
    }
}
