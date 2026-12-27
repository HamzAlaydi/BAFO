<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Services\AssistantContext;

/**
 * A read-only function the model may call. Tools never write, never take an organization or user
 * id from the model, and return only whitelisted fields of the asking user's own organization
 * (visibility rules of the presenters they reuse included: blind/sealed offers stay hidden).
 */
interface AssistantTool
{
    public function name(): string;

    /** For the model (English). */
    public function description(): string;

    /**
     * JSON schema of the arguments.
     *
     * @return array<string, mixed>
     */
    public function parameters(): array;

    /** Whether a visitor (not signed in) may use it. */
    public function forGuests(): bool;

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function run(array $arguments, AssistantContext $context): array;
}
