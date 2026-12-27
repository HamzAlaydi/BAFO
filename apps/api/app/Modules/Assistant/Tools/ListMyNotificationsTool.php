<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Services\AssistantContext;
use App\Modules\Notifications\Http\Resources\NotificationResource;
use App\Modules\Notifications\Services\NotificationInbox;
use Illuminate\Http\Request;

/**
 * The signed-in user's latest notifications (read-only: nothing is marked as read). Their title
 * and body are already rendered in the conversation language and carry no amounts, ranks or other
 * participants' identities.
 */
final readonly class ListMyNotificationsTool implements AssistantTool
{
    public function __construct(private NotificationInbox $inbox, private Request $request) {}

    public function name(): string
    {
        return 'list_my_notifications';
    }

    public function description(): string
    {
        return 'List the signed-in user\'s latest notifications (newest first), optionally only the unread ones. Use it for "what is new", "did anything happen in my competitions" and similar questions.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'unread_only' => ['type' => 'boolean'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
            ],
            'additionalProperties' => false,
        ];
    }

    public function forGuests(): bool
    {
        return false;
    }

    public function run(array $arguments, AssistantContext $context): array
    {
        $limit = CompetitionFacts::limit($arguments['limit'] ?? null);
        $query = $this->inbox->query($context->user);

        if (($arguments['unread_only'] ?? false) === true) {
            $query->whereNull('read_at');
        }

        $notifications = $query->limit($limit)->get();

        return [
            'unread_count' => $this->inbox->unreadCount($context->user),
            'notifications' => $notifications->map(function ($notification): array {
                $data = (new NotificationResource($notification))->resolve($this->request);

                return [
                    'title' => CompetitionFacts::text($data['title'] ?? null),
                    'body' => CompetitionFacts::text($data['body'] ?? null),
                    'read' => ($data['read_at'] ?? null) !== null,
                    'created_at' => $data['created_at'] ?? null,
                ];
            })->values()->all(),
            'links' => ['notifications' => '/dashboard/notifications'],
        ];
    }
}
