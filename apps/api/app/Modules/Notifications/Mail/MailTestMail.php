<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The branded test e-mail of `php artisan mail:test` (FEEDBACK_R1 §12.1): sent synchronously so
 * the command can report the transport's answer.
 */
final class MailTestMail extends Mailable
{
    public function __construct(string $mailLocale, public readonly string $mailerName)
    {
        $this->locale($mailLocale);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->phrase('subject'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'notifications::mail.test', with: [
            'heading' => $this->phrase('heading'),
            'body' => $this->phrase('body', ['mailer' => $this->mailerName]),
            'note' => $this->phrase('note'),
        ]);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function phrase(string $key, array $replace = []): string
    {
        $text = __('notifications.mail_test.'.$key, $replace, $this->locale);

        return is_string($text) ? $text : $key;
    }
}
