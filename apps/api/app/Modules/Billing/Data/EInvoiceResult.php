<?php

declare(strict_types=1);

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\EInvoiceStatus;

/**
 * The e-invoicing provider's answer (ARCHITECTURE §13.7):
 * `{status: generated|cleared|reported|pending|rejected, documentId?, zatcaUuid?, qrPayload?, error?, provider?}`.
 *
 * - `generated`, `cleared`, `reported`: the invoice is issued (QR stored, PDF rendered);
 * - `pending`: held, nothing was issued (a configuration problem such as a missing seller VAT
 *   number); `error` says why and the invoice is retried without spending an attempt;
 * - `rejected`: the provider refused it (`error`).
 *
 * `provider` is the driver name recorded in `invoices.einvoice_provider`.
 */
final readonly class EInvoiceResult
{
    public function __construct(
        public EInvoiceStatus $status,
        public ?string $documentId = null,
        public ?string $zatcaUuid = null,
        public ?string $qrPayload = null,
        public ?string $error = null,
        public ?string $provider = null,
    ) {}

    /** A tax-invoice document exists (generated locally or accepted by ZATCA). */
    public function isAccepted(): bool
    {
        return $this->status->isIssued();
    }

    /** Held for configuration: nothing issued, retried later. */
    public function isHeld(): bool
    {
        return $this->status === EInvoiceStatus::Pending;
    }
}
