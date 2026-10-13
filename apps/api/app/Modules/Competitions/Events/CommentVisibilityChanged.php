<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Events;

use App\Modules\Competitions\Enums\CommentVisibility;
use App\Modules\Competitions\Models\Comment;
use App\Support\Auth\Actor;

/**
 * A Q&A thread changed visibility (FEEDBACK_R1 §9.2): the issuer published a private question
 * (by a public answer or `PATCH …/comments/{comment}`) or made a thread private again. `$thread`
 * is the top-level comment. Realtime sends `qa.changed`; a thread made public notifies everyone,
 * except when a public answer published it (`$byReply`): the answer's own `CommentPosted` already
 * sends that `answer_public` notification, once.
 */
final readonly class CommentVisibilityChanged
{
    public function __construct(
        public Comment $thread,
        public CommentVisibility $from,
        public CommentVisibility $to,
        public Actor $actor,
        public bool $byReply = false,
    ) {}
}
