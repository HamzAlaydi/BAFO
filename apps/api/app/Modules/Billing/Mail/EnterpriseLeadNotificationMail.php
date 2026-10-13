<?php

declare(strict_types=1);

namespace App\Modules\Billing\Mail;

use App\Modules\Billing\Models\EnterpriseLead;
use App\Modules\Billing\Services\EnterpriseLeadSummary;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The internal announcement of a new enterprise lead to `sales.leads_notify_email`
 * (FEEDBACK_R1 §11.2), with every submitted field and a link to the ops panel.
 */
final class EnterpriseLeadNotificationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public readonly EnterpriseLead $lead, string $mailLocale = 'ar')
    {
        $this->locale($mailLocale);
        $this->onQueue('mail');
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->phrase('subject', [
            'company' => $this->lead->company_name ?? $this->lead->email,
        ]));
    }

    public function content(): Content
    {
        $panel = rtrim((string) config('app.url'), '/').'/admin/enterprise-leads';

        return new Content(markdown: 'billing::mail.enterprise-lead', with: [
            'heading' => $this->phrase('heading'),
            'intro' => $this->phrase('intro'),
            'summaryHeading' => $this->phrase('summary_heading'),
            'rows' => EnterpriseLeadSummary::rows($this->lead, (string) $this->locale),
            'outro' => null,
            'actionText' => $this->phrase('action'),
            'actionUrl' => $panel,
            'footerReason' => self::footer('footer_reason_leads', (string) $this->locale),
        ]);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function phrase(string $key, array $replace = []): string
    {
        $text = __('billing.mail.enterprise_lead_internal.'.$key, $replace, (string) $this->locale);

        return is_string($text) ? $text : $key;
    }

    private static function footer(string $key, string $locale): string
    {
        $text = __('notifications.mail.'.$key, [], $locale);

        return is_string($text) ? $text : $key;
    }
}
