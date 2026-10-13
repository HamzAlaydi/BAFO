<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Assistant;

use App\Modules\Billing\Data\AssistantFields;
use App\Modules\Billing\Data\StageDecision;
use App\Modules\Billing\Enums\AssistantStage;

/**
 * The server decides the stage of «مساعد بافو»; the model only proposes it. This is what keeps a
 * visitor (or a prompt injection) from creating a lead without seeing and confirming the summary:
 *
 *   - `confirming` needs company_name, contact_name and a valid e-mail;
 *   - `confirmed` needs, in addition, that the previous assistant turn was the summary
 *     (`confirming`) and that this turn changed no field (the visitor confirmed what they saw).
 *
 * A refused proposal falls back to `confirming` or `collecting`, with a server reply.
 */
final class StageGate
{
    public static function decide(
        AssistantStage $previous,
        AssistantStage $proposed,
        AssistantFields $before,
        AssistantFields $after,
    ): StageDecision {
        $missing = $after->missingRequired();

        if ($proposed === AssistantStage::Collecting) {
            return new StageDecision(AssistantStage::Collecting);
        }

        if ($missing !== []) {
            return new StageDecision(AssistantStage::Collecting, StageDecision::NEED_REQUIRED, $missing);
        }

        if ($proposed === AssistantStage::Confirming) {
            return new StageDecision(AssistantStage::Confirming);
        }

        if ($previous !== AssistantStage::Confirming) {
            return new StageDecision(AssistantStage::Confirming, StageDecision::CONFIRM_FIRST);
        }

        if ($after->changedSince($before) !== []) {
            return new StageDecision(AssistantStage::Confirming, StageDecision::CONFIRM_CHANGED);
        }

        return new StageDecision(AssistantStage::Confirmed);
    }
}
