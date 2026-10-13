<?php

declare(strict_types=1);

use App\Modules\Bidding\Models\Offer;
use App\Modules\Competitions\Actions\ExtendCompetition;
use App\Modules\Competitions\Contracts\CompetitionTimingService;
use App\Modules\Competitions\Enums\ExtensionKind;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Services\ScheduleCalculator;
use App\Support\Auth\Actor;
use App\Support\Http\Iso;
use App\Support\Settings\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Competitions\Fixtures;

/*
|--------------------------------------------------------------------------
| Join any time until close (FEEDBACK_R1 §7.2, item 5)
|--------------------------------------------------------------------------
|
| `invitation_cutoff_at` equals the effective close (`competitions.invite_cutoff_minutes` = 0)
| and follows every extension: invitees join, and issuers invite, until the competition closes.
|
*/

beforeEach(function (): void {
    Mail::fake();
    Queue::fake();
    [$this->org, $this->owner] = Fixtures::issuer();
});

function liveForJoin(object $test): Competition
{
    return Competition::factory()->withoutFinalWindow()->live()->create([
        'organization_id' => $test->org->id,
        'created_by_user_id' => $test->owner->id,
    ]);
}

it('derives the cutoff from the close at publish, ignoring the final window', function (): void {
    $draft = Fixtures::draft($this->org, $this->owner, ['final_window_minutes' => 60]);
    $opens = $draft->bidding_opens_at;

    app(ScheduleCalculator::class)->derive($draft, $opens);

    expect($draft->invitation_cutoff_at?->equalTo($draft->scheduled_close_at))->toBeTrue()
        ->and($draft->final_window_starts_at?->equalTo($draft->scheduled_close_at?->subHour()))->toBeTrue()
        ->and(config('bafo.competitions.settings')['competitions.invite_cutoff_minutes'])->toBe(0);
});

it('lets an invitee join after the opening and the issuer invite after it', function (): void {
    $competition = liveForJoin($this);
    [$invitation, , $supplier] = Fixtures::invitee($competition);

    Fixtures::signIn($this->owner);
    $this->postJson("/api/app/v1/competitions/{$competition->public_id}/invitations", ['invitations' => [['email' => 'late@supplier.sa']]])
        ->assertCreated();

    Fixtures::signIn($supplier);
    $this->getJson("/api/app/v1/competitions/{$competition->public_id}")
        ->assertOk()
        ->assertJsonPath('data.invitation.join_deadline', Iso::format($competition->effective_close_at))
        ->assertJsonPath('data.access.state', 'join_required')
        ->assertJsonPath('data.permissions.can_join', true);

    $this->postJson("/api/app/v1/invitations/{$invitation->public_id}/join", ['accept_terms' => true])
        ->assertOk()
        ->assertJsonPath('data.viewer_role', 'participant');
});

it('lets an invitee join after an auto extension beyond the original close, and not at the close', function (): void {
    $competition = liveForJoin($this);
    [$invitation, , $supplier] = Fixtures::invitee($competition);
    $originalClose = $competition->effective_close_at;
    $newClose = $originalClose->addMinutes(3);

    DB::transaction(function () use ($competition, $newClose): void {
        $locked = Competition::query()->whereKey($competition->id)->lockForUpdate()->firstOrFail();
        app(CompetitionTimingService::class)->extend($locked, $newClose, ExtensionKind::Auto, Actor::system());
    });

    expect($competition->refresh()->invitation_cutoff_at?->equalTo($newClose))->toBeTrue();

    $this->travelTo($originalClose->addMinute());
    Fixtures::signIn($supplier);
    $this->postJson("/api/app/v1/invitations/{$invitation->public_id}/join", ['accept_terms' => true])->assertOk();

    [$late, , $lateSupplier] = Fixtures::invitee($competition);
    $this->travelTo($newClose);
    Fixtures::signIn($lateSupplier);
    $this->postJson("/api/app/v1/invitations/{$late->public_id}/join", ['accept_terms' => true])
        ->assertStatus(409)
        ->assertJsonPath('code', 'join_deadline_passed');
});

it('moves the cutoff with manual and admin extensions', function (string $kind): void {
    $competition = liveForJoin($this);
    $newClose = $competition->effective_close_at->addHour();
    $actor = $kind === 'admin'
        ? Actor::forAdmin(tap(new class extends Model {})->forceFill(['id' => 9, 'name' => 'Ops']))
        : Actor::forUser($this->owner);

    app(ExtendCompetition::class)->handle($competition, $newClose, 'وقت إضافي للمتنافسين', $actor);

    expect($competition->refresh()->invitation_cutoff_at?->equalTo($newClose))->toBeTrue()
        ->and($competition->effective_close_at?->equalTo($newClose))->toBeTrue();
})->with(['manual', 'admin']);

it('no longer cuts invitations at the final window', function (): void {
    $competition = Competition::factory()->inFinalWindow()->create(['organization_id' => $this->org->id, 'created_by_user_id' => $this->owner->id]);
    [$invitation, , $supplier] = Fixtures::invitee($competition);

    expect($competition->invitation_cutoff_at?->equalTo($competition->effective_close_at))->toBeTrue();

    Fixtures::signIn($supplier);
    $this->postJson("/api/app/v1/invitations/{$invitation->public_id}/join", ['accept_terms' => true])->assertOk();

    expect(Offer::query()->count())->toBe(0);
});

it('backfills scheduled and live competitions in the migration', function (): void {
    $live = liveForJoin($this);
    $live->forceFill(['invitation_cutoff_at' => $live->effective_close_at->subHour()])->save();
    $draft = Fixtures::draft($this->org, $this->owner);
    DB::table('competitions')->where('id', $draft->id)->update(['min_participants' => 1]);

    $migration = require app_path('Modules/Competitions/Database/Migrations/2026_10_14_000410_add_issuer_visibility_and_qa_to_competitions_table.php');
    $migration->down();
    $migration->up();

    expect($live->refresh()->invitation_cutoff_at?->equalTo($live->effective_close_at))->toBeTrue()
        ->and($live->issuer_live_visibility->value)->toBe('blind_until_close')
        ->and($draft->refresh()->min_participants)->toBe(2);
});

it('resets a stored invite cutoff (the old default 60) to 0 and realigns open competitions', function (): void {
    // A database seeded before round 1 keeps its stored row: the reference seeder never overwrites it.
    app(Settings::class)->set('competitions.invite_cutoff_minutes', 60, null);
    $live = liveForJoin($this);
    $live->forceFill(['invitation_cutoff_at' => $live->effective_close_at->subHour()])->save();

    $migration = require app_path('Modules/Competitions/Database/Migrations/2026_10_14_000412_reset_invite_cutoff_setting.php');
    $migration->up();

    expect(app(Settings::class)->get('competitions.invite_cutoff_minutes'))->toBe(0)
        ->and($live->refresh()->invitation_cutoff_at?->equalTo($live->effective_close_at))->toBeTrue();

    $draft = Fixtures::draft($this->org, $this->owner);
    app(ScheduleCalculator::class)->derive($draft, $draft->bidding_opens_at);

    expect($draft->invitation_cutoff_at?->equalTo($draft->scheduled_close_at))->toBeTrue();
});
