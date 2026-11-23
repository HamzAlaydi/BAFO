<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Notifications;

use App\Modules\Billing\Http\Resources\InvoiceResource;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Notifications\Enums\NotificationType;
use App\Support\Files\FileStorage;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * `invoice.issued` (ARCHITECTURE §11.3). The mail carries the invoice PDF as an attachment, so
 * the customer has the tax invoice even where the invoice pages are hidden (release scope `core`
 * hides W34–W35, RELEASE_SCOPE §1.5). When the PDF cannot be read, the mail goes out without it
 * and points to the dashboard instead (the PDF endpoint stays reachable in every scope).
 */
final class InvoiceIssuedNotification extends BafoNotification
{
    private bool $pdfAttached = false;

    public static function type(): NotificationType
    {
        return NotificationType::InvoiceIssued;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $pdf = $this->invoicePdf();
        $this->pdfAttached = $pdf !== null;
        $mail = parent::toMail($notifiable);

        if ($pdf !== null) {
            $mail->attachData($pdf['bytes'], $pdf['name'], ['mime' => 'application/pdf']);
        }

        return $mail;
    }

    protected function mailLines(string $locale): array
    {
        return [self::line(
            $this->pdfAttached ? 'notifications.invoice_issued.mail_attached_hint' : 'notifications.invoice_issued.mail_download_hint',
            [],
            $locale,
        )];
    }

    /**
     * @return array{bytes: string, name: string}|null
     */
    private function invoicePdf(): ?array
    {
        $invoice = Invoice::query()->with('pdfFile')->where('public_id', $this->subject->id)->first();

        if ($invoice === null || $invoice->pdfFile === null || ! InvoiceResource::pdfAvailable($invoice)) {
            return null;
        }

        $bytes = app(FileStorage::class)->contents($invoice->pdfFile);

        return $bytes === null ? null : ['bytes' => $bytes, 'name' => $invoice->number.'.pdf'];
    }
}
