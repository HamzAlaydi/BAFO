<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Listeners;

use App\Modules\Competitions\Broadcasting\CommentCreatedBroadcast;
use App\Modules\Competitions\Events\CommentPosted;
use App\Modules\Competitions\Http\Resources\CommentResource;
use App\Modules\Competitions\Models\Comment;
use App\Modules\Competitions\Models\Participant;
use App\Modules\Competitions\Services\CompetitionChannels;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Http\Request;

/**
 * `comment.created` to the issuer channel and to the participant channels allowed to see it
 * (FEEDBACK_R1 §9.2), each payload projected for its audience (author rules of §9.1).
 */
final class BroadcastCommentCreated implements ShouldHandleEventsAfterCommit, ShouldQueueAfterCommit
{
    public string $queue = 'live';

    public function handle(CommentPosted $event): void
    {
        $comment = Comment::query()
            ->with(['competition', 'authorOrganization', 'authorParticipant', 'parent'])
            ->find($event->comment->id);

        if ($comment === null) {
            return;
        }

        $competition = $comment->competition;
        $request = Request::create('/');

        broadcast(new CommentCreatedBroadcast(
            CompetitionChannels::issuer($competition),
            (new CommentResource($comment, $competition->organization_id, true))->resolve($request),
        ));

        // FEEDBACK_R1 §9.2: a public comment goes to every participant channel; a private one only
        // to the asker's channel (when the asker is a participant). Invitees have no channel.
        $thread = $comment->parent ?? $comment;
        $participants = Participant::query()
            ->with('organization')
            ->where('competition_id', $competition->id)
            ->when(! $comment->isPublic(), static fn ($q) => $q->where('organization_id', $thread->author_organization_id))
            ->get();

        foreach ($participants as $participant) {
            broadcast(new CommentCreatedBroadcast(
                CompetitionChannels::participant($competition, $participant->organization->public_id),
                (new CommentResource($comment, $participant->organization_id, false))->resolve($request),
            ));
        }
    }
}
