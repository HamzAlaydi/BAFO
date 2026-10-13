<?php

declare(strict_types=1);

use App\Modules\Bidding\Broadcasting\IssuerLiveUpdated;
use App\Modules\Bidding\Broadcasting\OfferAcceptedBroadcast;
use App\Modules\Bidding\Broadcasting\ParticipantLiveUpdated;
use App\Modules\Bidding\Enums\IssuerView;
use App\Modules\Bidding\Services\VisibilityProjector;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Region;
use App\Modules\Competitions\Actions\CloseDueCompetition;
use App\Modules\Competitions\Database\Factories\CompetitionFactory;
use App\Modules\Competitions\Enums\CompetitionStatus;
use App\Modules\Competitions\Enums\MustBeat;
use App\Modules\Competitions\Enums\RankVisibility;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Integrations\Models\WebhookEndpoint;
use App\Modules\Integrations\Models\WebhookEvent;
use App\Support\Features\ReleaseScope;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Bidding\Scenario;
use Tests\Support\Competitions\Fixtures;
use Tests\Support\Identity\Accounts;

/*
|--------------------------------------------------------------------------
| The issuer is blind until the close (FEEDBACK_R1 §5.2, item 9)
|--------------------------------------------------------------------------
|
| While `issuer_live_visibility = blind_until_close` and the competition has not closed, every
| issuer-facing surface hides amounts, the ranking, the leader and who offered what; counts, the
| activity feed and the improved / not-improved signals stay. The close reveals everything; a
| competition cancelled from live stays blind (D-R1-03).
|
*/

/**
 * Three bidders on a blind live tender: participant 1 leads with 9 123 400, then 0 with
 * 9 234 500, then 2 with 9 345 600.
 *
 * @param  array<string, mixed>  $rules
 */
function blindScenario(object $test, array $rules = [], ?Closure $state = null): Scenario
{
    $s = Scenario::make($test, $state ?? fn (CompetitionFactory $f) => $f->withoutFinalWindow()->live()->blind(), 3, [
        'start_price_minor' => 10_000_000,
        'reserve_price_minor' => 8_123_400,
        'min_step_bps' => 50,
        'min_step_minor' => null,
        'must_beat' => MustBeat::Own,
        'rank_visibility' => RankVisibility::Full,
        'show_prices' => true,
        'auto_extend_enabled' => false,
        'auto_extend_window_seconds' => null,
        'auto_extend_by_seconds' => null,
        'auto_extend_max' => null,
        'hard_stop_at' => null,
        ...$rules,
    ]);

    $s->offer(0, 9_234_500)->assertCreated();
    $s->offer(1, 9_123_400)->assertCreated();
    $s->offer(2, 9_345_600)->assertCreated();

    return $s;
}

/**
 * Nothing in the payload names a bidder or carries an amount.
 */
function assertBlindPayload(Scenario $s, mixed $payload): void
{
    $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);

    foreach (['9234500', '9123400', '9345600', '8123400'] as $amount) {
        expect($json)->not->toContain($amount);
    }

    foreach ($s->participants as $participant) {
        expect($json)->not->toContain($participant->public_id)
            ->not->toContain($participant->organization->public_id)
            ->not->toContain($participant->organization->name);
    }
}

describe('while live and blind', function () {
    it('gives the issuer counts, activity and signals only on GET …/live', function () {
        $s = blindScenario($this);
        $s->actingAs($s->issuer);

        $live = $this->getJson($s->url('live'))->assertOk()->json('data');

        expect($live['issuer_view'])->toBe('blind_until_close')
            ->and($live['leader'])->toBeNull()
            ->and($live['reserve_met'])->toBeNull()
            ->and($live['ranking'])->toBe([])
            ->and($live['metrics'])->toMatchArray([
                'offers_count' => 3,
                'participants_joined' => 3,
                'participants_with_offers' => 3,
                'improvement_vs_start_bps' => null,
                'best_improvements_count' => 2,
            ])
            ->and($live['activity'])->toHaveCount(3)
            ->and(array_column($live['activity'], 'seq'))->toBe([3, 2, 1])
            ->and(array_column($live['activity'], 'improved_best'))->toBe([false, true, true])
            ->and(array_keys($live['activity'][0]))->toBe(['seq', 'accepted_at', 'improved_best'])
            ->and($live['online_participants_count'])->toBe(0)
            ->and($live['last_change'])->toBe(['kind' => 'snapshot', 'reason' => null, 'signal' => null]);

        assertBlindPayload($s, $live);
    });

    it('hides the leading amount from the competition and the issuer list', function () {
        $s = blindScenario($this);
        $s->actingAs($s->issuer);

        $show = $this->getJson($s->url())->assertOk();
        $show->assertJsonPath('data.leading_amount_minor', null)
            ->assertJsonPath('data.issuer_view', 'blind_until_close')
            ->assertJsonPath('data.rules.issuer_live_visibility', 'blind_until_close')
            ->assertJsonPath('data.live.issuer_view', 'blind_until_close');

        $list = $this->getJson('/api/app/v1/competitions?role=issuer')->assertOk();
        expect(collect($list->json('data'))->firstWhere('id', $s->competition->public_id)['leading_amount_minor'])->toBeNull();

        assertBlindPayload($s, [$show->json('data.live'), $show->json('data.leading_amount_minor'), $list->json('data')]);
    });

    it('answers GET …/offers with no rows and the reason in meta', function () {
        $s = blindScenario($this);
        $s->actingAs($s->issuer);

        $this->getJson($s->url('offers'))
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.issuer_view', 'blind_until_close');
    });

    it('anonymises the offer log and keeps the improved flag', function () {
        $s = blindScenario($this);
        $s->actingAs($s->issuer);

        $log = $this->getJson($s->url('offers/log'))
            ->assertOk()
            ->assertJsonPath('meta.issuer_view', 'blind_until_close')
            ->json('data');

        expect($log)->toHaveCount(3)
            ->and(array_column($log, 'participant'))->toBe([null, null, null])
            ->and(array_column($log, 'amount_minor'))->toBe([null, null, null])
            ->and(array_column($log, 'improved_best'))->toBe([true, true, false]);

        assertBlindPayload($s, $log);
    });

    it('broadcasts no amount, organisation or alias on the issuer channel', function () {
        Event::fake([IssuerLiveUpdated::class, OfferAcceptedBroadcast::class, ParticipantLiveUpdated::class]);
        $s = blindScenario($this);

        Event::assertDispatched(IssuerLiveUpdated::class, 3);
        Event::assertDispatched(OfferAcceptedBroadcast::class, 3);

        foreach (Event::dispatched(IssuerLiveUpdated::class) as [$event]) {
            expect($event->broadcastWith()['issuer_view'])->toBe('blind_until_close')
                ->and($event->broadcastWith()['ranking'])->toBe([]);
            assertBlindPayload($s, $event->broadcastWith());
        }

        foreach (Event::dispatched(OfferAcceptedBroadcast::class) as [$event]) {
            $entry = $event->broadcastWith();

            expect($entry['participant'])->toBeNull()
                ->and($entry['amount_minor'])->toBeNull()
                ->and($entry)->toHaveKey('improved_best')
                ->and(json_encode($entry))->not->toContain('alias_no');
            assertBlindPayload($s, $entry);
        }
    });

    it('keeps the participants view unchanged and tells them the issuer is blind', function () {
        $s = blindScenario($this);
        $s->actingAs($s->bidder(0));

        $live = $this->getJson($s->url('live'))->assertOk()->json('data');
        $competition = $this->getJson($s->url())->assertOk();

        expect($live['rank'])->toBe(2)
            ->and($live['leading_amount_minor'])->toBe(9_123_400)
            ->and($competition->json('data.rules.issuer_live_visibility'))->toBe('blind_until_close')
            ->and($competition->json('data.rules_summary'))->toContain(__('competitions.rules_summary.issuer_blind_participant'));
    });
});

describe('the reveal', function () {
    it('shows everything to the issuer after the close', function () {
        Queue::fake();
        $s = blindScenario($this);

        $this->travelTo($s->competition->effective_close_at->addSecond());
        app(CloseDueCompetition::class)->handle($s->competition->id);
        expect($s->refresh()->status)->toBe(CompetitionStatus::Closed);

        $s->actingAs($s->issuer);
        $live = $this->getJson($s->url('live'))->assertOk()->json('data');

        expect($live['issuer_view'])->toBe('full')
            ->and($live['leader']['amount_minor'])->toBe(9_123_400)
            ->and($live['leader']['participant_id'])->toBe($s->participant(1)->public_id)
            ->and($live['ranking'])->toHaveCount(3)
            ->and($live['reserve_met'])->toBeFalse();

        $this->getJson($s->url('offers'))->assertOk()
            ->assertJsonPath('meta.issuer_view', 'full')
            ->assertJsonPath('data.0.current_amount_minor', 9_123_400);

        $log = $this->getJson($s->url('offers/log'))->assertOk()->json('data');
        expect($log[1]['participant']['id'])->toBe($s->participant(1)->public_id)
            ->and($log[1]['amount_minor'])->toBe(9_123_400)
            ->and($log[1]['improved_best'])->toBeTrue();

        $this->getJson($s->url())->assertOk()
            ->assertJsonPath('data.leading_amount_minor', 9_123_400)
            ->assertJsonPath('data.issuer_view', 'full');
    });

    it('keeps a competition cancelled from live blind for ever', function () {
        $s = blindScenario($this);
        $s->competition->forceFill([
            'status' => CompetitionStatus::Cancelled,
            'cancelled_at' => now(),
        ])->save();
        $s->refresh();

        expect(app(VisibilityProjector::class)->issuerView($s->competition))->toBe(IssuerView::BlindUntilClose);

        $s->actingAs($s->issuer);
        $this->getJson($s->url('offers'))->assertOk()->assertJsonPath('data', []);
        $live = $this->getJson($s->url('live'))->assertOk()->json('data');

        expect($live['ranking'])->toBe([])->and($live['leader'])->toBeNull();
        assertBlindPayload($s, $live);
    });

    it('shows amounts during live with the `live` option', function () {
        $s = blindScenario($this, ['issuer_live_visibility' => 'live']);
        $s->actingAs($s->issuer);

        $live = $this->getJson($s->url('live'))->assertOk()->json('data');

        expect($live['issuer_view'])->toBe('full')
            ->and($live['leader']['amount_minor'])->toBe(9_123_400)
            ->and($live['ranking'])->toHaveCount(3)
            ->and($live['activity'])->toHaveCount(3);
    });

    it('keeps the sealed rule: amounts hidden until the offers are opened', function () {
        $s = Scenario::make($this, fn (CompetitionFactory $f) => $f->sealed()->live()->blind(), 2, ['start_price_minor' => 10_000_000]);
        $s->offer(0, 9_234_500)->assertCreated();
        $s->actingAs($s->issuer);

        $live = $this->getJson($s->url('live'))->assertOk()->json('data');

        expect($live['issuer_view'])->toBe('sealed_until_close')
            ->and($live['leader'])->toBeNull()
            ->and($live['activity'][0]['improved_best'])->toBeFalse()
            ->and($live['last_change']['signal'])->toBeNull();
    });
});

describe('the rule itself', function () {
    beforeEach(function () {
        Accounts::seedCatalog();
        $this->category = Category::factory()->create();
        $this->region = Region::factory()->create();
        [$this->org, $this->owner] = Fixtures::issuer();
        Fixtures::signIn($this->owner);
    });

    it('defaults new competitions to blind until close', function () {
        $this->postJson('/api/app/v1/competitions', Fixtures::createBody($this->category, $this->region))
            ->assertCreated()
            ->assertJsonPath('data.rules.issuer_live_visibility', 'blind_until_close')
            ->assertJsonPath('data.issuer_view', 'blind_until_close');
    });

    it('refuses the live view in core and accepts it in full', function () {
        $body = Fixtures::createBody($this->category, $this->region, ['preset_code' => 'tender_live_standard']);
        $body['rules']['issuer_live_visibility'] = 'live';

        $this->releaseScope(ReleaseScope::Core);
        $response = $this->postJson('/api/app/v1/competitions', $body)->assertUnprocessable();
        expect($response->json('errors')['rules.issuer_live_visibility'])->toBe([__('errors.feature_disabled_field')]);

        $this->releaseScope(ReleaseScope::Full);
        $this->postJson('/api/app/v1/competitions', $body)
            ->assertCreated()
            ->assertJsonPath('data.rules.issuer_live_visibility', 'live')
            ->assertJsonPath('data.issuer_view', 'full');
    });

    it('keeps a stored live view saving in core', function () {
        $draft = Fixtures::draft($this->org, $this->owner, ['issuer_live_visibility' => 'live', 'preset_code' => 'tender_live_standard']);
        $this->releaseScope(ReleaseScope::Core);

        $this->patchJson('/api/app/v1/competitions/'.$draft->public_id, ['title' => 'عنوان جديد', 'rules' => ['issuer_live_visibility' => 'live']])
            ->assertOk()
            ->assertJsonPath('data.rules.issuer_live_visibility', 'live');
    });
});

describe('full-scope surfaces', function () {
    it('writes offer webhooks without amount or bidder while blind', function () {
        Queue::fake();
        $s = Scenario::make($this, fn (CompetitionFactory $f) => $f->withoutFinalWindow()->live()->blind(), 1, ['start_price_minor' => 10_000_000]);
        $s->issuerOrganization->forceFill(['api_enabled' => true])->save();
        WebhookEndpoint::factory()->for($s->issuerOrganization)->create();

        $s->offer(0, 9_900_000)->assertCreated();

        $object = WebhookEvent::query()->where('type', 'offer.submitted')->sole()->payload['data']['object'];

        expect($object['amount_minor'])->toBeNull()
            ->and($object['participant_id'])->toBeNull()
            ->and($object['organization'])->toBeNull()
            ->and($object['vendor'])->toBeNull();
    });

    it('refuses result and offer-log exports while blind', function (string $type) {
        $s = blindScenario($this);
        $s->issuerOrganization->forceFill(['api_enabled' => true])->save();
        $s->actingAs($s->issuer);

        $this->postJson('/api/app/v1/integrations/exports', ['type' => $type, 'format' => 'csv', 'competition_id' => $s->competition->public_id])
            ->assertStatus(409)
            ->assertJsonPath('code', 'results_hidden_until_close')
            ->assertJsonPath('message', __('bidding.errors.results_hidden_until_close'));
    })->with(['results', 'offer_log']);

    it('answers the public standings with no rows while blind', function () {
        $s = blindScenario($this);
        $publicCompetition = Competition::query()->findOrFail($s->competition->id);

        expect(app(VisibilityProjector::class)->standingRows($publicCompetition, withVendor: true))->toBe([])
            ->and(app(VisibilityProjector::class)->publicResults($publicCompetition)['ranking'])->toBe([])
            ->and(app(VisibilityProjector::class)->publicResults($publicCompetition)['leader_amount_minor'])->toBeNull();
    });
});
