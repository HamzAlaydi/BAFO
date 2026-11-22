<?php

declare(strict_types=1);

use App\Modules\Integrations\Enums\ApiScope;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;
use Tests\Support\Integrations\IntegrationsFixtures;

/*
|--------------------------------------------------------------------------
| What production exposes (infra/aws/ENV_CONTRACT.md)
|--------------------------------------------------------------------------
|
| The route list of a production boot holds no development surface, errors carry no debug
| details, and Passport signs with keys from the environment (no key files in the image).
| The OTP fake code, the mail previews and the fake payment gateway are refused in production by
| their own tests (OtpTest, MailPreviewTest, PaymentIntegrityTest); here the routes are checked
| as a fresh production process registers them.
|
*/

/**
 * `php artisan route:list --json` in a fresh process under the given environment.
 *
 * @param  array<string, string>  $env
 * @return list<string> "METHODS uri"
 */
function routesBootedAs(array $env): array
{
    $result = Process::path(base_path())
        ->env([
            'APP_DEBUG' => 'false',
            // The worst case: every development switch on.
            'DEMO_MAIL_PREVIEW' => 'true',
            'PAYMENT_GATEWAY' => 'fake',
            'OTP_FAKE_CODE' => '123456',
            ...$env,
        ])
        ->timeout(120)
        ->run([PHP_BINARY, 'artisan', 'route:list', '--json']);

    expect($result->successful())->toBeTrue($result->errorOutput());

    /** @var list<array{method: string, uri: string}> $routes */
    $routes = json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);

    return array_map(fn (array $route): string => $route['method'].' '.$route['uri'], $routes);
}

it('registers no development route in production', function () {
    $routes = routesBootedAs(['APP_ENV' => 'production']);
    $uris = array_map(fn (string $route): string => explode(' ', $route, 2)[1], $routes);

    expect($uris)->toContain('up', 'admin/login', 'api/app/v1/app-config')
        ->and(array_values(preg_grep('#^(dev/|pay/fake|_ignition|telescope|_debugbar|clockwork|storage/)#', $uris) ?: []))->toBe([]);
})->group('process');

it('does register them where the switches allow it (the check above can fail)', function () {
    $uris = array_map(fn (string $route): string => explode(' ', $route, 2)[1], routesBootedAs(['APP_ENV' => 'staging']));

    expect($uris)->toContain('dev/mail-previews', 'pay/fake/{payment}');
})->group('process');

it('answers errors without debug details in production', function () {
    app()->detectEnvironment(fn (): string => 'production');
    config()->set('app.debug', false);

    Route::get('api/app/v1/__boom', fn () => throw new RuntimeException('secret detail'))->middleware('app_v1')->withoutMiddleware('auth:sanctum');
    Route::middleware('web')->get('__boom', fn () => throw new RuntimeException('secret detail'));

    try {
        $api = $this->getJson('/api/app/v1/__boom')->assertStatus(500);
        $web = $this->get('/__boom')->assertStatus(500);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }

    expect((string) $api->getContent())->not->toContain('secret detail')->not->toContain('trace')
        ->and((string) $web->getContent())->not->toContain('secret detail')->not->toContain('RuntimeException');
});

describe('Passport keys from the environment', function () {
    afterEach(function () {
        Passport::$keyPath = null;
    });

    it('issues and accepts access tokens with PASSPORT_PRIVATE_KEY / PASSPORT_PUBLIC_KEY and no key files', function (bool $escapedNewlines) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        $public = openssl_pkey_get_details($key)['key'];

        // An empty key directory: only the configured contents can work.
        $empty = sys_get_temp_dir().'/bafo-passport-no-keys-'.getmypid();
        is_dir($empty) || mkdir($empty, 0700, true);
        Passport::loadKeysFrom($empty);

        // Secrets Manager may hold the PEM on one line with literal \n (Passport turns them back).
        $encode = fn (string $pem): string => $escapedNewlines ? str_replace("\n", '\n', $pem) : $pem;
        config()->set('passport.private_key', $encode($private));
        config()->set('passport.public_key', $encode($public));

        [$client, $secret] = IntegrationsFixtures::oauthClient(scopes: [ApiScope::VendorsRead]);

        $token = $this->postJson('/api/public/v1/oauth/token', [
            'grant_type' => 'client_credentials', 'client_id' => $client->public_id, 'client_secret' => $secret,
        ])->assertOk()->json('access_token');

        $this->getJson('/api/public/v1/vendors', IntegrationsFixtures::bearer((string) $token))->assertOk();

        expect(glob($empty.'/*'))->toBe([]);
    })->with([
        'multi-line PEM' => [false],
        'single line with \\n' => [true],
    ]);
});
