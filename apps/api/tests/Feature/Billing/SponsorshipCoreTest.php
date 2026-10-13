<?php

declare(strict_types=1);

use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Models\Plan;
use App\Modules\Competitions\Models\Invitation;
use App\Modules\Identity\Models\Organization;
use App\Support\Features\Feature;
use App\Support\Features\FeatureFlags;
use App\Support\Features\ReleaseScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Billing\Billing;

/*
|--------------------------------------------------------------------------
| Sponsorship in core (FEEDBACK_R1 §14, item 22; D-R1-13, D-R1-16)
|--------------------------------------------------------------------------
|
| The issuer can cover its invitees' participation fees in core with one switch (mode `all` ↔
| `none`). Organisations have the switch by default. Vouchers from unused passes are redeemable
| in core; campaign coupons stay hidden.
|
*/

beforeEach(function () {
    Storage::fake('private');
    Billing::plans();
    $this->releaseScope(ReleaseScope::Core);
});

it('turns the sponsorship flag on in core, and new organisations have the switch', function () {
    expect(app(FeatureFlags::class)->enabled(Feature::Sponsorship))->toBeTrue();

    $default = DB::selectOne("select column_default from information_schema.columns where table_name = 'organizations' and column_name = 'sponsorship_enabled'");

    expect($default->column_default)->toBe('true');

    $this->getJson('/api/app/v1/app-config')->assertJsonPath('data.features.flags.sponsorship', true);
});

it('covers every invitee with mode all, quotes and checks out the passes in core', function () {
    $spy = Billing::fakeCompetitionActions();
    [$owner, $competition] = Billing::sponsoringIssuer();
    Invitation::factory()->count(2)->create(['competition_id' => $competition->id]);
    Billing::actingAs($owner);
    $uri = "/api/app/v1/competitions/{$competition->public_id}/sponsorship";

    $this->getJson("/api/app/v1/competitions/{$competition->public_id}")->assertJsonPath('data.permissions.can_manage_sponsorship', true);

    $this->putJson($uri, ['mode' => 'all'])->assertOk()->assertJsonPath('data.mode', 'all');
    $this->getJson($uri.'/quote')->assertOk()->assertJsonPath('data.passes_to_buy', 2);

    $this->postJson($uri.'/checkout', ['intent' => 'publish', 'return_url' => Billing::RETURN_URL])
        ->assertCreated()
        ->assertJsonPath('data.purpose', 'sponsorship')
        ->assertJsonPath('data.lines.0.quantity', 2);

    expect($spy)->not->toBeNull();
});

it('redeems a voucher of the organisation in core and refuses campaign coupons', function () {
    $owner = Billing::member();
    Billing::actingAs($owner);
    $voucher = Coupon::factory()->voucher($owner->membership->organization, 20_000)->create();
    $campaign = Coupon::factory()->create(['code' => 'LAUNCH10']);
    $foreignVoucher = Coupon::factory()->voucher(Organization::factory()->create())->create();
    $body = fn (string $code): array => [
        'plan_id' => Plan::query()->where('code', 'pro')->value('public_id'),
        'interval' => 'monthly',
        'return_url' => Billing::RETURN_URL,
        'coupon_code' => $code,
    ];

    $this->postJson('/api/app/v1/billing/checkout/subscription', $body(strtolower($voucher->code)))
        ->assertCreated()
        ->assertJsonPath('data.coupon.code', $voucher->code);

    foreach ([$campaign->code, $foreignVoucher->code] as $code) {
        $this->postJson('/api/app/v1/billing/checkout/subscription', $body($code))
            ->assertNotFound()
            ->assertJsonPath('code', 'feature_disabled')
            ->assertJsonPath('details.feature', 'coupons');
    }
});
