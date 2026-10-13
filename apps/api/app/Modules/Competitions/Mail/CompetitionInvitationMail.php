<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Mail;

use App\Modules\Competitions\Data\InvitationMailData;
use App\Modules\Competitions\Enums\InvitationMailVariant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The competition invitation e-mail (ARCHITECTURE §11.5, FEEDBACK_R1 §12.4): a token-carrying
 * mail sent by Competitions with the shared mail theme, in four variants (subscriber,
 * non-subscriber, sponsored, unknown e-mail). It carries the competition details, the key rules,
 * a variant block with its call to action, the "join any time until close" and «قد تطرأ تعديلات…»
 * lines, the decline link and the support contacts.
 *
 * Every link goes to `{WEB_URL}/{locale}/invitations#t={token}`: the token travels only in the
 * URL fragment (D11); the queued payload is encrypted. It never contains offer amounts (§11.1).
 */
final class CompetitionInvitationMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SerializesModels;

    public readonly string $plainToken;

    public function __construct(public readonly InvitationMailData $data)
    {
        $this->plainToken = $data->plainToken;
        $this->locale($data->locale);
        $this->onQueue('mail');
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->phrase('subject', [
            'issuer' => $this->data->issuerName,
            'competition_type' => $this->competitionType(),
            'title' => $this->data->title,
        ]));
    }

    public function content(): Content
    {
        $data = $this->data;
        $base = rtrim($this->webUrl(), '/').'/'.$data->locale.'/invitations#t='.$data->plainToken;
        $direction = $data->direction === 'auction' ? 'auction' : 'tender';

        $rows = [
            [$this->phrase('rows.issuer'), $data->issuerName.($data->issuerVerified ? ' · '.$this->phrase('verified') : '')],
            [$this->phrase('rows.type'), $this->phrase('type_value.'.$direction)],
            [$this->phrase('rows.reference'), $data->referenceNo],
            [$this->phrase('rows.category'), $data->categoryName],
            [$this->phrase('rows.region'), $data->regionName],
            [$this->phrase('rows.opens'), $data->opensAt ?? $this->phrase('opens_on_publish')],
            [$this->phrase('rows.closes'), $data->closesAt],
        ];

        if ($data->startPrice !== null) {
            $rows[] = [$this->phrase('rows.start_price.'.$direction), $data->startPrice];
        }

        if ($data->minStep !== null) {
            $rows[] = [$this->phrase('rows.min_step'), $data->minStep];
        }

        $support = array_filter([$data->support['email'], $data->support['phone']], static fn (string $value): bool => $value !== '');

        return new Content(markdown: 'competitions::mail.invitation', with: [
            'greeting' => $data->contactName !== null && $data->contactName !== ''
                ? $this->phrase('greeting_named', ['name' => $data->contactName])
                : $this->phrase('greeting'),
            'intro' => $this->phrase('intro', [
                'issuer' => $data->issuerName,
                'competition_type' => $this->competitionType(),
                'title' => $data->title,
            ]),
            'detailsHeading' => $this->phrase('details_heading'),
            'rows' => $rows,
            'rulesHeading' => $this->phrase('rules_heading'),
            // The timing sentence is shown on its own, emphasised, below the call to action.
            'ruleLines' => array_values(array_filter($data->ruleLines, fn (string $line): bool => $line !== $this->phrase('timing_changes'))),
            'variantText' => $this->variantText(),
            'actionText' => $this->phrase('cta.'.$data->cta),
            'actionUrl' => $base,
            'joinAnyTime' => $this->phrase('join_any_time'),
            'timingChanges' => $this->phrase('timing_changes'),
            'declineText' => $this->phrase('decline'),
            'declineUrl' => $base.'&action=decline',
            'personal' => $this->phrase('personal'),
            'support' => $support === [] ? null : $this->phrase('support', ['contacts' => implode(' · ', $support)]),
            'outro' => $this->phrase('outro'),
            // An unknown address has no BAFO account: the footer says why it got the e-mail.
            'footerReason' => $data->variant === InvitationMailVariant::UnknownEmail ? self::footer('footer_reason_invited') : null,
        ]);
    }

    private static function footer(string $key): string
    {
        $text = __('notifications.mail.'.$key);

        return is_string($text) ? $text : $key;
    }

    private function variantText(): string
    {
        return match ($this->data->variant) {
            InvitationMailVariant::Subscriber => $this->phrase('variant.subscriber'),
            InvitationMailVariant::NonSubscriber => $this->phrase('variant.non_subscriber'),
            InvitationMailVariant::UnknownEmail => $this->phrase('variant.unknown_prefix').$this->phrase('variant.non_subscriber'),
            InvitationMailVariant::Sponsored => $this->phrase('variant.sponsored', ['issuer' => $this->data->issuerName]),
        };
    }

    private function competitionType(): string
    {
        $type = __('competitions.direction.'.$this->data->direction, [], $this->data->locale);
        $type = is_string($type) ? $type : $this->data->direction;

        // English sentences use the lowercase word (ARCHITECTURE §11.4).
        return $this->data->locale === 'en' ? mb_strtolower($type) : $type;
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function phrase(string $key, array $replace = []): string
    {
        $text = __('competitions.mail.invitation.'.$key, $replace, $this->data->locale);

        return is_string($text) ? $text : $key;
    }

    private function webUrl(): string
    {
        $url = config('bafo.platform.web_url', 'http://localhost:3000');

        return is_string($url) ? $url : 'http://localhost:3000';
    }
}
