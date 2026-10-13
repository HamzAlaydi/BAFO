<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Broadcasting;

use App\Support\Http\Iso;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Facades\Date;

/**
 * `qa.changed` (FEEDBACK_R1 §9.2) on the issuer channel and every participant channel after a
 * Q&A thread changed visibility: `{competition_id, comment_id, server_time}`, no body. Clients
 * refetch `GET …/comments`.
 */
final class QaChangedBroadcast implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public string $queue = 'live';

    /**
     * @param  list<string>  $channels  channel names without the `private-` prefix
     */
    public function __construct(
        public readonly string $competitionId,
        public readonly string $commentId,
        public readonly array $channels,
    ) {}

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return array_map(static fn (string $name): PrivateChannel => new PrivateChannel($name), $this->channels);
    }

    public function broadcastAs(): string
    {
        return 'qa.changed';
    }

    /**
     * @return array{competition_id: string, comment_id: string, server_time: string|null}
     */
    public function broadcastWith(): array
    {
        return [
            'competition_id' => $this->competitionId,
            'comment_id' => $this->commentId,
            'server_time' => Iso::format(Date::now()),
        ];
    }
}
