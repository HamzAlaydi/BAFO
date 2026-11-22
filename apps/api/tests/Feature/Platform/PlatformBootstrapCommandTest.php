<?php

declare(strict_types=1);

use App\Modules\Admin\Enums\AdminRole;
use App\Modules\Admin\Models\Admin;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Catalog\Models\Category;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Identity\Models\Organization;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\LegalDocument;
use App\Support\Features\FeatureFlags;
use App\Support\Features\ReleaseScope;
use App\Support\Settings\AppSetting;
use App\Support\Settings\Settings;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

/*
|--------------------------------------------------------------------------
| php artisan platform:bootstrap (the `migrate` role, after migrate --force)
|--------------------------------------------------------------------------
|
| Reference data and the ops admin of ADMIN_SEED_EMAIL / ADMIN_SEED_PASSWORD; never demo data;
| safe on every deploy.
|
*/

beforeEach(function () {
    app()->detectEnvironment(fn (): string => 'production');
    config()->set('bafo.admin.seed.email', 'Ops@Bafo.test');
    config()->set('bafo.admin.seed.password', 'a-long-ops-password');
    config()->set('bafo.admin.mfa_required', true);
});

afterEach(function () {
    app()->detectEnvironment(fn (): string => 'testing');
});

/**
 * @return array{0: int, 1: string}
 */
function platformBootstrap(): array
{
    $exitCode = Artisan::call('platform:bootstrap');

    return [$exitCode, Artisan::output()];
}

it('seeds the reference data and creates the ops admin, without any demo data', function () {
    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and(LegalDocument::query()->count())->toBeGreaterThan(0)
        ->and(Category::query()->count())->toBeGreaterThan(0)
        ->and(Plan::query()->count())->toBeGreaterThan(0)
        ->and(AppSetting::query()->where('key', FeatureFlags::SETTING_KEY)->exists())->toBeTrue();

    $admin = Admin::query()->sole();

    expect($admin->email)->toBe('ops@bafo.test')
        ->and($admin->role)->toBe(AdminRole::SuperAdmin)
        ->and($admin->is_active)->toBeTrue()
        ->and($admin->app_authentication_secret)->toBeNull()
        ->and(Hash::check('a-long-ops-password', $admin->password))->toBeTrue();

    // No demo organization, user, subscription, competition or demo admin.
    expect(Organization::query()->count())->toBe(0)
        ->and(User::query()->count())->toBe(0)
        ->and(Subscription::query()->count())->toBe(0)
        ->and(Competition::query()->count())->toBe(0)
        ->and(Admin::query()->where('email', DemoSeeder::ADMIN_EMAIL)->exists())->toBeFalse();

    expect($output)->toContain('Reference data: Platform', 'Reference data: Admin', 'o***@bafo.test', 'created', 'required')
        ->and($output)->not->toContain('a-long-ops-password')
        ->and($output)->not->toContain('ops@bafo.test');
});

it('is idempotent', function () {
    platformBootstrap();
    $counts = fn (): array => [
        LegalDocument::query()->count(),
        Category::query()->count(),
        Plan::query()->count(),
        AppSetting::query()->count(),
        Admin::query()->count(),
    ];
    $before = $counts();

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and($counts())->toBe($before)
        ->and($output)->toContain('exists, left unchanged');
});

it('accepts --isolated (the migrate role passes it: one bootstrap at a time)', function () {
    expect(Artisan::call('platform:bootstrap', ['--isolated' => true]))->toBe(0)
        ->and(Admin::query()->count())->toBe(1);
});

it('never overwrites an existing admin', function () {
    $admin = Admin::factory()->superAdmin()->create([
        'email' => 'ops@bafo.test',
        'password' => 'changed-in-the-panel',
        'app_authentication_secret' => 'JBSWY3DPEHPK3PXP',
    ]);

    [$exitCode, $output] = platformBootstrap();
    $admin->refresh();

    expect($exitCode)->toBe(0)
        ->and(Admin::query()->count())->toBe(1)
        ->and(Hash::check('changed-in-the-panel', $admin->password))->toBeTrue()
        ->and($admin->app_authentication_secret)->toBe('JBSWY3DPEHPK3PXP')
        ->and($output)->toContain('exists, left unchanged');
});

it('reports a deactivated admin without reactivating it', function () {
    Admin::factory()->superAdmin()->inactive()->create(['email' => 'ops@bafo.test']);

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and(Admin::query()->sole()->is_active)->toBeFalse()
        ->and($output)->toContain('(deactivated)');
});

it('keeps the release scope as it is', function (ReleaseScope $scope) {
    app(Settings::class)->set(FeatureFlags::SETTING_KEY, $scope->value, null);

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and(AppSetting::query()->where('key', FeatureFlags::SETTING_KEY)->sole()->value)->toBe($scope->value)
        ->and(app(FeatureFlags::class)->scope())->toBe($scope)
        ->and($output)->toContain('Release scope (kept)', $scope->value);
})->with([ReleaseScope::Core, ReleaseScope::Full]);

it('fails when no admin exists and none is configured', function () {
    config()->set('bafo.admin.seed.email', null);
    config()->set('bafo.admin.seed.password', null);

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(1)
        ->and(Admin::query()->count())->toBe(0)
        ->and($output)->toContain('ADMIN_SEED_EMAIL');
});

it('keeps the existing admins when no admin is configured', function () {
    config()->set('bafo.admin.seed.password', '');
    Admin::factory()->superAdmin()->create();

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and(Admin::query()->count())->toBe(1)
        ->and($output)->toContain('not set; existing admins kept');
});

it('warns when admin MFA is optional in production', function () {
    config()->set('bafo.admin.mfa_required', false);

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('ADMIN_MFA_REQUIRED is false in production');
});

it('reports the payment gateway without printing a key', function (string $driver, string $key, bool $allowTest, string $expected) {
    config()->set('bafo.billing.gateway.driver', $driver);
    config()->set('bafo.billing.gateway.moyasar.secret_key', $key);
    config()->set('bafo.billing.gateway.moyasar.allow_test_keys', $allowTest);

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Payments (PAYMENT_GATEWAY)', $expected);

    if ($key !== '') {
        expect($output)->not->toContain($key);
    }
})->with([
    'fake in production' => ['fake', '', false, 'fake: refused in production'],
    'no key' => ['moyasar', '', false, 'MOYASAR_SECRET_KEY not set'],
    'test key' => ['moyasar', 'sk_test_abcdef123456', false, 'test key refused in production'],
    'test key allowed (staging)' => ['moyasar', 'sk_test_abcdef123456', true, 'moyasar: test key'],
    'live key' => ['moyasar', 'sk_live_abcdef123456', false, 'moyasar: configured'],
]);
