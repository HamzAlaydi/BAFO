<?php

declare(strict_types=1);

use App\Modules\Bidding\Broadcasting\IssuerLiveUpdated;
use App\Modules\Bidding\Broadcasting\ParticipantLiveUpdated;
use App\Modules\Bidding\Data\LastChange;
use App\Modules\Bidding\Data\OfferAcceptedContext;
use App\Modules\Bidding\Enums\LiveSignal;
use App\Modules\Bidding\Enums\OfferStage;
use App\Modules\Competitions\Database\Factories\CompetitionFactory;
use App\Modules\Competitions\Enums\MustBeat;
use App\Modules\Competitions\Enums\RankVisibility;
use App\Modules\Competitions\Models\Competition;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\Bidding\Scenario;

/*
|--------------------------------------------------------------------------
| Live signals (FEEDBACK_R1 §6.1, items 8 and 9)
|--------------------------------------------------------------------------
|
| `last_change.signal` per recipient: the bidder (became_leader, kept_lead, offer_not_leading),
| the participant who lost the lead (lost_lead) and the issuer (best_improved,
| offer_no_improvement). Participants get signals only in stage `live` with a rank visibility
| that tells them whether they lead; REST reads and replays never carry one.
|
*/

function signalScenario(object $test, RankVisibility $visibility, ?Closure $state = null): Scenario
{
    return Scenario::make($test, $state ?? fn (CompetitionFactory $f) => $f->withoutFinalWindow()->live(), 3, [
        'start_price_minor' => 10_000_000,
        'min_step_bps' => 50,
        'min_step_minor' => null,
        'must_beat' => MustBeat::Own,
        'rank_visibility' => $visibility,
        'show_prices' => false,
        'auto_extend_enabled' => false,
        'auto_extend_window_seconds' => null,
        'auto_extend_by_seconds' => null,
        'auto_extend_max' => null,
        'hard_stop_at' => null,
    ]);
}

/**
 * The signals of the latest live version: participant org public id => signal, plus `issuer`.
 *
 * @return array<string, string|null>
 */
function latestSignals(): array
{
    $issuer = Event::dispatched(IssuerLiveUpdated::class)->map(fn (array $args) => $args[0]->snapshot)->sortBy('v')->last();
    $version = $issuer['v'];
    $signals = ['issuer' => $issuer['last_change']['signal']];

    foreach (Event::dispatched(ParticipantLiveUpdated::class) as [$event]) {
        if ($event->snapshot['v'] === $version) {
            $signals[$event->organizationId] = $event->snapshot['last_change']['signal'];
        }
    }

    return $signals;
}

/**
 * [setup offers [[bidder, amount]], the offer [bidder, amount], expected bidder signal (leading
 * visibilities), other bidder index or null, expected other signal, expected issuer signal].
 *
 * @return array<string, array{0: list<array{0: int, 1: int}>, 1: array{0: int, 1: int}, 2: string, 3: int|null, 4: string|null, 5: string}>
 */
function signalCases(): array
{
    return [
        'first offer' => [[], [0, 9_900_000], 'became_leader', null, null, 'best_improved'],
        'take the lead' => [[[0, 9_900_000]], [1, 9_800_000], 'became_leader', 0, 'lost_lead', 'best_improved'],
        'keep the lead' => [[[0, 9_900_000]], [0, 9_800_000], 'kept_lead', null, null, 'best_improved'],
        'not leading' => [[[0, 9_800_000]], [1, 9_900_000], 'offer_not_leading', 0, null, 'offer_no_improvement'],
    ];
}

$datasets = [];

foreach (['full' => RankVisibility::Full, 'leading_flag' => RankVisibility::LeadingFlag, 'none' => RankVisibility::None] as $name => $visibility) {
    foreach (signalCases() as $case => $values) {
        $datasets["{$name} · {$case}"] = [$visibility, ...$values];
    }
}

it('sends the per-recipient signal for each offer', function (RankVisibility $visibility, array $setup, array $offer, string $bidderSignal, ?int $other, ?string $otherSignal, string $issuerSignal) {
    $s = signalScenario($this, $visibility);
    $leading = $visibility !== RankVisibility::None;

    foreach ($setup as [$index, $amount]) {
        $s->offer($index, $amount)->assertCreated();
    }

    Event::fake([IssuerLiveUpdated::class, ParticipantLiveUpdated::class]);

    [$index, $amount] = $offer;
    $response = $s->offer($index, $amount)->assertCreated();

    $expectedBidder = $leading ? $bidderSignal : null;

    expect($response->json('data.live.last_change'))->toBe(['kind' => 'offer', 'reason' => null, 'signal' => $expectedBidder]);

    $signals = latestSignals();

    expect($signals['issuer'])->toBe($issuerSignal);

    if ($leading) {
        expect($signals[$s->participant($index)->organization->public_id])->toBe($bidderSignal);
    }

    if ($other !== null) {
        expect($signals[$s->participant($other)->organization->public_id] ?? null)->toBe($leading ? $otherSignal : null);
    }

    // A participant that neither bid nor lost the lead never hears a signal.
    expect($signals[$s->participant(2)->organization->public_id] ?? null)->toBeNull();
})->with($datasets);

it('answers a replay and a REST read as a snapshot without a signal', function () {
    $s = signalScenario($this, RankVisibility::LeadingFlag);
    $key = (string) Str::ulid();

    $s->offer(0, 9_900_000, $key)->assertCreated()->assertJsonPath('data.live.last_change.signal', 'became_leader');

    $s->offer(0, 9_900_000, $key)
        ->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.live.last_change', ['kind' => 'snapshot', 'reason' => null, 'signal' => null]);

    $this->getJson($s->url('live'))->assertOk()->assertJsonPath('data.last_change', ['kind' => 'snapshot', 'reason' => null, 'signal' => null]);

    $s->actingAs($s->issuer);
    $this->getJson($s->url('live'))->assertOk()->assertJsonPath('data.last_change', ['kind' => 'snapshot', 'reason' => null, 'signal' => null]);
});

it('gives participants no signal in the initial stage while the issuer still hears it', function () {
    $s = signalScenario($this, RankVisibility::Full, fn (CompetitionFactory $f) => $f->live());
    expect($s->competition->phaseAt(now())?->value)->toBe('initial');

    Event::fake([IssuerLiveUpdated::class, ParticipantLiveUpdated::class]);

    $s->offer(0, 9_900_000)->assertCreated()->assertJsonPath('data.live.last_change.signal', null);

    expect(latestSignals()['issuer'])->toBe('best_improved');
});

it('gives nobody a signal for a sealed offer', function () {
    $s = Scenario::make($this, fn (CompetitionFactory $f) => $f->sealed()->live(), 2, ['start_price_minor' => 10_000_000]);

    Event::fake([IssuerLiveUpdated::class, ParticipantLiveUpdated::class]);

    $s->offer(0, 9_900_000)->assertCreated()->assertJsonPath('data.live.last_change.signal', null);

    expect(latestSignals()['issuer'])->toBeNull();
});

it('gives nobody a signal for a BAFO offer or a non-offer change', function () {
    $competition = Competition::factory()->live()->make(['rank_visibility' => RankVisibility::Full]);
    $context = new OfferAcceptedContext(true, true, null, [1], false, 3, true, 1, 1, null);

    expect(LastChange::offer($context, OfferStage::Bafo)->toIssuerArray()['signal'])->toBeNull()
        ->and(LastChange::offer($context, OfferStage::Bafo)->toParticipantArray(1, $competition)['signal'])->toBeNull()
        ->and(LastChange::offer($context, OfferStage::Live)->toParticipantArray(1, $competition)['signal'])->toBe('became_leader')
        ->and(LastChange::offer($context, OfferStage::Live)->toIssuerArray()['signal'])->toBe('best_improved')
        ->and(LastChange::snapshot()->toIssuerArray())->toBe(['kind' => 'snapshot', 'reason' => null, 'signal' => null])
        ->and(LiveSignal::LostLead->label('ar'))->toBe('تجاوزك متنافس آخر، ولم يعد عرضك متصدراً');
});

it('records improved_best on the ledger row', function () {
    $s = signalScenario($this, RankVisibility::LeadingFlag);

    $s->offer(0, 9_900_000)->assertCreated();
    $s->offer(1, 9_950_000)->assertCreated();
    $s->offer(1, 9_850_000)->assertCreated();

    expect($s->competition->offers()->orderBy('seq')->pluck('improved_best')->all())->toBe([true, false, true]);
});
