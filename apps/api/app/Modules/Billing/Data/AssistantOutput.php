<?php

declare(strict_types=1);

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\AssistantStage;

/**
 * One assistant turn as a driver returns it, before the server's checks: the parsed structured
 * output (`reply`, raw `fields`, proposed `stage`) and the JSON text to keep in the transcript, or
 * a failure (`refusal`, `invalid_output`, `max_tokens`) that the visitor sees as a friendly
 * fallback suggesting the form. Transport and API errors are not outputs: drivers throw
 * AssistantUnavailable.
 */
final readonly class AssistantOutput
{
    public const string FAILURE_REFUSAL = 'refusal';

    public const string FAILURE_INVALID_OUTPUT = 'invalid_output';

    public const string FAILURE_MAX_TOKENS = 'max_tokens';

    /**
     * @param  array<array-key, mixed>  $fields  the model's `fields` object (AssistantOutputSchema names), unvalidated
     */
    private function __construct(
        public ?string $reply,
        public array $fields,
        public ?AssistantStage $stage,
        public ?string $failure,
        public string $model,
    ) {}

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function turn(string $reply, array $fields, AssistantStage $stage, string $model): self
    {
        return new self($reply, $fields, $stage, null, $model);
    }

    public static function failed(string $failure, string $model): self
    {
        return new self(null, [], null, $failure, $model);
    }

    /**
     * Decodes a structured-output text block: {"reply": string, "fields": object, "stage": enum}.
     * Anything else is an `invalid_output` failure.
     */
    public static function fromJson(string $text, string $model): self
    {
        $data = json_decode($text, true);

        if (! is_array($data) || ! is_string($data['reply'] ?? null) || trim($data['reply']) === ''
            || ! is_array($data['fields'] ?? null) || ! is_string($data['stage'] ?? null)) {
            return self::failed(self::FAILURE_INVALID_OUTPUT, $model);
        }

        $stage = AssistantStage::tryFrom($data['stage']);

        return $stage === null
            ? self::failed(self::FAILURE_INVALID_OUTPUT, $model)
            : self::turn(trim($data['reply']), $data['fields'], $stage, $model);
    }

    public function isFailure(): bool
    {
        return $this->failure !== null;
    }
}
