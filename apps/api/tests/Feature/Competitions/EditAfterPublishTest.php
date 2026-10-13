<?php

declare(strict_types=1);

use App\Modules\Competitions\Enums\InvitationStatus;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Models\CompetitionAttachment;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Enums\NotificationType;
use App\Support\Features\ReleaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Competitions\Fixtures;

/*
|--------------------------------------------------------------------------
| Editing and extending after publish (FEEDBACK_R1 §8, items 2 and 4)
|--------------------------------------------------------------------------
|
| Rules stay locked after publish; the content and the schedule do not. Participants and
| invitees hear about every change; schedule changes and manual extensions also reach them by
| e-mail. Extend is core, while scheduled or live.
|
*/

beforeEach(function (): void {
    Mail::fake();
    [$this->org, $this->owner] = Fixtures::issuer();
});

function publishedCompetition(object $test, string $state): Competition
{
    $factory = Competition::factory()->withoutFinalWindow();
    $factory = $state === 'live' ? $factory->live() : $factory->scheduled();

    return $factory->create(['organization_id' => $test->org->id, 'created_by_user_id' => $test->owner->id]);
}

/**
 * The channels a user received a notification of the type on.
 *
 * @return list<string>
 */
function channelsFor(User $user, NotificationType $type): array
{
    $sent = Notification::sent($user, $type->notificationClass());

    return $sent->isEmpty() ? [] : $sent->first()->via($user);
}

describe('the edit matrix (§8.1)', function (): void {
    it('edits the content and the schedule while scheduled, never the rules', function (): void {
        $competition = publishedCompetition($this, 'scheduled');
        Fixtures::signIn($this->owner);
        $opens = CarbonImmutable::now()->addDays(2)->startOfHour();

        $this->patchJson("/api/app/v1/competitions/{$competition->public_id}", [
            'title' => 'توريد أجهزة محدّث',
            'description' => 'وصف محدّث للنطاق.',
            'bidding_opens_at' => $opens->toIso8601String(),
            'scheduled_close_at' => $opens->addDays(3)->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.title', 'توريد أجهزة محدّث');

        $this->patchJson("/api/app/v1/competitions/{$competition->public_id}", ['rules' => ['show_prices' => true]])
            ->assertStatus(409)
            ->assertJsonPath('code', 'competition_not_editable');
    });

    it('edits the title and description while live, and adds addenda without removing documents', function (): void {
        $competition = publishedCompetition($this, 'live');
        $attachment = CompetitionAttachment::factory()->create(['competition_id' => $competition->id]);
        Fixtures::signIn($this->owner);

        $this->patchJson("/api/app/v1/competitions/{$competition->public_id}", ['title' => 'عنوان جديد', 'description' => 'وصف جديد'])
            ->assertOk()
            ->assertJsonPath('data.permissions.can_edit', true)
            ->assertJsonPath('data.permissions.can_extend', true);

        $this->patchJson("/api/app/v1/competitions/{$competition->public_id}", ['scheduled_close_at' => now()->addDays(4)->toIso8601String()])
            ->assertStatus(409)
            ->assertJsonPath('details.fields', ['scheduled_close_at']);

        $this->postJson("/api/app/v1/competitions/{$competition->public_id}/attachments", [
            'kind' => 'external_link', 'url' => 'https://docs.example.sa/addendum', 'title' => 'ملحق',
        ])->assertCreated()->assertJsonPath('data.is_addendum', true);

        $this->deleteJson("/api/app/v1/competitions/{$competition->public_id}/attachments/{$attachment->public_id}")
            ->assertStatus(409);
    });

    it('ends every rules summary with the timing sentence', function (): void {
        $competition = publishedCompetition($this, 'scheduled');
        [, , $invitee] = Fixtures::invitee($competition);
        [, , $participant] = Fixtures::participant($competition);

        foreach ([$this->owner, $invitee, $participant] as $user) {
            Fixtures::signIn($user);
            $summary = $this->getJson("/api/app/v1/competitions/{$competition->public_id}")->assertOk()->json('data.rules_summary');

            expect(end($summary))->toBe('قد تطرأ تعديلات في وقت المنافسة، لذا نأمل متابعة الإشعارات.');
        }

        Fixtures::signIn($participant);
        $summary = $this->getJson("/api/app/v1/competitions/{$competition->public_id}", ['Accept-Language' => 'en'])->json('data.rules_summary');
        expect(end($summary))->toBe('Changes to the competition timing may occur, so please follow your notifications.');
    });
});

describe('notifications (§8.1)', function (): void {
    it('tells participants and invitees about a schedule change, by e-mail too, past the throttle', function (): void {
        Notification::fake();
        $competition = publishedCompetition($this, 'scheduled');
        [, , $participant] = Fixtures::participant($competition);
        [, , $invitee] = Fixtures::invitee($competition);
        [, , $declined] = Fixtures::invitee($competition, status: InvitationStatus::Declined);
        Fixtures::signIn($this->owner);

        $this->patchJson("/api/app/v1/competitions/{$competition->public_id}", ['title' => 'عنوان أول'])->assertOk();

        expect(channelsFor($participant, NotificationType::CompetitionUpdated))->toBe(['database', 'push'])
            ->and(channelsFor($invitee, NotificationType::CompetitionUpdated))->toBe(['database', 'push'])
            ->and(channelsFor($declined, NotificationType::CompetitionUpdated))->toBe([])
            ->and(channelsFor($this->owner, NotificationType::CompetitionUpdated))->toBe([]);

        // Inside the 10-minute throttle a schedule change still notifies, with mail.
        $opens = CarbonImmutable::now()->addDays(2)->startOfHour();
        $this->patchJson("/api/app/v1/competitions/{$competition->public_id}", [
            'bidding_opens_at' => $opens->toIso8601String(),
            'scheduled_close_at' => $opens->addDays(3)->toIso8601String(),
        ])->assertOk();

        Notification::assertSentToTimes($invitee, NotificationType::CompetitionUpdated->notificationClass(), 2);
        $last = Notification::sent($invitee, NotificationType::CompetitionUpdated->notificationClass())->last();

        expect($last->via($invitee))->toBe(['database', 'push', 'mail'])
            ->and((string) $last->toMail($invitee)->render())->toContain('قد تطرأ تعديلات في وقت المنافسة');
    });

    it('extends while scheduled in core, moves the published close and notifies invitees by e-mail', function (): void {
        Notification::fake();
        $this->releaseScope(ReleaseScope::Core);
        $competition = publishedCompetition($this, 'scheduled');
        [, , $invitee] = Fixtures::invitee($competition);
        [, , $participant] = Fixtures::participant($competition);
        $newClose = $competition->effective_close_at->addDay()->startOfSecond();
        Fixtures::signIn($this->owner);

        $this->postJson("/api/app/v1/competitions/{$competition->public_id}/extend", [
            'new_close_at' => $newClose->toIso8601String(),
            'reason' => 'طلب المتنافسين وقتاً إضافياً',
        ])->assertOk()->assertJsonPath('data.status', 'scheduled');

        $competition->refresh();

        expect($competition->scheduled_close_at?->equalTo($newClose))->toBeTrue()
            ->and($competition->effective_close_at?->equalTo($newClose))->toBeTrue()
            ->and($competition->invitation_cutoff_at?->equalTo($newClose))->toBeTrue()
            ->and($competition->extension_count)->toBe(1)
            ->and(channelsFor($invitee, NotificationType::CompetitionExtended))->toBe(['database', 'push', 'mail'])
            ->and(channelsFor($participant, NotificationType::CompetitionExtended))->toBe(['database', 'push', 'mail'])
            ->and(channelsFor($this->owner, NotificationType::CompetitionExtended))->toBe(['database', 'push']);
    });

    it('extends while live in core', function (): void {
        Notification::fake();
        $this->releaseScope(ReleaseScope::Core);
        $competition = publishedCompetition($this, 'live');
        [, , $invitee] = Fixtures::invitee($competition);
        $newClose = $competition->effective_close_at->addHour()->startOfSecond();
        Fixtures::signIn($this->owner);

        $this->postJson("/api/app/v1/competitions/{$competition->public_id}/extend", [
            'new_close_at' => $newClose->toIso8601String(),
            'reason' => 'تحديث المستندات',
        ])->assertOk()->assertJsonPath('data.schedule.extension_count', 1);

        expect($competition->refresh()->effective_close_at?->equalTo($newClose))->toBeTrue()
            ->and($competition->scheduled_close_at?->equalTo($newClose))->toBeFalse()
            ->and(channelsFor($invitee, NotificationType::CompetitionExtended))->toBe(['database', 'push', 'mail']);
    });

    it('refuses an extension that is too short with the earliest allowed close', function (): void {
        $competition = publishedCompetition($this, 'scheduled');
        Fixtures::signIn($this->owner);

        $this->postJson("/api/app/v1/competitions/{$competition->public_id}/extend", [
            'new_close_at' => $competition->effective_close_at->addMinute()->toIso8601String(),
            'reason' => 'وقت إضافي',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'extend_invalid')
            ->assertJsonPath('details.min_new_close_at', fn (string $min): bool => CarbonImmutable::parse($min)->equalTo($competition->effective_close_at->addMinutes(5)->startOfSecond())
                || CarbonImmutable::parse($min)->diffInSeconds($competition->effective_close_at->addMinutes(5)) < 1);
    });
});
