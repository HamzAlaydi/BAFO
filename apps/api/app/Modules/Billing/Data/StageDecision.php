<?php

declare(strict_types=1);

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\AssistantStage;

/**
 * The server's verdict on a proposed stage (StageGate): the stage to keep and, when the model's
 * reply no longer fits it, the `billing.assistant.<key>` reply that replaces it.
 */
final readonly class StageDecision
{
    public const string NEED_REQUIRED = 'need_required';

    public const string CONFIRM_FIRST = 'confirm_first';

    public const string CONFIRM_CHANGED = 'confirm_changed';

    /**
     * @param  list<string>  $missing  required fields still missing (with NEED_REQUIRED)
     */
    public function __construct(
        public AssistantStage $stage,
        public ?string $overrideReply = null,
        public array $missing = [],
    ) {}
}
