<?php

declare(strict_types=1);

namespace App\Modules\Bidding\Data;

use App\Modules\Bidding\Enums\LiveChangeKind;
use App\Modules\Bidding\Enums\LiveSignal;
use App\Modules\Bidding\Enums\OfferStage;
use App\Modules\Competitions\Enums\RankVisibility;
use App\Modules\Competitions\Models\Competition;

/**
 * `last_change` of a live snapshot (API.md §2.8): the kind of change, for an extension its kind
 * (`auto`, `manual`, `admin`), and for an accepted offer the per-recipient `signal` that clients
 * turn into sounds, vibration and in-room toasts (FEEDBACK_R1 §6.1).
 *
 * The offer context and stage are internal: each audience renders its own array
 * (toIssuerArray(), toParticipantArray()). A REST read is always `{kind: snapshot, signal: null}`.
 */
final readonly class LastChange
{
    public function __construct(
        public LiveChangeKind $kind,
        public ?string $reason = null,
        public ?OfferAcceptedContext $offerContext = null,
        public ?OfferStage $stage = null,
    ) {}

    public static function of(LiveChangeKind $kind, ?string $reason = null): self
    {
        return new self($kind, $reason);
    }

    public static function snapshot(): self
    {
        return new self(LiveChangeKind::Snapshot);
    }

    /**
     * An accepted offer, with what it changed (the signals need both).
     */
    public static function offer(?OfferAcceptedContext $context, ?OfferStage $stage): self
    {
        return new self(LiveChangeKind::Offer, null, $context, $stage);
    }

    /**
     * The audience-neutral form: no signal.
     *
     * @return array{kind: string, reason: string|null, signal: string|null}
     */
    public function toArray(): array
    {
        return ['kind' => $this->kind->value, 'reason' => $this->reason, 'signal' => null];
    }

    /**
     * The issuer's `last_change` (FEEDBACK_R1 §6.1): `best_improved` when the offer moved the
     * leading amount (the first offer counts), else `offer_no_improvement`; null outside stages
     * `live` and `initial` (sealed and BAFO offers are not comparable).
     *
     * @return array{kind: string, reason: string|null, signal: string|null}
     */
    public function toIssuerArray(): array
    {
        return [...$this->toArray(), 'signal' => $this->issuerSignal()?->value];
    }

    /**
     * A participant's `last_change` (FEEDBACK_R1 §6.1): the signal is computed for that recipient
     * and only for offers in stage `live` with a rank visibility that tells participants whether
     * they lead.
     *
     * @return array{kind: string, reason: string|null, signal: string|null}
     */
    public function toParticipantArray(int $participantId, Competition $competition): array
    {
        return [...$this->toArray(), 'signal' => $this->participantSignal($participantId, $competition)?->value];
    }

    public function issuerSignal(): ?LiveSignal
    {
        if ($this->kind !== LiveChangeKind::Offer || $this->offerContext === null
            || ! in_array($this->stage, [OfferStage::Live, OfferStage::Initial], true)) {
            return null;
        }

        return $this->offerContext->leadingAmountChanged ? LiveSignal::BestImproved : LiveSignal::OfferNoImprovement;
    }

    public function participantSignal(int $participantId, Competition $competition): ?LiveSignal
    {
        $context = $this->offerContext;

        if ($this->kind !== LiveChangeKind::Offer || $context === null || $this->stage !== OfferStage::Live
            || ! in_array($competition->rank_visibility, [RankVisibility::LeadingFlag, RankVisibility::Full], true)) {
            return null;
        }

        $before = $context->leaderBefore;
        $after = $context->leaderParticipantIdAfter;

        if ($participantId === $context->bidderParticipantId) {
            return match (true) {
                $after !== $participantId => LiveSignal::OfferNotLeading,
                $before === $participantId => LiveSignal::KeptLead,
                default => LiveSignal::BecameLeader,
            };
        }

        return $before === $participantId && $after !== $participantId ? LiveSignal::LostLead : null;
    }
}
