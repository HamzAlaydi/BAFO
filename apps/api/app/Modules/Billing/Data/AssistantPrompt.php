<?php

declare(strict_types=1);

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\AssistantStage;

/**
 * What an EnterpriseAssistant driver answers: the conversation so far, rebuilt from the database,
 * with the visitor's new message last. Only the server builds it; the browser never supplies an
 * assistant turn.
 */
final readonly class AssistantPrompt
{
    /**
     * @param  'ar'|'en'  $locale  the conversation language (the page's)
     * @param  list<array{role: 'user'|'assistant', content: string}>  $history  alternating, user first and last
     * @param  AssistantFields  $fields  validated fields gathered before this message
     * @param  AssistantStage  $stage  the stage before this message
     */
    public function __construct(
        public string $locale,
        public array $history,
        public AssistantFields $fields,
        public AssistantStage $stage,
    ) {}

    public function latestMessage(): string
    {
        $last = $this->history[array_key_last($this->history) ?? 0] ?? null;

        return $last !== null && $last['role'] === 'user' ? $last['content'] : '';
    }
}
