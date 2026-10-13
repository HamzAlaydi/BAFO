<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Resources;

use App\Modules\Billing\Data\AssistantFields;
use App\Modules\Billing\Models\EnterpriseAssistantConversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A «مساعد بافو» conversation for its visitor (`GET /enterprise-assistant/conversations/{id}`):
 * the readable transcript (visitor text and assistant replies, never the raw model output), the
 * fields gathered and the stage, to resume the chat after a reload.
 *
 * @mixin EnterpriseAssistantConversation
 */
final class EnterpriseAssistantConversationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var EnterpriseAssistantConversation $conversation */
        $conversation = $this->resource;
        $conversation->loadMissing('lead');

        return [
            'id' => $conversation->public_id,
            'locale' => $conversation->locale,
            'stage' => $conversation->stage->value,
            'fields' => AssistantFields::fromStored($conversation->fields)->toArray(),
            'lead_id' => $conversation->lead?->public_id,
            'turns_left' => max(0, (int) config('bafo.ai.enterprise_assistant.max_turns', 30) - $conversation->turns),
            'messages' => $conversation->displayMessages(),
        ];
    }
}
