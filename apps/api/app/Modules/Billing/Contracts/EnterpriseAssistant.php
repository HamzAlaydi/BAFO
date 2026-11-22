<?php

declare(strict_types=1);

namespace App\Modules\Billing\Contracts;

use App\Modules\Billing\Data\AssistantOutput;
use App\Modules\Billing\Data\AssistantPrompt;
use App\Modules\Billing\Services\Assistant\AssistantUnavailable;

/**
 * «مساعد بافو», the enterprise request-a-quote assistant: one reply per visitor message. Drivers
 * (EnterpriseAssistantManager, `bafo.ai.driver`): `anthropic` (the Claude API), `bedrock`
 * (Claude on Amazon Bedrock) and `fake` (deterministic scripted replies). A driver only proposes;
 * SendEnterpriseAssistantMessage validates the fields, decides the stage and creates the lead.
 */
interface EnterpriseAssistant
{
    /**
     * @throws AssistantUnavailable when the model cannot be reached (network, rate limit, overload,
     *                              configuration); the visitor sees 503 `assistant_unavailable`
     */
    public function respond(AssistantPrompt $prompt): AssistantOutput;
}
