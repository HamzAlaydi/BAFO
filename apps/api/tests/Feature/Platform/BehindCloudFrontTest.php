<?php

declare(strict_types=1);

use App\Modules\Admin\Models\Admin;
use App\Modules\Platform\Support\AppUrl;
use App\Providers\HorizonServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\Support\Platform\EnvConfig;
use Tests\Support\Platform\TestUser;

/*
|--------------------------------------------------------------------------
| The API behind CloudFront → ALB (infra/aws/ENV_CONTRACT.md)
|--------------------------------------------------------------------------
|
| CloudFront → ALB is plain HTTP: the ALB sends X-Forwarded-Proto: http and X-Forwarded-Port: 80,
| the Host may be the ALB's own name, and CloudFront forwards a client's own X-Forwarded-* headers.
| In production with an https APP_URL the scheme and host come from APP_URL only.
|
*/

/**
 * The ALB's DNS name (the Host CloudFront may send) and its address inside the VPC.
 */
function albHost(): string
{
    return 'bafo-prod-alb-123.me-central-1.elb.amazonaws.com';
}

function albPeer(): string
{
    return '10.0.12.34';
}

/**
 * Headers as the ALB forwards them: a spoofed client entry, the viewer, then the CloudFront edge.
 *
 * @return array<string, string>
 */
function albHeaders(array $extra = []): array
{
    return [
        'X-Forwarded-Proto' => 'http',
        'X-Forwarded-Port' => '80',
        'X-Forwarded-For' => '198.51.100.66, 203.0.113.9, 130.176.88.12',
        'X-Forwarded-Host' => 'evil.example',
        'X-Forwarded-Prefix' => '/evil',
        ...$extra,
    ];
}

/**
 * Switches the app to production with the AWS APP_URL, as the container boots it.
 */
function bootAsProductionBehindCloudFront(?int $hops = 2): void
{
    app()->detectEnvironment(fn (): string => 'production');
    config()->set('app.url', 'https://api.bafo.test');
    config()->set('bafo.platform.proxy.hops', $hops);
    AppUrl::forceUrlGeneration();
}

beforeEach(function () {
    Route::middleware('web')->group(function () {
        Route::get('__proxy/probe', fn (Request $request) => response()->json([
            'secure' => $request->isSecure(),
            'url' => $request->url(),
            'root' => $request->root(),
            'ip' => $request->ip(),
            'route' => route('proxy.probe.signed'),
            'asset' => asset('js/app.js'),
        ]))->name('proxy.probe');

        Route::get('__proxy/signed', fn () => response()->json(['ok' => true]))
            ->middleware('signed')
            ->name('proxy.probe.signed');
    });

    Route::getRoutes()->refreshNameLookups();
    $this->withServerVariables(['REMOTE_ADDR' => albPeer()]);
});

afterEach(function () {
    app()->detectEnvironment(fn (): string => 'testing');
    URL::forceRootUrl(null);
    URL::forceScheme(null);
});

describe('production with an https APP_URL', function () {
    it('takes the scheme and host from APP_URL, never from the forwarded headers', function () {
        bootAsProductionBehindCloudFront();

        $this->get('http://'.albHost().'/__proxy/probe', albHeaders())
            ->assertOk()
            ->assertJson([
                'secure' => true,
                'url' => 'https://api.bafo.test/__proxy/probe',
                'root' => 'https://api.bafo.test',
                'route' => 'https://api.bafo.test/__proxy/signed',
                'asset' => 'https://api.bafo.test/js/app.js',
            ])
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    });

    it('accepts a signed URL it generated although the ALB forwarded plain HTTP', function () {
        bootAsProductionBehindCloudFront();
        $signed = URL::temporarySignedRoute('proxy.probe.signed', now()->addMinutes(5));

        expect($signed)->toStartWith('https://api.bafo.test/__proxy/signed?');

        $this->get(str_replace('https://api.bafo.test', 'http://'.albHost(), $signed), albHeaders())
            ->assertOk()
            ->assertJson(['ok' => true]);
    });

    it('takes the client address CloudFront appended, whatever the client sent', function () {
        bootAsProductionBehindCloudFront(hops: 2);

        $this->get('http://'.albHost().'/__proxy/probe', albHeaders())->assertJsonPath('ip', '203.0.113.9');

        // Without a forwarded chain (an ALB health check) the peer itself.
        $this->get('http://'.albHost().'/__proxy/probe', ['X-Forwarded-For' => ''])->assertJsonPath('ip', albPeer());
    });

    it('serves the admin sign-in page with https URLs and a secure session cookie', function () {
        bootAsProductionBehindCloudFront();
        config()->set('session.secure', true);
        config()->set('bafo.admin.mfa_required', true);

        $response = $this->get('http://'.albHost().'/admin/login', albHeaders())->assertOk();
        $html = (string) $response->getContent();

        expect($html)->toContain('https://api.bafo.test/')
            ->and($html)->not->toContain(albHost())
            ->and($html)->not->toContain('http://api.bafo.test')
            ->and($html)->not->toContain('evil.example');

        $cookie = collect($response->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));

        expect($cookie?->isSecure())->toBeTrue()
            ->and($cookie?->isHttpOnly())->toBeTrue();
    });
});

describe('elsewhere (local, testing, the hosted demo)', function () {
    it('keeps trusting the forwarded scheme of a TLS-terminating proxy', function () {
        config()->set('bafo.platform.proxy.hops', null);

        $this->get('http://bafo-api-demo.onrender.com/__proxy/probe', ['X-Forwarded-Proto' => 'https'])
            ->assertJsonPath('secure', true)
            ->assertJsonPath('url', 'https://bafo-api-demo.onrender.com/__proxy/probe');

        $this->get('http://localhost/__proxy/probe')->assertJsonPath('secure', false);
    });

    it('trusts every forwarded address unless TRUSTED_PROXY_HOPS is set', function (?int $hops, string $ip) {
        config()->set('bafo.platform.proxy.hops', $hops);

        $this->get('/__proxy/probe', ['X-Forwarded-For' => '198.51.100.66, 203.0.113.9, 130.176.88.12'])
            ->assertJsonPath('ip', $ip);
    })->with([
        'unset (as before)' => [null, '198.51.100.66'],
        'one proxy' => [1, '130.176.88.12'],
        'CloudFront then the ALB' => [2, '203.0.113.9'],
    ]);

    it('would refuse that signed URL if the forwarded scheme and host were trusted (why production pins them)', function () {
        config()->set('app.url', 'https://api.bafo.test');
        AppUrl::forceUrlGeneration();
        $signed = URL::temporarySignedRoute('proxy.probe.signed', now()->addMinutes(5));

        $this->get(str_replace('https://api.bafo.test', 'http://'.albHost(), $signed), albHeaders())->assertForbidden();
    });

    it('does not pin a production APP_URL that is not https', function () {
        app()->detectEnvironment(fn (): string => 'production');
        config()->set('app.url', 'http://api.bafo.test');

        expect(AppUrl::pinned())->toBeFalse();
    });
});

it('makes the session cookie secure in production by default', function () {
    expect(EnvConfig::load('config/session.php', ['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => null])['secure'])->toBeTrue()
        ->and(EnvConfig::load('config/session.php', ['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => 'true'])['secure'])->toBeTrue()
        ->and(EnvConfig::load('config/session.php', ['APP_ENV' => 'local', 'SESSION_SECURE_COOKIE' => null])['secure'])->toBeFalse();
});

describe('the Horizon dashboard', function () {
    it('is only for active super admins of the admin panel, with app authentication when required', function (Closure $admin, bool $mfaRequired, int $status) {
        config()->set('bafo.admin.mfa_required', $mfaRequired);
        $signedIn = $admin();

        if ($signedIn instanceof Admin) {
            $this->actingAs($signedIn, 'admin');
        }

        $this->get('/horizon')->assertStatus($status);
    })->with([
        'guest' => [fn () => null, false, 403],
        'operator' => [fn () => Admin::factory()->create(), false, 403],
        'deactivated super admin' => [fn () => Admin::factory()->superAdmin()->inactive()->create(), false, 403],
        'super admin, MFA optional' => [fn () => Admin::factory()->superAdmin()->create(), false, 200],
        'super admin without MFA, MFA required' => [fn () => Admin::factory()->superAdmin()->create(), true, 403],
        'super admin with MFA, MFA required' => [fn () => Admin::factory()->superAdmin()->create(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP']), true, 200],
    ]);

    it('ignores organization users of the web guard', function () {
        expect(HorizonServiceProvider::allows(TestUser::make()))->toBeFalse();
    });
});
