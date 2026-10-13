<?php

declare(strict_types=1);

use App\Modules\Notifications\Mail\MailTestMail;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/*
|--------------------------------------------------------------------------
| Real e-mail through SMTP (FEEDBACK_R1 §12.1, item 18)
|--------------------------------------------------------------------------
|
| MAIL_ENCRYPTION picks the SMTP scheme (ssl → implicit TLS `smtps`; tls or empty → STARTTLS
| when offered) and `php artisan mail:test` proves the transport works, synchronously.
|
*/

/**
 * The SMTP mailer of config/mail.php under the given environment.
 *
 * @param  array<string, string|null>  $env
 * @return array<string, mixed>
 */
function smtpConfigWith(array $env): array
{
    $saved = [];

    foreach ($env as $key => $value) {
        $saved[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];

        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        } else {
            $_ENV[$key] = $_SERVER[$key] = $value;
            putenv("{$key}={$value}");
        }
    }

    try {
        return (require config_path('mail.php'))['mailers']['smtp'];
    } finally {
        foreach ($saved as $key => [$env, $server, $put]) {
            if ($env === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $env;
            }

            if ($server === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $server;
            }

            $put === false ? putenv($key) : putenv("{$key}={$put}");
        }
    }
}

it('maps MAIL_ENCRYPTION to the SMTP scheme', function (?string $encryption, ?string $scheme) {
    expect(smtpConfigWith(['MAIL_ENCRYPTION' => $encryption, 'MAIL_SCHEME' => null])['scheme'])->toBe($scheme);
})->with([
    'ssl (implicit TLS, 465 / 2465)' => ['ssl', 'smtps'],
    'SSL in capitals' => ['SSL', 'smtps'],
    'tls (STARTTLS, 587 / 2525 / 2587)' => ['tls', null],
    'empty' => ['', null],
    'unset' => [null, null],
]);

it('lets MAIL_SCHEME win over MAIL_ENCRYPTION', function () {
    expect(smtpConfigWith(['MAIL_ENCRYPTION' => 'ssl', 'MAIL_SCHEME' => 'smtp'])['scheme'])->toBe('smtp');
});

it('reads the SMTP host, port and credentials from the environment', function () {
    $config = smtpConfigWith([
        'MAIL_HOST' => 'smtp-relay.brevo.com',
        'MAIL_PORT' => '2525',
        'MAIL_USERNAME' => 'login@brevo',
        'MAIL_PASSWORD' => 'smtp-key',
        'MAIL_ENCRYPTION' => 'tls',
        'MAIL_SCHEME' => null,
    ]);

    expect($config)->toMatchArray([
        'transport' => 'smtp',
        'host' => 'smtp-relay.brevo.com',
        'port' => '2525',
        'username' => 'login@brevo',
        'password' => 'smtp-key',
        'scheme' => null,
    ]);
});

it('sends the test e-mail synchronously and prints OK', function () {
    config(['mail.default' => 'array']);

    $this->artisan('mail:test', ['to' => 'ops@bafo.example', '--locale' => 'en'])
        ->expectsOutput('OK')
        ->assertExitCode(0);

    $messages = app('mailer')->getSymfonyTransport()->messages();

    expect($messages)->toHaveCount(1)
        ->and($messages[0]->getOriginalMessage()->getSubject())->toBe('BAFO test e-mail')
        ->and($messages[0]->getOriginalMessage()->getTo()[0]->getAddress())->toBe('ops@bafo.example');
});

it('prints the transport error without the password and exits 1', function () {
    Mail::extend('failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('Connection could not be established with host "smtp.example.test:2525"');
        }

        public function __toString(): string
        {
            return 'failing://';
        }
    });

    config([
        'mail.default' => 'failing',
        'mail.mailers.failing' => ['transport' => 'failing'],
    ]);

    $this->artisan('mail:test', ['to' => 'ops@bafo.example'])
        ->expectsOutputToContain('FAILED: Connection could not be established')
        ->expectsOutputToContain('mailer=failing')
        ->assertExitCode(1);
});

it('refuses an invalid recipient', function () {
    $this->artisan('mail:test', ['to' => 'not-an-email'])->assertExitCode(1);
});

it('renders the test e-mail in Arabic by default', function () {
    $html = (new MailTestMail('ar', 'smtp'))->render();

    expect($html)->toContain('dir="rtl"')->toContain('وصلت رسالة الاختبار')->toContain('smtp');
});
