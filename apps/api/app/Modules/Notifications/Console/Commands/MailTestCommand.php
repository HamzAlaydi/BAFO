<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Console\Commands;

use App\Modules\Notifications\Mail\MailTestMail;
use App\Modules\Notifications\Support\Locales;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * `php artisan mail:test {to} {--locale=ar}` (FEEDBACK_R1 §12.1): sends one branded e-mail
 * synchronously through the default mailer and prints `OK`, or the transport's error with the
 * host, port and scheme (never the password). Exit code 1 on failure.
 */
final class MailTestCommand extends Command
{
    protected $signature = 'mail:test {to : The recipient address} {--locale=ar : ar or en}';

    protected $description = 'Send a BAFO test e-mail synchronously through the configured mailer';

    public function handle(): int
    {
        $to = (string) $this->argument('to');

        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            $this->error("Invalid e-mail address [{$to}].");

            return self::FAILURE;
        }

        $locale = Locales::normalize((string) $this->option('locale'));
        $mailer = (string) config('mail.default');

        try {
            Mail::mailer($mailer)->to($to)->send(new MailTestMail($locale, $mailer));
        } catch (Throwable $exception) {
            $this->error('FAILED: '.$exception->getMessage());
            $this->line($this->transportSummary($mailer));

            return self::FAILURE;
        }

        $this->info('OK');
        $this->line($this->transportSummary($mailer));

        return self::SUCCESS;
    }

    /**
     * `mailer=smtp host=smtp-relay.brevo.com port=2525 scheme=smtp from=no-reply@…` without secrets.
     */
    private function transportSummary(string $mailer): string
    {
        $config = config("mail.mailers.{$mailer}");
        $config = is_array($config) ? $config : [];
        $from = config('mail.from.address');

        $parts = ['mailer='.$mailer, 'transport='.(is_string($config['transport'] ?? null) ? $config['transport'] : $mailer)];

        if (($config['transport'] ?? null) === 'smtp') {
            $parts[] = 'host='.(is_scalar($config['host'] ?? null) ? (string) $config['host'] : '');
            $parts[] = 'port='.(is_scalar($config['port'] ?? null) ? (string) $config['port'] : '');
            $parts[] = 'scheme='.(is_string($config['scheme'] ?? null) && $config['scheme'] !== '' ? $config['scheme'] : 'smtp (STARTTLS when offered)');
            $parts[] = 'username='.(is_string($config['username'] ?? null) && $config['username'] !== '' ? 'set' : 'empty');
        }

        $parts[] = 'from='.(is_string($from) ? $from : '');

        return implode(' ', $parts);
    }
}
