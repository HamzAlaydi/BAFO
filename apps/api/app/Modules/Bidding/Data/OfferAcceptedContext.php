<?php

declare(strict_types=1);

namespace App\Modules\Bidding\Data;

/**
 * What an accepted offer changed (ARCHITECTURE §10 `OfferAccepted`): the recipients of the
 * live update (§7.10), the webhook type (`offer.submitted` for the first offer, else
 * `offer.updated`), the live-state version that includes the offer, and who led before and after
 * it (the per-recipient live signals of FEEDBACK_R1 §6.1).
 */
final readonly class OfferAcceptedContext
{
    /**
     * Who led before the offer (FEEDBACK_R1 §6.1): `$leaderParticipantIdBefore`, falling back to
     * `$previousLeaderParticipantId` (kept as an alias, set only when the leader changed).
     */
    public ?int $leaderBefore;

    /**
     * @param  list<int>  $changedParticipantIds  internal participant ids (the bidder included)
     */
    public function __construct(
        public bool $isFirstOfferOfParticipant,
        public bool $leaderChanged,
        public ?int $previousLeaderParticipantId,
        public array $changedParticipantIds,
        public bool $extended,
        public int $version,
        // CONTRACT-GAP: not in the §10 property list. §7.10 sends the update to every participant
        // "when show_prices and the leading amount changed", which the listener cannot tell
        // after the fact; the engine records it here. It is also the issuer's "best improved".
        public bool $leadingAmountChanged = false,
        public ?int $bidderParticipantId = null,
        public ?int $leaderParticipantIdAfter = null,
        public ?int $leaderParticipantIdBefore = null,
    ) {
        $this->leaderBefore = $leaderParticipantIdBefore ?? ($leaderChanged ? $previousLeaderParticipantId : $leaderParticipantIdAfter);
    }
}
