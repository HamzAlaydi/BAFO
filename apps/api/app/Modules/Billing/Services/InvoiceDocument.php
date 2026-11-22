<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Enums\InvoiceType;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Billing\Services\EInvoicing\SellerProfile;
use App\Support\Money\Money;
use App\Support\Pdf\PdfRenderer;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Invoice numbers and the tax-invoice PDF (ARCHITECTURE §5.7, §13.7):
 *
 * - numbers come from `invoice_number_seq`: `BAFO-INV-{YYYY Riyadh}-{nextval padded to 6}`;
 * - the PDF is `billing::pdf.invoice` rendered through PdfRenderer, Arabic and English side by
 *   side, with the ZATCA QR image drawn from `qr_payload` (chillerlan/php-qrcode). An invoice
 *   with a payload is never rendered without its QR: a QR error fails the rendering, and
 *   IssueEInvoice / `billing:retry-einvoices` render it again later;
 * - a credit note is titled «إشعار دائن / Credit note» and names the original invoice (number
 *   and issue date), never «فاتورة ضريبية / Tax invoice»;
 * - the seller's name in each column falls back to the other language when one is empty
 *   (SellerProfile::name(), SellerProfile::englishName()).
 */
final readonly class InvoiceDocument
{
    public const string TIMEZONE = 'Asia/Riyadh';

    public function __construct(private PdfRenderer $pdf) {}

    public function nextNumber(int $year): string
    {
        $row = DB::selectOne("select nextval('invoice_number_seq') as n");
        $next = is_object($row) && isset($row->n) && is_numeric($row->n) ? (int) $row->n : 0;

        return sprintf('BAFO-INV-%d-%06d', $year, $next);
    }

    public function render(Invoice $invoice): string
    {
        $invoice->loadMissing('lines');
        $creditNote = $invoice->type === InvoiceType::CreditNote;
        $original = $creditNote ? $invoice->loadMissing('originalInvoice')->originalInvoice : null;

        return $this->pdf->render('billing::pdf.invoice', [
            'invoice' => $invoice,
            'credit_note' => $creditNote,
            'original' => $original === null ? null : [
                'number' => $original->number,
                'issue_date' => $original->issue_date->format('Y-m-d'),
            ],
            'seller' => $invoice->seller_snapshot,
            'seller_name' => [
                'ar' => SellerProfile::name($invoice->seller_snapshot),
                'en' => SellerProfile::englishName($invoice->seller_snapshot),
            ],
            'buyer' => $invoice->buyer_snapshot,
            'lines' => $invoice->lines->map(static fn (InvoiceLine $line): array => [
                'description_ar' => $line->description['ar'] ?? '',
                'description_en' => $line->description['en'] ?? '',
                'quantity' => $line->quantity,
                'unit_price' => self::amount($line->unit_price_minor),
                'net' => self::amount($line->net_minor),
            ])->all(),
            'amounts' => [
                'subtotal' => self::amount($invoice->subtotal_minor),
                'discount' => self::amount($invoice->discount_minor),
                'taxable' => self::amount($invoice->subtotal_minor - $invoice->discount_minor),
                'vat' => self::amount($invoice->vat_minor),
                'total' => self::amount($invoice->total_minor),
            ],
            'vat_percent' => rtrim(rtrim(number_format($invoice->vat_rate_bp / 100, 2, '.', ''), '0'), '.'),
            'issued_at' => $invoice->issued_at->setTimezone(self::TIMEZONE)->format('Y-m-d H:i'),
            'qr_image' => $invoice->qr_payload === null || $invoice->qr_payload === '' ? null : $this->qrImage($invoice->qr_payload),
        ], 'ar');
    }

    /**
     * Both display formats of CONVENTIONS §9.2 (the PDF shows Arabic and English side by side).
     *
     * @return array{ar: string, en: string}
     */
    private static function amount(int $minor): array
    {
        return ['ar' => Money::format($minor, 'ar'), 'en' => Money::format($minor, 'en')];
    }

    /**
     * A data URI of the QR image of the payload (PNG with GD, else SVG), error correction M so a
     * printed copy still scans.
     *
     * @throws RuntimeException when the image cannot be produced
     */
    public function qrImage(string $payload): string
    {
        try {
            $options = new QROptions([
                'outputType' => extension_loaded('gd') ? QROutputInterface::GDIMAGE_PNG : QROutputInterface::MARKUP_SVG,
                'outputBase64' => true,
                'eccLevel' => EccLevel::M,
                'scale' => 4,
            ]);

            $image = (new QRCode($options))->render($payload);
        } catch (Throwable $e) {
            throw new RuntimeException('The invoice QR image could not be rendered.', previous: $e);
        }

        if (! is_string($image) || ! str_starts_with($image, 'data:image/')) {
            throw new RuntimeException('The invoice QR image could not be rendered.');
        }

        return $image;
    }
}
