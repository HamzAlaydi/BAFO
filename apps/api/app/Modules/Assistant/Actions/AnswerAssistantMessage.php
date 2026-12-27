<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Actions;

use App\Modules\Assistant\Contracts\ChatModel;
use App\Modules\Assistant\Services\AssistantContext;
use App\Modules\Assistant\Services\AssistantInstructions;
use App\Modules\Assistant\Services\AssistantUnavailable;
use App\Modules\Assistant\Tools\ToolRegistry;
use Illuminate\Support\Facades\Log;

/**
 * One customer message → one answer of «مساعد بافو». The browser sends its visible transcript
 * (text only, capped); tool calls and their results live only inside this request and are never
 * stored or sent back. The model may call read-only tools for the asking user's own data, for at
 * most `bafo.assistant.max_rounds` model calls and `bafo.assistant.deadline_seconds` in all (under
 * CloudFront's 60 s origin timeout). The last round, or a round with little time left, offers no
 * tools so the model must answer; at most `max_tool_calls` tools run per round.
 */
final readonly class AnswerAssistantMessage
{
    public function __construct(
        private ChatModel $model,
        private AssistantInstructions $instructions,
        private ToolRegistry $tools,
    ) {}

    /**
     * @param  list<array{role: 'user'|'assistant', content: string}>  $history
     *
     * @throws AssistantUnavailable
     */
    public function handle(AssistantContext $context, string $message, array $history = []): string
    {
        $tools = $this->tools->available($context);
        $definitions = ToolRegistry::definitions($tools);
        $maxRounds = max(1, (int) config('bafo.assistant.max_rounds', 5));
        $maxCalls = max(1, (int) config('bafo.assistant.max_tool_calls', 4));
        $callTimeout = (float) config('bafo.assistant.mantle.timeout_seconds', 40);
        $deadline = microtime(true) + (float) config('bafo.assistant.deadline_seconds', 45);

        $messages = [
            ['role' => 'system', 'content' => $this->instructions->system($context)],
            ...array_map(static fn (array $turn): array => ['role' => $turn['role'], 'content' => $turn['content']], $history),
            ['role' => 'user', 'content' => $message],
        ];

        for ($round = 1; $round <= $maxRounds; $round++) {
            $remaining = $deadline - microtime(true);

            if ($remaining < 3) {
                throw new AssistantUnavailable('deadline');
            }

            // Little time left: answer now with what is known, no more tools.
            $last = $round === $maxRounds || $remaining < 15;
            $answer = $this->model->complete($messages, $last ? [] : $definitions, min($callTimeout, $remaining));
            $answer['tool_calls'] = array_slice($answer['tool_calls'], 0, $maxCalls);

            if ($answer['tool_calls'] === [] || $last) {
                $reply = self::clean((string) $answer['content']);

                if ($reply === '') {
                    throw new AssistantUnavailable('empty_answer');
                }

                return $reply;
            }

            $messages[] = [
                'role' => 'assistant',
                'content' => $answer['content'],
                'tool_calls' => array_map(static fn (array $call): array => [
                    'id' => $call['id'],
                    'type' => 'function',
                    'function' => ['name' => $call['name'], 'arguments' => $call['arguments']],
                ], $answer['tool_calls']),
            ];

            foreach ($answer['tool_calls'] as $call) {
                Log::info('assistant.tool', ['tool' => $call['name'], 'signed_in' => $context->signedIn()]);

                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'],
                    'content' => json_encode(
                        $this->tools->run($tools, $call['name'], $call['arguments'], $context),
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR,
                    ),
                ];
            }
        }

        throw new AssistantUnavailable('no_answer');
    }

    /**
     * Drops reasoning a model may print (`<think>…</think>`) and surrounding whitespace.
     */
    public static function clean(string $text): string
    {
        $text = (string) preg_replace('/<think>.*?<\/think>/su', '', $text);
        $text = (string) preg_replace('/^.*<\/think>/su', '', $text);

        return trim($text);
    }
}
