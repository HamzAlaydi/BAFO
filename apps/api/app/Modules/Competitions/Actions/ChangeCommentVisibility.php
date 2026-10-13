<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Actions;

use App\Modules\Competitions\Enums\CommentVisibility;
use App\Modules\Competitions\Events\CommentVisibilityChanged;
use App\Modules\Competitions\Models\Comment;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Actor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * `PATCH /competitions/{competition}/comments/{comment}` (FEEDBACK_R1 §9.2): the issuer publishes
 * a participant's or invitee's question to everyone, or makes it private again. The whole thread
 * (the question and its replies) follows. Audited as `comment.visibility_changed`.
 */
final class ChangeCommentVisibility
{
    public function handle(Comment $comment, CommentVisibility $visibility, Actor $actor): Comment
    {
        if ($comment->parent_id !== null || $comment->is_issuer) {
            $message = __('competitions.validation.qa_question_only');

            throw ValidationException::withMessages(['visibility' => [is_string($message) ? $message : 'qa_question_only']]);
        }

        return DB::transaction(static function () use ($comment, $visibility, $actor): Comment {
            $thread = Comment::query()->whereKey($comment->id)->lockForUpdate()->firstOrFail();
            $from = $thread->visibility;

            if ($from === $visibility) {
                return $thread;
            }

            $thread->forceFill(['visibility' => $visibility])->save();
            Comment::query()->where('parent_id', $thread->id)->update(['visibility' => $visibility->value]);

            AuditLogger::log('comment.visibility_changed', $thread, [
                'visibility' => ['from' => $from->value, 'to' => $visibility->value],
            ], ['competition_id' => $thread->competition()->value('public_id')], $actor, $thread->competition()->value('organization_id'));

            event(new CommentVisibilityChanged($thread, $from, $visibility, $actor));

            return $thread;
        });
    }
}
