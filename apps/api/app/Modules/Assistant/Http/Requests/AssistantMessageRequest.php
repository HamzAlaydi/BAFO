<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST /assistant/messages`: the customer's message, the visible transcript before it (text
 * only, the last `max_history` turns) and the page path the browser is on.
 */
final class AssistantMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $message = $this->input('message');

        if (is_string($message)) {
            $this->merge(['message' => self::clean($message)]);
        }

        $history = $this->input('history');

        if (is_array($history)) {
            $this->merge(['history' => array_map(static fn (mixed $turn): mixed => is_array($turn) && is_string($turn['content'] ?? null)
                ? [...$turn, 'content' => self::clean($turn['content'])]
                : $turn, $history)]);
        }
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'max:'.(int) config('bafo.assistant.max_message_length', 1500)],
            'history' => ['sometimes', 'array', 'max:'.(int) config('bafo.assistant.max_history', 12)],
            'history.*.role' => ['required', 'string', 'in:user,assistant'],
            'history.*.content' => ['required', 'string', 'max:'.(int) config('bafo.assistant.max_history_message_length', 3000)],
            'page' => ['sometimes', 'nullable', 'string', 'max:200', 'regex:#^/[A-Za-z0-9/_\-\.]*$#'],
        ];
    }

    public function message(): string
    {
        return (string) $this->validated('message');
    }

    /**
     * @return list<array{role: 'user'|'assistant', content: string}>
     */
    public function history(): array
    {
        /** @var list<array{role: 'user'|'assistant', content: string}> $history */
        $history = array_values(array_map(static fn (array $turn): array => [
            'role' => $turn['role'] === 'assistant' ? 'assistant' : 'user',
            'content' => (string) $turn['content'],
        ], (array) ($this->validated('history') ?? [])));

        return $history;
    }

    public function page(): ?string
    {
        $page = $this->validated('page');

        return is_string($page) && $page !== '' ? $page : null;
    }

    private static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return trim((string) preg_replace('/[^\P{Cc}\n\t]/u', '', $text));
    }
}
