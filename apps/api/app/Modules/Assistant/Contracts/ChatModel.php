<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Contracts;

use App\Modules\Assistant\Services\AssistantUnavailable;

/**
 * One chat-completions call (OpenAI-compatible shape): the messages so far and the tools the
 * model may call. The answer is the assistant message:
 * `{content: ?string, tool_calls: list<{id, type: 'function', function: {name, arguments}}>}`.
 */
interface ChatModel
{
    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     * @param  float|null  $timeoutSeconds  at most this long for this call (the answer's remaining budget)
     * @return array{content: ?string, tool_calls: list<array{id: string, name: string, arguments: string}>}
     *
     * @throws AssistantUnavailable when the model cannot be reached or refuses the request
     */
    public function complete(array $messages, array $tools, ?float $timeoutSeconds = null): array;
}
