<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Enums;

/**
 * `competitions.issuer_live_visibility` (FEEDBACK_R1 §5.1, D-R1-01): what the issuer sees while
 * the competition runs. `blind_until_close` (the default, the only option in core) hides amounts,
 * ranking, the leader and who offered what until the close; `live` shows them during the
 * competition (full scope, `advanced_rules`).
 */
enum IssuerLiveVisibility: string
{
    case BlindUntilClose = 'blind_until_close';
    case Live = 'live';

    /** Label in the given locale (default: the app locale). Key: `competitions.enums.issuer_live_visibility.<value>`. */
    public function label(?string $locale = null): string
    {
        $label = __('competitions.enums.issuer_live_visibility.'.$this->value, [], $locale);

        return is_string($label) ? $label : $this->value;
    }
}
