<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Services\AssistantContext;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Services\CompetitionListPresenter;
use Illuminate\Database\Eloquent\Builder;

/**
 * Competitions the customer's organization is invited to or takes part in (supplier or buyer
 * side). The same query and presenter as `GET /competitions?role=participant`: own offer, own
 * access state and own result only; leading and rank only when the competition's rules show them.
 */
final readonly class ListMyParticipationsTool implements AssistantTool
{
    public function __construct(private CompetitionListPresenter $list) {}

    public function name(): string
    {
        return 'list_my_participations';
    }

    public function description(): string
    {
        return 'List the competitions the customer\'s organization was invited to or takes part in as a supplier or buyer: the issuer, the invitation status and join deadline, whether a plan is needed to join (access), the customer\'s own last offer, whether they are leading (only when the rules show it), and their result. Filter by status_group: "active", "ended" or "all".';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'status_group' => ['type' => 'string', 'enum' => ['active', 'ended', 'all']],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
            ],
            'additionalProperties' => false,
        ];
    }

    public function forGuests(): bool
    {
        return false;
    }

    public function run(array $arguments, AssistantContext $context): array
    {
        $organization = $context->organization;
        $statuses = array_values(array_diff(CompetitionFacts::statusGroup($arguments['status_group'] ?? 'all'), ['draft']));
        $limit = CompetitionFacts::limit($arguments['limit'] ?? null);

        $competitions = Competition::query()
            ->with(['category', 'region', 'organization.logoFile'])
            ->where('status', '!=', 'draft')
            ->whereHas('invitations', static fn ($i) => $i
                ->where('organization_id', $organization->id)
                ->whereIn('status', CompetitionListPresenter::participantStatuses()))
            ->when($statuses !== [], static fn (Builder $b) => $b->whereIn('status', $statuses))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $items = $this->list->participantItems($competitions->take($limit), $organization);
        $locale = $context->locale;

        return [
            'participations' => array_map(static fn (array $item): array => [
                ...CompetitionFacts::head($item, $locale),
                'issuer' => CompetitionFacts::text($item['issuer']['name'] ?? null),
                'join_deadline' => CompetitionFacts::when($item['schedule']['invitation_cutoff_at'] ?? null, $locale),
                'invitation_status' => $item['invitation']['status'] ?? null,
                'invitation_status_label' => CompetitionFacts::invitationStatusLabel($item['invitation']['status'] ?? null, $locale),
                'access' => is_array($item['access'] ?? null) ? [
                    'state' => $item['access']['state'] ?? null,
                    'coverage' => $item['access']['coverage'] ?? null,
                    'sponsor' => CompetitionFacts::text($item['access']['sponsor_name'] ?? null),
                ] : null,
                'my_last_offer' => CompetitionFacts::money($item['my_offer_amount_minor'] ?? null, $locale),
                // Null when the rules do not show it: never guess.
                'is_leading' => $item['is_leading'] ?? null,
                'result' => $item['result']['outcome'] ?? null,
            ], $items),
            'has_more' => $competitions->count() > $limit,
            'links' => ['all' => '/dashboard/participating'],
        ];
    }
}
