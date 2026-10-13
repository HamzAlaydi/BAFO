<?php

declare(strict_types=1);

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\AssistantStage;

/**
 * The answer to `POST /enterprise-assistant/messages`: the assistant's reply and the state the
 * server kept. `fallback` is true when the model could not answer this message (refusal, unusable
 * output): the reply then suggests the form and nothing was stored.
 */
final readonly class AssistantExchange
{
    /**
     * @param  array<string, mixed>  $fields  validated lead fields (EnterpriseLeadRules names)
     */
    public function __construct(
        public ?string $conversationId,
        public string $reply,
        public array $fields,
        public AssistantStage $stage,
        public ?string $leadId,
        public int $turnsLeft,
        public bool $fallback,
    ) {}

    /**
     * @return array{conversation_id: string|null, reply: string, fields: array<string, mixed>, stage: string, lead_id: string|null, turns_left: int, fallback: bool}
     */
    public function toArray(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'reply' => $this->reply,
            'fields' => $this->fields,
            'stage' => $this->stage->value,
            'lead_id' => $this->leadId,
            'turns_left' => $this->turnsLeft,
            'fallback' => $this->fallback,
        ];
    }
}
