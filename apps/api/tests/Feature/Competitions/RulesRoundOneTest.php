<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\CompetitionPreset;
use App\Modules\Catalog\Models\Region;
use App\Modules\Competitions\Enums\IssuerLiveVisibility;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Services\RulesSummary;
use Tests\Support\Competitions\Fixtures;
use Tests\Support\Identity\Accounts;

/*
|--------------------------------------------------------------------------
| Rules of round 1 (FEEDBACK_R1 §5.1, §5.2, §13.5)
|--------------------------------------------------------------------------
|
| R13 is 2–50, R22 ties prices to the rank or the leading status, the simple tier presets carry
| a minimum of 2, and every rules summary tells about the blind issuer and ends with the
| «قد تطرأ تعديلات…» sentence.
|
*/

beforeEach(function (): void {
    Accounts::seedCatalog();
    $this->category = Category::factory()->create();
    $this->region = Region::factory()->create();
    [$this->org, $this->owner] = Fixtures::issuer();
    Fixtures::signIn($this->owner);
});

it('keeps min_participants within 2–50 (R13)', function (int $value, bool $valid) {
    $response = $this->postJson('/api/app/v1/competitions', Fixtures::createBody($this->category, $this->region, [
        'rules' => [...Fixtures::createBody($this->category, $this->region)['rules'], 'min_participants' => $value],
    ]));

    if ($valid) {
        $response->assertCreated()->assertJsonPath('data.rules.min_participants', $value);
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors(['rules.min_participants']);
        expect($response->json('errors')['rules.min_participants'])->toBe([__('competitions.validation.between', ['min' => 2, 'max' => 50])]);
    }
})->with([[1, false], [2, true], [50, true], [51, false]]);

it('needs the rank or the leading status to show prices (R22)', function () {
    $rules = [...Fixtures::createBody($this->category, $this->region)['rules'], 'rank_visibility' => 'none', 'show_prices' => true];

    $response = $this->postJson('/api/app/v1/competitions', Fixtures::createBody($this->category, $this->region, ['rules' => $rules]))
        ->assertUnprocessable();

    expect($response->json('errors')['rules.show_prices'])->toBe(['لإظهار الأسعار اختر إظهار الترتيب أو التصدر.']);

    foreach (['leading_flag', 'full'] as $visibility) {
        $this->postJson('/api/app/v1/competitions', Fixtures::createBody($this->category, $this->region, [
            'rules' => [...$rules, 'rank_visibility' => $visibility],
        ]))->assertCreated();
    }

    $this->postJson('/api/app/v1/competitions', Fixtures::createBody($this->category, $this->region, [
        'rules' => [...$rules, 'show_prices' => false],
    ]))->assertCreated();
});

it('gives the simple tier presets a minimum of 2', function () {
    foreach (['tender_live_simple', 'auction_live_simple'] as $code) {
        expect(CompetitionPreset::query()->where('code', $code)->sole()->rules['min_participants'])->toBe(2);
    }

    expect(CompetitionPreset::query()->get()->every(fn (CompetitionPreset $preset): bool => ($preset->rules['min_participants'] ?? 2) >= 2))->toBeTrue();
});

it('ends every rules summary with the timing sentence and tells about the blind issuer', function () {
    $blind = Competition::factory()->scheduled()->blind()->create(['organization_id' => $this->org->id]);
    $live = Competition::factory()->scheduled()->create(['organization_id' => $this->org->id, 'reserve_price_minor' => 100]);

    foreach (['ar', 'en'] as $locale) {
        $issuer = RulesSummary::lines($blind, $locale, issuer: true);
        $participant = RulesSummary::lines($blind, $locale);

        expect(end($issuer))->toBe(__('competitions.rules_summary.timing_changes', [], $locale))
            ->and(end($participant))->toBe(__('competitions.rules_summary.timing_changes', [], $locale))
            ->and($issuer)->toContain(__('competitions.rules_summary.issuer_blind', [], $locale))
            ->and($participant)->toContain(__('competitions.rules_summary.issuer_blind_participant', [], $locale))
            ->and($participant)->not->toContain(__('competitions.rules_summary.issuer_blind', [], $locale));

        $withReserve = RulesSummary::lines($live, $locale, issuer: true);

        expect(end($withReserve))->toBe(RulesSummary::timingChanges($locale))
            ->and($withReserve)->not->toContain(__('competitions.rules_summary.issuer_blind', [], $locale));
    }

    expect($live->issuer_live_visibility)->toBe(IssuerLiveVisibility::Live)
        ->and(__('competitions.rules_summary.timing_changes', [], 'ar'))->toBe('قد تطرأ تعديلات في وقت المنافسة، لذا نأمل متابعة الإشعارات.')
        ->and(__('competitions.rules_summary.issuer_blind', [], 'en'))->toBe('You will not see prices, rankings or bidder identities before closing; you will see activity signals only.');
});
