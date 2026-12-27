<?php

declare(strict_types=1);

use App\Modules\Admin\Enums\AdminRole;
use App\Modules\Admin\Models\Admin;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\CloseReason;
use App\Modules\Catalog\Models\CompetitionPreset;
use App\Modules\Catalog\Models\Region;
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
| Reference data (missing rows only: panel edits survive every deploy; --sync-reference resets
| them) and the first ops admin of ADMIN_SEED_EMAIL / ADMIN_SEED_PASSWORD (only while no active
| super admin exists); never demo data.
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
function platformBootstrap(array $options = []): array
{
    $exitCode = Artisan::call('platform:bootstrap', $options);

    return [$exitCode, Artisan::output()];
}

/**
 * What an ops admin changes in the panel after the first deploy: a retired category and region, a
 * re-sorted category, an edited preset rule, a deactivated close reason and a rewritten plan
 * feature list.
 */
function editReferenceDataInThePanel(): void
{
    Category::query()->where('code', 'it_hardware')->sole()->update(['is_active' => false, 'sort_order' => 50]);
    Region::query()->where('code', 'RIY')->sole()->update(['is_active' => false]);
    CloseReason::query()->where('code', 'void_other')->sole()->update(['is_active' => false]);

    $preset = CompetitionPreset::query()->where('code', 'standard_live_tender')->sole();
    $preset->update(['rules' => [...$preset->rules, 'min_participants' => 7]]);

    Plan::query()->where('code', 'pro')->sole()->update(['features' => [['ar' => 'ميزة', 'en' => 'Edited in the panel']]]);
}

/**
 * @return array<string, mixed>
 */
function referenceDataEdits(): array
{
    $category = Category::query()->where('code', 'it_hardware')->sole();

    return [
        'category active' => $category->is_active,
        'category sort' => $category->sort_order,
        'region active' => Region::query()->where('code', 'RIY')->sole()->is_active,
        'close reason active' => CloseReason::query()->where('code', 'void_other')->sole()->is_active,
        'preset min participants' => CompetitionPreset::query()->where('code', 'standard_live_tender')->sole()->rules['min_participants'],
        'plan features' => Plan::query()->where('code', 'pro')->sole()->features,
    ];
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

it('keeps the reference data edited in the panel (every deploy runs it)', function () {
    platformBootstrap();
    editReferenceDataInThePanel();

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('creating missing reference rows only')
        ->and(referenceDataEdits())->toBe([
            'category active' => false,
            'category sort' => 50,
            'region active' => false,
            'close reason active' => false,
            'preset min participants' => 7,
            'plan features' => [['ar' => 'ميزة', 'en' => 'Edited in the panel']],
        ]);
});

it('still creates the reference rows that are missing', function () {
    platformBootstrap();
    $categories = Category::query()->count();
    Category::query()->where('code', 'surplus_scrap')->sole()->delete();
    Region::query()->where('code', 'JOU')->sole()->delete();

    [$exitCode] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and(Category::query()->count())->toBe($categories)
        ->and(Category::query()->where('code', 'surplus_scrap')->sole()->is_active)->toBeTrue()
        ->and(Region::query()->where('code', 'JOU')->exists())->toBeTrue();
});

it('resets the reference data to the seeded values only with --sync-reference', function () {
    platformBootstrap();
    editReferenceDataInThePanel();

    [$exitCode, $output] = platformBootstrap(['--sync-reference' => true]);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('syncing existing reference rows')
        ->and(referenceDataEdits())->toMatchArray([
            'category active' => true,
            'category sort' => 1,
            'region active' => true,
            'close reason active' => true,
            'preset min participants' => 2,
        ])
        ->and(referenceDataEdits()['plan features'])->not->toBe([['ar' => 'ميزة', 'en' => 'Edited in the panel']]);
});

it('leaves later updates in the same process alone (the guard is switched off after the run)', function () {
    platformBootstrap();

    $category = Category::query()->where('code', 'it_hardware')->sole();

    expect($category->update(['sort_order' => 42]))->toBeTrue()
        ->and($category->fresh()?->sort_order)->toBe(42);
});

it('never recreates a seed admin deleted in the panel while another super admin is active', function () {
    platformBootstrap();
    $personal = Admin::factory()->superAdmin()->create(['email' => 'person@bafo.test']);
    Admin::query()->where('email', 'ops@bafo.test')->sole()->delete();

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and(Admin::query()->pluck('email')->all())->toBe([$personal->email])
        ->and($output)->toContain('Reference data: Admin', 'skipped: an active super admin exists')
        ->and($output)->toContain('o***@bafo.test', 'absent, not recreated');
});

it('does not create a second super admin when ADMIN_SEED_EMAIL changes', function () {
    platformBootstrap();
    config()->set('bafo.admin.seed.email', 'someone-else@bafo.test');

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and(Admin::query()->pluck('email')->all())->toBe(['ops@bafo.test'])
        ->and($output)->toContain('s***@bafo.test', 'absent, not recreated');
});

it('creates the seed admin when no active super admin is left (recovery)', function () {
    Admin::factory()->superAdmin()->inactive()->create(['email' => 'former@bafo.test']);
    Admin::factory()->create(['email' => 'operator@bafo.test']);

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and(Admin::query()->where('email', 'ops@bafo.test')->sole()->is_active)->toBeTrue()
        ->and($output)->toContain('o***@bafo.test', 'created');
});

it('trims ADMIN_SEED_EMAIL', function () {
    config()->set('bafo.admin.seed.email', "  Ops@Bafo.test \n");

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and(Admin::query()->sole()->email)->toBe('ops@bafo.test')
        ->and($output)->toContain('created');

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and(Admin::query()->count())->toBe(1)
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

it('reports PayTabs without printing its server key', function (string $profileId, string $serverKey, bool $allowTest, string $expected, string $baseUrl = 'https://secure.paytabs.sa') {
    config()->set('bafo.billing.gateway.driver', 'paytabs');
    config()->set('bafo.billing.gateway.paytabs.base_url', $baseUrl);
    config()->set('bafo.billing.gateway.paytabs.profile_id', $profileId);
    config()->set('bafo.billing.gateway.paytabs.server_key', $serverKey);
    config()->set('bafo.billing.gateway.paytabs.allow_test_mode', $allowTest);

    [$exitCode, $output] = platformBootstrap();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Payments (PAYMENT_GATEWAY)', $expected);

    if ($serverKey !== '') {
        expect($output)->not->toContain($serverKey);
    }
})->with([
    'no keys' => ['', '', false, 'PAYTABS_PROFILE_ID or PAYTABS_SERVER_KEY not set'],
    'no server key' => ['87654', '', false, 'PAYTABS_PROFILE_ID or PAYTABS_SERVER_KEY not set'],
    'configured' => ['87654', 'SZJN-SERVER-KEY-1234', false, 'paytabs: configured'],
    'test mode allowed in production' => ['87654', 'SZJN-SERVER-KEY-1234', true, 'paytabs: test mode allowed'],
    'profile id not a number' => ['PT-87654', 'SZJN-SERVER-KEY-1234', false, 'PAYTABS_PROFILE_ID is not a numeric profile id'],
    'profile id zero' => ['0', 'SZJN-SERVER-KEY-1234', false, 'PAYTABS_PROFILE_ID is not a numeric profile id'],
    'plain http endpoint' => ['87654', 'SZJN-SERVER-KEY-1234', false, 'PAYTABS_BASE_URL is not https', 'http://secure.paytabs.test'],
]);
