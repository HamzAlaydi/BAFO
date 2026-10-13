<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Listeners;

use App\Modules\Competitions\Broadcasting\QaChangedBroadcast;
use App\Modules\Competitions\Events\CommentVisibilityChanged;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Services\CompetitionChannels;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

/**
 * `qa.changed` to the issuer channel and every participant channel (FEEDBACK_R1 §9.2).
 */
final class BroadcastQaChanged implements ShouldHandleEventsAfterCommit, ShouldQueueAfterCommit
{
    public string $queue = 'live';

    public function handle(CommentVisibilityChanged $event): void
    {
        $competition = Competition::query()->find($event->thread->competition_id);

        if ($competition === null) {
            return;
        }

        broadcast(new QaChangedBroadcast($competition->public_id, $event->thread->public_id, CompetitionChannels::all($competition)));
    }
}
