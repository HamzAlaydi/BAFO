<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Actions;

use App\Modules\Competitions\Data\Viewer;
use App\Modules\Competitions\Enums\CommentVisibility;
use App\Modules\Competitions\Events\CommentPosted;
use App\Modules\Competitions\Events\CommentVisibilityChanged;
use App\Modules\Competitions\Models\Comment;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Services\QaRoom;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Actor;
use App\Support\Exceptions\ApiException;
use App\Support\Http\Iso;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A Q&A message (API.md §1.4 `POST …/comments`, FEEDBACK_R1 §9). Posting is open from publish
 * until the Q&A close (`qa_closes_at ?? effective_close_at`) while the competition is scheduled,
 * live, closed or in a BAFO round; otherwise 409 `comments_closed` with `details.closes_at`.
 *
 *   participant, invitee   a top-level question (private), or a reply under its own organization's
 *                          question (it inherits the thread's visibility); never a `visibility`
 *   issuer                 a reply under any question (`visibility` public by default: the whole
 *                          thread becomes public; private keeps it private), or a top-level
 *                          announcement (always public)
 *
 * One level of replies: a reply's parent is always a top-level comment. The first issuer reply
 * stamps the question's `answered_at`.
 */
final readonly class PostComment
{
    public function __construct(private QaRoom $room) {}

    public function handle(
        Competition $competition,
        Viewer $viewer,
        string $body,
        ?Comment $parent,
        Actor $actor,
        ?CommentVisibility $visibility = null,
    ): Comment {
        return DB::transaction(function () use ($competition, $viewer, $body, $parent, $actor, $visibility): Comment {
            $locked = Competition::query()->whereKey($competition->id)->sharedLock()->firstOrFail();

            if (! $this->room->canRead($locked, $viewer) || $locked->isDraft()) {
                throw new ApiException(errorCode: 'forbidden', status: 403);
            }

            if (! $this->room->isOpen($locked)) {
                throw new ApiException(
                    errorCode: 'comments_closed',
                    messageKey: 'competitions.errors.comments_closed',
                    status: 409,
                    details: ['closes_at' => Iso::format($this->room->effectiveClosesAt($locked))],
                );
            }

            if (! $viewer->isIssuer() && $visibility !== null) {
                $message = __('validation.prohibited', ['attribute' => __('competitions.attributes.visibility')]);

                throw ValidationException::withMessages(['visibility' => [is_string($message) ? $message : 'prohibited']]);
            }

            if ($parent !== null && ! $viewer->isIssuer() && $parent->author_organization_id !== $viewer->organizationId) {
                throw new ApiException(errorCode: 'forbidden', status: 403);
            }

            $thread = $parent !== null ? Comment::query()->whereKey($parent->id)->lockForUpdate()->firstOrFail() : null;
            $published = false;

            if ($thread === null) {
                // A question is private until answered publicly (D-R1-07); announcements are public.
                $commentVisibility = $viewer->isIssuer() ? CommentVisibility::Public : CommentVisibility::Private;
            } else {
                if ($viewer->isIssuer() && ($visibility ?? CommentVisibility::Public) === CommentVisibility::Public && ! $thread->isPublic()) {
                    $this->publish($thread);
                    $published = true;
                }

                $commentVisibility = $thread->visibility;

                if ($viewer->isIssuer() && ! $thread->is_issuer && $thread->answered_at === null) {
                    $thread->forceFill(['answered_at' => now()])->save();
                }
            }

            $comment = new Comment;
            $comment->forceFill([
                'competition_id' => $locked->id,
                'parent_id' => $thread?->id,
                'author_user_id' => $actor->userId,
                'author_organization_id' => $viewer->organizationId,
                'author_participant_id' => $viewer->participant?->id,
                'is_issuer' => $viewer->isIssuer(),
                'body' => trim($body),
                'visibility' => $commentVisibility,
            ])->save();

            AuditLogger::log('comment.posted', $comment, meta: [
                'competition_id' => $locked->public_id,
                'reply' => $thread !== null,
                'visibility' => $commentVisibility->value,
            ], actor: $actor, organizationId: $viewer->organizationId);

            event(new CommentPosted($comment, $actor));

            if ($published && $thread !== null) {
                event(new CommentVisibilityChanged($thread, CommentVisibility::Private, CommentVisibility::Public, $actor, byReply: true));
            }

            return $comment;
        });
    }

    /**
     * The whole thread becomes public (the question and its replies).
     */
    private function publish(Comment $thread): void
    {
        $thread->forceFill(['visibility' => CommentVisibility::Public])->save();

        Comment::query()->where('parent_id', $thread->id)->update(['visibility' => CommentVisibility::Public->value]);
    }
}
