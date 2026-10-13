<?php

declare(strict_types=1);

namespace App\Modules\Bidding\Enums;

/**
 * `last_change.signal` of a live snapshot (FEEDBACK_R1 §6.1): the per-recipient meaning of an
 * accepted offer that clients turn into a sound, a vibration and an in-room toast. Participants get
 * the first four, the issuer the last two. Clients ignore unknown values.
 */
enum LiveSignal: string
{
    case BecameLeader = 'became_leader';
    case KeptLead = 'kept_lead';
    case LostLead = 'lost_lead';
    case OfferNotLeading = 'offer_not_leading';
    case BestImproved = 'best_improved';
    case OfferNoImprovement = 'offer_no_improvement';

    /** Label in the given locale (default: the app locale). Key: `bidding.enums.live_signal.<value>`. */
    public function label(?string $locale = null): string
    {
        $label = __('bidding.enums.live_signal.'.$this->value, [], $locale);

        return is_string($label) ? $label : $this->value;
    }
}
