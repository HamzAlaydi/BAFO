<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Requests;

/**
 * `POST /enterprise-assistant/messages`: the visitor's message and, after the first one, the
 * conversation id. Nothing else is accepted from the browser: no history, no fields, no stage.
 */
final class StoreEnterpriseAssistantMessageRequest extends BillingFormRequest
{
    protected function prepareForValidation(): void
    {
        $message = $this->input('message');

        if (is_string($message)) {
            // One newline style, no control characters, trimmed.
            $message = str_replace(["\r\n", "\r"], "\n", $message);
            $this->merge(['message' => trim((string) preg_replace('/[^\P{Cc}\n\t]/u', '', $message))]);
        }
    }

    public function rules(): array
    {
        return [
            'conversation_id' => ['nullable', 'string', 'size:26', 'alpha_num:ascii'],
            'message' => ['required', 'string', 'max:'.(int) config('bafo.ai.enterprise_assistant.max_message_length', 2000)],
        ];
    }

    public function conversationId(): ?string
    {
        $id = $this->validated('conversation_id');

        return is_string($id) && $id !== '' ? $id : null;
    }

    public function message(): string
    {
        return (string) $this->validated('message');
    }
}
