<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Services;

use App\Modules\Assistant\Contracts\ChatModel;

/**
 * Scripted model for tests and local development without AWS: each call returns the next queued
 * answer (or a fixed text), and records what it was sent.
 */
final class FakeChatModel implements ChatModel
{
    /**
     * @var list<array{content: ?string, tool_calls: list<array{id: string, name: string, arguments: string}>}|AssistantUnavailable>
     */
    private array $queue = [];

    /**
     * @var list<array{messages: list<array<string, mixed>>, tools: list<array<string, mixed>>, timeout: ?float}>
     */
    public array $calls = [];

    public function reply(string $content): self
    {
        $this->queue[] = ['content' => $content, 'tool_calls' => []];

        return $this;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function callTool(string $name, array $arguments = [], ?string $id = null): self
    {
        $this->queue[] = ['content' => null, 'tool_calls' => [[
            'id' => $id ?? 'call_'.count($this->queue),
            'name' => $name,
            'arguments' => (string) json_encode($arguments === [] ? new \stdClass : $arguments),
        ]]];

        return $this;
    }

    public function fail(string $reason = 'http_500'): self
    {
        $this->queue[] = new AssistantUnavailable($reason);

        return $this;
    }

    public function complete(array $messages, array $tools, ?float $timeoutSeconds = null): array
    {
        $this->calls[] = ['messages' => $messages, 'tools' => $tools, 'timeout' => $timeoutSeconds];
        $next = array_shift($this->queue);

        if ($next instanceof AssistantUnavailable) {
            throw $next;
        }

        return $next ?? ['content' => 'مرحباً، أنا مساعد بافو.', 'tool_calls' => []];
    }
}
