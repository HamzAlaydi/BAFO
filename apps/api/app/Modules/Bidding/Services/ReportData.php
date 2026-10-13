<?php

declare(strict_types=1);

namespace App\Modules\Bidding\Services;

use App\Modules\Bidding\Enums\AwardStatus;
use App\Modules\Bidding\Models\Award;
use App\Modules\Bidding\Models\Offer;
use App\Modules\Bidding\Models\ParticipantStanding;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Models\CompetitionExtension;
use App\Modules\Competitions\Models\Participant;
use App\Support\Http\Iso;

/**
 * The numbers behind the result report's charts (FEEDBACK_R1 §15.1, item 14), shared by
 * `GET …/report/data` and the PDF (ReportGenerator):
 *
 *   final_ranking   one row per participant, best first (participants without an offer last)
 *   series          the non-voided offers of each participant in `seq` order (the timeline)
 *   extensions      every extension of the close
 *   summary         offers, participants, improvement vs start, best improvements, extensions
 *
 * Amounts follow the issuer view (VisibilityProjector): after the close, the only time a report
 * exists, it is always `full`. Beyond `$maxPoints` points the series keep, per participant, the
 * first, the last and every point that improved the best offer (`truncated = true`).
 */
final readonly class ReportData
{
    public const int MAX_POINTS = 10_000;

    public function __construct(
        private LiveStateManager $liveStates,
        private VisibilityProjector $projector,
    ) {}

    /**
     * @return array{data: array<string, mixed>, truncated: bool}
     */
    public function build(Competition $competition, int $maxPoints = self::MAX_POINTS): array
    {
        $hidden = $this->projector->amountsHiddenFromIssuer($competition);
        $state = $this->liveStates->read($competition);

        $participants = Participant::query()
            ->where('competition_id', $competition->id)
            ->with('organization')
            ->orderBy('alias_no')
            ->get()
            ->keyBy('id');

        $standings = ParticipantStanding::query()->where('competition_id', $competition->id)->get()->keyBy('participant_id');
        $awardedParticipant = Award::query()
            ->where('competition_id', $competition->id)
            ->where('status', AwardStatus::Issued->value)
            ->value('participant_id');

        $ranking = $participants
            ->map(function (Participant $participant) use ($standings, $competition, $hidden, $awardedParticipant): array {
                $standing = $standings->get($participant->id);
                $rank = $hidden ? null : $standing?->rank;

                return [
                    'participant_id' => $participant->public_id,
                    'alias_no' => $participant->alias_no,
                    'organization' => ['id' => $participant->organization->public_id, 'name' => $participant->organization->name],
                    'rank' => $rank,
                    'amount_minor' => $hidden ? null : $standing?->current_amount_minor,
                    'first_amount_minor' => $hidden ? null : $standing?->first_amount_minor,
                    'change_ratio_bps' => $hidden ? null : OfferRules::improvementBps($competition, $standing?->current_amount_minor, $standing?->first_amount_minor),
                    'offers_count' => $standing->offers_count ?? 0,
                    'reached_at' => Iso::format($standing?->current_at),
                    'is_best' => $rank === 1,
                    'awarded' => $awardedParticipant !== null && (int) $awardedParticipant === $participant->id,
                ];
            })
            ->sortBy(static fn (array $row): array => [$row['rank'] ?? PHP_INT_MAX, $row['alias_no']])
            ->values()
            ->all();

        $offers = Offer::query()
            ->where('competition_id', $competition->id)
            ->whereDoesntHave('void')
            ->orderBy('seq')
            ->get(['id', 'participant_id', 'seq', 'amount_minor', 'accepted_at', 'improved_best']);

        $truncated = $offers->count() > $maxPoints;
        $series = [];

        foreach ($participants as $participant) {
            $own = $offers->where('participant_id', $participant->id)->values();

            if ($truncated && $own->count() > 2) {
                $last = $own->count() - 1;
                $own = $own->filter(static fn (Offer $offer, int $i): bool => $i === 0 || $i === $last || $offer->improved_best)->values();
            }

            $series[] = [
                'participant_id' => $participant->public_id,
                'alias_no' => $participant->alias_no,
                'points' => $own->map(fn (Offer $offer): array => [
                    't' => Iso::format($offer->accepted_at),
                    'amount_minor' => $this->projector->issuerOfferAmount($offer, $competition),
                    'improved_best' => $offer->improved_best,
                ])->all(),
            ];
        }

        $extensions = CompetitionExtension::query()
            ->where('competition_id', $competition->id)
            ->orderBy('id')
            ->get()
            ->map(static fn (CompetitionExtension $extension): array => [
                'at' => Iso::format($extension->created_at),
                'kind' => $extension->kind->value,
                'new_close_at' => Iso::format($extension->new_close_at),
            ])
            ->all();

        return [
            'data' => [
                'direction' => $competition->direction->value,
                'currency' => $competition->currency,
                'start_price_minor' => $competition->start_price_minor,
                'opened_at' => Iso::format($competition->opened_at ?? $competition->bidding_opens_at),
                'closed_at' => Iso::format($competition->closed_at),
                'final_ranking' => $ranking,
                'series' => $series,
                'extensions' => $extensions,
                'summary' => [
                    'offers_count' => $state->accepted_offer_count,
                    'participants_joined' => $participants->count(),
                    'participants_with_offers' => $state->participants_with_offers,
                    'improvement_vs_start_bps' => $hidden ? null : OfferRules::improvementBps($competition, $state->leader_amount_minor, $competition->start_price_minor),
                    'best_improvements_count' => $this->projector->bestImprovementsCount($competition),
                    'extension_count' => $competition->extension_count,
                ],
            ],
            'truncated' => $truncated,
        ];
    }
}
