<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Services;

use App\Modules\Competitions\Data\Viewer;
use App\Modules\Competitions\Enums\CommentVisibility;
use App\Modules\Competitions\Enums\CompetitionStatus as S;
use App\Modules\Competitions\Enums\InvitationStatus;
use App\Modules\Competitions\Models\Comment;
use App\Modules\Competitions\Models\Competition;
use App\Support\Http\Iso;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;

/**
 * The Q&A room of a competition (FEEDBACK_R1 §9.1, item 12).
 *
 *   opens     at publish (scheduled or live): when the invitations go out; a draft has none
 *   closes    `qa_closes_at ?? effective_close_at` (it follows extensions while null)
 *   readers   the issuer, joined participants and invitees whose invitation is sent or viewed
 *   posting   readers while the status is scheduled, live, closed or bafo_round and before the close
 *
 * A question is private (the issuer and the asker's organisation) until the issuer answers it
 * publicly or publishes the thread (D-R1-07). Announcements are public.
 */
final readonly class QaRoom
{
    /**
     * Statuses in which posting is possible (before the Q&A close).
     *
     * @var list<S>
     */
    public const array POSTING_STATUSES = [S::Scheduled, S::Live, S::Closed, S::BafoRound];

    /**
     * Statuses in which the issuer may still set the closing date.
     *
     * @var list<S>
     */
    public const array SETTINGS_STATUSES = [S::Draft, S::Scheduled, S::Live, S::Closed, S::BafoRound];

    public function effectiveClosesAt(Competition $competition): ?CarbonImmutable
    {
        return $competition->qaEffectiveClosesAt();
    }

    public function isOpen(Competition $competition, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::instance(Date::now());
        $closes = $this->effectiveClosesAt($competition);

        return in_array($competition->status, self::POSTING_STATUSES, true)
            && $closes !== null
            && $now->lessThan($closes);
    }

    /**
     * Who may read the room: the issuer, participants and invitees with an open invitation.
     */
    public function canRead(Competition $competition, Viewer $viewer): bool
    {
        if ($competition->isDraft()) {
            return $viewer->isIssuer();
        }

        return $viewer->isIssuer()
            || $viewer->isParticipant()
            || ($viewer->isInvitee() && in_array($viewer->invitation?->status, [InvitationStatus::Sent, InvitationStatus::Viewed], true));
    }

    public function canPost(Competition $competition, Viewer $viewer): bool
    {
        return ! $competition->isDraft() && $this->canRead($competition, $viewer) && $this->isOpen($competition);
    }

    /**
     * The `qa` block of the competition projections: `{closes_at, effective_closes_at, open}`.
     *
     * @return array{closes_at: string|null, effective_closes_at: string|null, open: bool}
     */
    public function block(Competition $competition): array
    {
        return [
            'closes_at' => Iso::format($competition->qa_closes_at),
            'effective_closes_at' => Iso::format($this->effectiveClosesAt($competition)),
            'open' => $this->isOpen($competition),
        ];
    }

    /**
     * `meta.qa` of `GET …/comments`: the block plus `can_post` and, for the issuer,
     * `unanswered_count`.
     *
     * @return array<string, mixed>
     */
    public function meta(Competition $competition, Viewer $viewer): array
    {
        $meta = [...$this->block($competition), 'can_post' => $this->canPost($competition, $viewer)];

        if ($viewer->isIssuer()) {
            $meta['unanswered_count'] = $this->unansweredCount($competition);
        }

        return $meta;
    }

    /**
     * Top-level questions from participants or invitees the issuer has not answered yet.
     */
    public function unansweredCount(Competition $competition): int
    {
        return Comment::query()
            ->where('competition_id', $competition->id)
            ->whereNull('parent_id')
            ->where('is_issuer', false)
            ->whereNull('answered_at')
            ->count();
    }

    /**
     * The threads (top-level comments) this viewer may see: all for the issuer; public ones and
     * their own organisation's private ones for everyone else.
     *
     * @param  Builder<Comment>  $query
     * @return Builder<Comment>
     */
    public function visibleThreads(Builder $query, Viewer $viewer): Builder
    {
        if ($viewer->isIssuer()) {
            return $query;
        }

        return $query->where(static fn (Builder $q) => $q
            ->where('visibility', CommentVisibility::Public->value)
            ->orWhere('author_organization_id', $viewer->organizationId));
    }

    /**
     * Whether this viewer may see the thread of a comment.
     */
    public function threadVisibleTo(Comment $thread, Viewer $viewer): bool
    {
        return $viewer->isIssuer() || $thread->isPublic() || $thread->author_organization_id === $viewer->organizationId;
    }
}
