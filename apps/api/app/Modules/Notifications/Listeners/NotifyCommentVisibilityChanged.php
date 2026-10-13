<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Listeners;

use App\Modules\Competitions\Models\Comment;
use App\Modules\Notifications\Services\CompetitionNotifier;
use App\Modules\Notifications\Support\EventPayload;

/**
 * `comment.created` (kind `answer_public`) on `App\Modules\Competitions\Events\CommentVisibilityChanged`
 * when the issuer published a thread (FEEDBACK_R1 §9.2). A thread published by a public answer is
 * skipped (`byReply`): `NotifyCommentPosted` already notifies everyone of that answer.
 */
final class NotifyCommentVisibilityChanged extends QueuedNotificationListener
{
    public function __construct(private readonly CompetitionNotifier $notifier) {}

    /**
     * @param  object  $event  CommentVisibilityChanged
     */
    public function handle(object $event): void
    {
        $to = property_exists($event, 'to') ? $event->to : null;
        $value = $to instanceof \BackedEnum ? $to->value : $to;

        // `?? false`: an event queued before `byReply` existed unserializes without it.
        if ($value !== 'public' || (property_exists($event, 'byReply') && ($event->byReply ?? false) === true)) {
            return;
        }

        $actor = property_exists($event, 'actor') ? $event->actor : null;

        $this->notifier->commentThreadPublished(
            EventPayload::instance($event, 'thread', Comment::class),
            is_object($actor) && property_exists($actor, 'userId') && is_int($actor->userId) ? $actor->userId : null,
        );
    }
}
