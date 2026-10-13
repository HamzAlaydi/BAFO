<?php

declare(strict_types=1);

namespace App\Modules\Billing\Mail;

use App\Modules\Billing\Models\EnterpriseLead;
use App\Modules\Billing\Services\EnterpriseLeadSummary;
use App\Support\Settings\Settings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * «استلمنا طلب عرض السعر — بافو» (FEEDBACK_R1 §11.2): the confirmation to the requester, in the
 * language of the request, with the submitted fields and the support contacts.
 */
final class EnterpriseLeadReceivedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public readonly EnterpriseLead $lead, string $mailLocale)
    {
        $this->locale($mailLocale);
        $this->onQueue('mail');
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->phrase('subject'));
    }

    public function content(): Content
    {
        $locale = (string) $this->locale;
        $support = app(Settings::class)->get('app.support', []);
        $support = is_array($support) ? $support : [];
        $contacts = array_values(array_filter([
            is_string($support['email'] ?? null) ? $support['email'] : '',
            is_string($support['phone'] ?? null) ? $support['phone'] : '',
        ], static fn (string $value): bool => $value !== ''));

        return new Content(markdown: 'billing::mail.enterprise-lead', with: [
            'heading' => $this->lead->contact_name !== null && $this->lead->contact_name !== ''
                ? $this->phrase('greeting_named', ['name' => $this->lead->contact_name])
                : $this->phrase('greeting'),
            'intro' => $this->phrase('intro'),
            'summaryHeading' => $this->phrase('summary_heading'),
            'rows' => EnterpriseLeadSummary::rows($this->lead, $locale),
            'outro' => $contacts === [] ? $this->phrase('outro') : $this->phrase('outro_contacts', ['contacts' => implode(' · ', $contacts)]),
            'actionText' => null,
            'actionUrl' => null,
            'footerReason' => self::footer('footer_reason_request', (string) $this->locale),
        ]);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function phrase(string $key, array $replace = []): string
    {
        $text = __('billing.mail.enterprise_lead_received.'.$key, $replace, (string) $this->locale);

        return is_string($text) ? $text : $key;
    }

    private static function footer(string $key, string $locale): string
    {
        $text = __('notifications.mail.'.$key, [], $locale);

        return is_string($text) ? $text : $key;
    }
}
