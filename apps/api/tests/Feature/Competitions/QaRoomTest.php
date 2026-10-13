<?php

declare(strict_types=1);

use App\Modules\Competitions\Broadcasting\CommentCreatedBroadcast;
use App\Modules\Competitions\Broadcasting\QaChangedBroadcast;
use App\Modules\Competitions\Enums\InvitationStatus;
use App\Modules\Competitions\Models\Comment;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Services\CompetitionChannels;
use App\Modules\Identity\Enums\OrgRole;
use App\Modules\Notifications\Notifications\CommentCreatedNotification;
use App\Support\Audit\AuditLog;
use App\Support\Http\Iso;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Competitions\Fixtures;

/*
|--------------------------------------------------------------------------
| The Q&A room (FEEDBACK_R1 §9, item 12)
|--------------------------------------------------------------------------
|
| Open from publish until `qa_closes_at ?? effective_close_at`. The issuer, participants and
| invitees (sent or viewed) read and post. A question is private until the issuer answers it
| publicly; askers stay anonymous to others. The owner or an admin sets the closing date.
|
*/

beforeEach(function (): void {
    Mail::fake();
    [$this->org, $this->owner] = Fixtures::issuer();
    $this->competition = Competition::factory()->withoutFinalWindow()->live()->create([
        'organization_id' => $this->org->id,
        'created_by_user_id' => $this->owner->id,
    ]);
    [$this->asker, $this->askerOrg, $this->askerUser] = Fixtures::participant($this->competition);
    [$this->other, $this->otherOrg, $this->otherUser] = Fixtures::participant($this->competition);
    [$this->invitation, $this->inviteeOrg, $this->inviteeUser] = Fixtures::invitee($this->competition, plan: false);
    $this->url = "/api/app/v1/competitions/{$this->competition->public_id}/comments";
});

function askQuestion(object $test, string $body = 'هل يشمل السعر التوصيل؟'): string
{
    Fixtures::signIn($test->askerUser);

    return $test->postJson($test->url, ['body' => $body])
        ->assertCreated()
        ->assertJsonPath('data.visibility', 'private')
        ->assertJsonPath('data.author', ['kind' => 'me'])
        ->json('data.id');
}

/**
 * @return list<string> ids of the threads the user sees
 */
function threadIds(object $test, $user, string $query = ''): array
{
    Fixtures::signIn($user);

    return array_column($test->getJson($test->url.$query)->assertOk()->json('data'), 'id');
}

describe('who reads and posts', function (): void {
    it('lets the issuer, participants and open invitees in, refuses closed invitees and hides it from strangers', function (): void {
        foreach ([$this->owner, $this->askerUser, $this->inviteeUser] as $user) {
            Fixtures::signIn($user);
            $this->getJson($this->url)->assertOk()->assertJsonPath('meta.qa.open', true)->assertJsonPath('meta.qa.can_post', true);
        }

        [, , $viewed] = Fixtures::invitee($this->competition, status: InvitationStatus::Viewed);
        Fixtures::signIn($viewed);
        $this->postJson($this->url, ['body' => 'سؤال من مدعو'])->assertCreated()->assertJsonPath('data.visibility', 'private');

        foreach ([InvitationStatus::Declined, InvitationStatus::Expired] as $status) {
            [, , $closed] = Fixtures::invitee($this->competition, status: $status);
            Fixtures::signIn($closed);
            $this->getJson($this->url)->assertForbidden();
            $this->postJson($this->url, ['body' => 'سؤال'])->assertForbidden();
        }

        [, $stranger] = Fixtures::supplier();
        Fixtures::signIn($stranger);
        $this->getJson($this->url)->assertNotFound();
    });

    it('has no room in draft', function (): void {
        $draft = Fixtures::draft($this->org, $this->owner);
        Fixtures::signIn($this->owner);

        $this->getJson("/api/app/v1/competitions/{$draft->public_id}/comments")
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.qa.can_post', false);
        $this->postJson("/api/app/v1/competitions/{$draft->public_id}/comments", ['body' => 'إعلان'])->assertForbidden();
    });

    it('stays open after the close until the issuer date, then answers 409 with the closing time', function (): void {
        $closed = Competition::factory()->closed()->create(['organization_id' => $this->org->id, 'created_by_user_id' => $this->owner->id]);
        $url = "/api/app/v1/competitions/{$closed->public_id}/comments";
        Fixtures::signIn($this->owner);

        $this->postJson($url, ['body' => 'إعلان'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'comments_closed')
            ->assertJsonPath('details.closes_at', Iso::format($closed->effective_close_at))
            ->assertJsonPath('message', 'أُغلقت غرفة الأسئلة.');

        $closed->forceFill(['qa_closes_at' => now()->addDay()])->save();
        $this->postJson($url, ['body' => 'توضيح بعد الإغلاق'])->assertCreated();
    });

    it('follows extensions while the closing date is null', function (): void {
        $this->travelTo($this->competition->effective_close_at->addMinute());
        Fixtures::signIn($this->askerUser);
        $this->postJson($this->url, ['body' => 'سؤال متأخر'])->assertStatus(409);

        $this->competition->forceFill(['effective_close_at' => now()->addHour()])->save();
        $this->postJson($this->url, ['body' => 'سؤال بعد التمديد'])->assertCreated();
    });

    it('throttles posts to 10 per hour per user per competition', function (): void {
        Fixtures::signIn($this->askerUser);

        for ($i = 0; $i < 10; $i++) {
            $this->postJson($this->url, ['body' => "سؤال {$i}"])->assertCreated();
        }

        $this->postJson($this->url, ['body' => 'سؤال زائد'])->assertStatus(429)->assertJsonPath('code', 'too_many_requests');
    });
});

describe('visibility', function (): void {
    it('keeps a question private until the issuer answers it publicly', function (): void {
        $question = askQuestion($this);

        expect(threadIds($this, $this->otherUser))->toBe([])
            ->and(threadIds($this, $this->inviteeUser))->toBe([])
            ->and(threadIds($this, $this->owner))->toBe([$question])
            ->and(threadIds($this, $this->owner, '?filter=unanswered'))->toBe([$question]);

        Fixtures::signIn($this->owner);
        $this->getJson($this->url)->assertJsonPath('meta.qa.unanswered_count', 1);
        $this->postJson($this->url, ['body' => 'نعم، يشمل التوصيل.', 'parent_id' => $question])
            ->assertCreated()
            ->assertJsonPath('data.visibility', 'public');

        expect(threadIds($this, $this->otherUser))->toBe([$question])
            ->and(threadIds($this, $this->inviteeUser))->toBe([$question])
            ->and(threadIds($this, $this->owner, '?filter=unanswered'))->toBe([]);

        $comment = Comment::query()->where('public_id', $question)->sole();
        expect($comment->answered_at)->not->toBeNull()->and($comment->visibility->value)->toBe('public');
    });

    it('answers privately and publishes later through PATCH', function (): void {
        $question = askQuestion($this);
        Fixtures::signIn($this->owner);

        $this->postJson($this->url, ['body' => 'سنرسل التفاصيل لاحقاً.', 'parent_id' => $question, 'visibility' => 'private'])
            ->assertCreated()
            ->assertJsonPath('data.visibility', 'private');

        expect(threadIds($this, $this->otherUser))->toBe([])
            ->and(threadIds($this, $this->askerUser))->toBe([$question]);

        Event::fake([QaChangedBroadcast::class]);
        Fixtures::signIn($this->owner);
        $this->patchJson("{$this->url}/{$question}", ['visibility' => 'public'])
            ->assertOk()
            ->assertJsonPath('data.visibility', 'public')
            ->assertJsonPath('data.replies.0.visibility', 'public');

        expect(threadIds($this, $this->otherUser))->toBe([$question])
            ->and(AuditLog::query()->where('action', 'comment.visibility_changed')->count())->toBe(1);

        Event::assertDispatched(QaChangedBroadcast::class, fn (QaChangedBroadcast $e): bool => $e->broadcastAs() === 'qa.changed'
            && $e->commentId === $question
            && count($e->channels) === 3
            && array_keys($e->broadcastWith()) === ['competition_id', 'comment_id', 'server_time']);
    });

    it('lets only the issuer manage visibility, and only on questions', function (): void {
        $question = askQuestion($this);
        $this->postJson($this->url, ['body' => 'سؤال', 'visibility' => 'public'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['visibility']);
        $this->patchJson("{$this->url}/{$question}", ['visibility' => 'public'])->assertForbidden();

        Fixtures::signIn($this->owner);
        $announcement = $this->postJson($this->url, ['body' => 'إعلان للجميع', 'visibility' => 'private'])
            ->assertCreated()
            ->assertJsonPath('data.visibility', 'public')
            ->json('data.id');

        $this->patchJson("{$this->url}/{$announcement}", ['visibility' => 'private'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['visibility']);
    });

    it('never lets another organisation reply under a private question', function (): void {
        $question = askQuestion($this);
        Fixtures::signIn($this->otherUser);

        $this->postJson($this->url, ['body' => 'وأنا أيضاً', 'parent_id' => $question])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id']);
    });
});

describe('the author projection', function (): void {
    it('shows names to the issuer only, aliases to nobody else, and invitees as invitees', function (): void {
        $question = askQuestion($this);
        Fixtures::signIn($this->inviteeUser);
        $inviteeQuestion = $this->postJson($this->url, ['body' => 'هل يمكن التسليم على دفعات؟'])->json('data.id');

        Fixtures::signIn($this->owner);
        $this->postJson($this->url, ['body' => 'نعم.', 'parent_id' => $question])->assertCreated();
        $this->postJson($this->url, ['body' => 'نعم.', 'parent_id' => $inviteeQuestion])->assertCreated();

        $threads = collect($this->getJson($this->url)->json('data'))->keyBy('id');

        expect($threads[$question]['author'])->toBe(['kind' => 'participant', 'alias_no' => $this->asker->alias_no, 'organization_name' => $this->askerOrg->name])
            ->and($threads[$inviteeQuestion]['author'])->toBe(['kind' => 'invitee', 'organization_name' => $this->inviteeOrg->name])
            ->and($threads[$question]['replies'][0]['author']['kind'])->toBe('issuer');

        Fixtures::signIn($this->otherUser);
        $seen = $this->getJson($this->url)->assertOk();
        $others = collect($seen->json('data'))->keyBy('id');

        expect($others[$question]['author'])->toBe(['kind' => 'participant'])
            ->and($others[$inviteeQuestion]['author'])->toBe(['kind' => 'participant'])
            ->and((string) json_encode($seen->json()))->not->toContain($this->askerOrg->name)->not->toContain($this->inviteeOrg->name);

        Fixtures::signIn($this->inviteeUser);
        expect(collect($this->getJson($this->url)->json('data'))->keyBy('id')[$inviteeQuestion]['author'])->toBe(['kind' => 'me']);
    });
});

describe('the closing date', function (): void {
    it('is set by the owner or an admin within the bounds', function (): void {
        $admin = Fixtures::member($this->org, OrgRole::Admin);
        $member = Fixtures::member($this->org);
        $qa = "/api/app/v1/competitions/{$this->competition->public_id}/qa";
        $max = $this->competition->effective_close_at->addDays(14);

        Fixtures::signIn($member);
        $this->putJson($qa, ['closes_at' => now()->addDay()->toIso8601String()])->assertForbidden();

        Fixtures::signIn($this->askerUser);
        $this->putJson($qa, ['closes_at' => now()->addDay()->toIso8601String()])->assertForbidden();

        Fixtures::signIn($admin);
        $this->putJson($qa, ['closes_at' => now()->subMinute()->toIso8601String()])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'qa_closes_at_invalid')
            ->assertJsonPath('details.max', Iso::format($max));
        $this->putJson($qa, ['closes_at' => $max->addMinute()->toIso8601String()])->assertUnprocessable();

        $closes = $max->subHour()->startOfSecond();
        $this->putJson($qa, ['closes_at' => $closes->toIso8601String()])
            ->assertOk()
            ->assertJsonPath('data.closes_at', Iso::format($closes))
            ->assertJsonPath('data.effective_closes_at', Iso::format($closes))
            ->assertJsonPath('data.open', true);

        Fixtures::signIn($this->owner);
        $this->putJson($qa, ['closes_at' => null])
            ->assertOk()
            ->assertJsonPath('data.closes_at', null)
            ->assertJsonPath('data.effective_closes_at', Iso::format($this->competition->effective_close_at));

        $this->getJson("/api/app/v1/competitions/{$this->competition->public_id}")
            ->assertOk()
            ->assertJsonPath('data.permissions.can_manage_qa', true)
            ->assertJsonPath('data.permissions.can_comment', true)
            ->assertJsonPath('data.qa.open', true)
            ->assertJsonPath('data.counts.unanswered_questions', 0);

        Fixtures::signIn($member);
        $this->getJson("/api/app/v1/competitions/{$this->competition->public_id}")->assertJsonPath('data.permissions.can_manage_qa', false);

        Fixtures::signIn($this->inviteeUser);
        $this->getJson("/api/app/v1/competitions/{$this->competition->public_id}")
            ->assertJsonPath('data.permissions.can_comment', true)
            ->assertJsonPath('data.qa.closes_at', null);
    });

    it('refuses a closing date on a finished competition', function (): void {
        $this->competition->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save();
        Fixtures::signIn($this->owner);

        $this->putJson("/api/app/v1/competitions/{$this->competition->public_id}/qa", ['closes_at' => now()->addDay()->toIso8601String()])
            ->assertStatus(409)
            ->assertJsonPath('code', 'competition_not_editable');
    });
});

describe('realtime and notifications', function (): void {
    it('sends a private question only to the issuer and the asker channel', function (): void {
        Event::fake([CommentCreatedBroadcast::class]);
        askQuestion($this);

        $channels = Event::dispatched(CommentCreatedBroadcast::class)->map(fn (array $args) => $args[0]->channel)->all();

        expect($channels)->toEqualCanonicalizing([
            CompetitionChannels::issuer($this->competition),
            CompetitionChannels::participant($this->competition, $this->askerOrg->public_id),
        ]);
    });

    it('sends a public comment to every participant channel', function (): void {
        Event::fake([CommentCreatedBroadcast::class]);
        Fixtures::signIn($this->owner);
        $this->postJson($this->url, ['body' => 'إعلان للجميع'])->assertCreated();

        expect(Event::dispatched(CommentCreatedBroadcast::class))->toHaveCount(3);
    });

    it('notifies per kind: question, private answer, public answer and announcement', function (): void {
        Notification::fake();
        $question = askQuestion($this);

        Notification::assertSentTo($this->owner, CommentCreatedNotification::class, fn ($n): bool => $n->params['kind'] === 'question');
        Notification::assertNotSentTo($this->otherUser, CommentCreatedNotification::class);

        Fixtures::signIn($this->owner);
        $this->postJson($this->url, ['body' => 'إجابة خاصة', 'parent_id' => $question, 'visibility' => 'private'])->assertCreated();

        Notification::assertSentTo($this->askerUser, CommentCreatedNotification::class, fn ($n): bool => $n->params['kind'] === 'answer_private');
        Notification::assertNotSentTo($this->otherUser, CommentCreatedNotification::class);
        Notification::assertNotSentTo($this->inviteeUser, CommentCreatedNotification::class);

        $this->patchJson("{$this->url}/{$question}", ['visibility' => 'public'])->assertOk();

        foreach ([$this->otherUser, $this->inviteeUser] as $user) {
            Notification::assertSentTo($user, CommentCreatedNotification::class, fn ($n): bool => $n->params['kind'] === 'answer_public');
        }

        $this->postJson($this->url, ['body' => 'إعلان'])->assertCreated();

        Notification::assertSentTo($this->inviteeUser, CommentCreatedNotification::class, fn ($n): bool => $n->params['kind'] === 'announcement');
        Notification::assertNotSentTo($this->owner, CommentCreatedNotification::class, fn ($n): bool => $n->params['kind'] !== 'question');
    });

    it('notifies a public answer that publishes a private question once, not twice', function (): void {
        Notification::fake();
        $question = askQuestion($this);

        Fixtures::signIn($this->owner);
        $this->postJson($this->url, ['body' => 'إجابة للجميع', 'parent_id' => $question, 'visibility' => 'public'])->assertCreated();

        foreach ([$this->askerUser, $this->otherUser, $this->inviteeUser] as $user) {
            Notification::assertSentToTimes($user, CommentCreatedNotification::class, 1);
            Notification::assertSentTo($user, CommentCreatedNotification::class, fn ($n): bool => $n->params['kind'] === 'answer_public');
        }
    });
});
