<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Services\AssistantContext;
use App\Modules\Competitions\Enums\InvitationStatus;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Services\CompetitionListPresenter;
use Illuminate\Database\Eloquent\Builder;

/**
 * Competitions the customer's organization runs (issuer side), newest first or by closing time.
 * The same query as `GET /competitions?role=issuer` and the same presenter, so the leading amount
 * stays hidden while the issuer is blind until close.
 */
final readonly class ListMyCompetitionsTool implements AssistantTool
{
    public function __construct(private CompetitionListPresenter $list) {}

    public function name(): string
    {
        return 'list_my_competitions';
    }

    public function description(): string
    {
        return 'List the competitions (tenders and auctions) the customer\'s organization created as the issuer, with their status, opening and closing times, invitation counts and how many participants submitted offers. Filter by status_group: "active" (scheduled, live, closed), "draft", "ended" (awarded, not awarded, cancelled) or "all"; optional title search q.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'status_group' => ['type' => 'string', 'enum' => ['active', 'draft', 'ended', 'all']],
                'q' => ['type' => 'string', 'description' => 'Part of the competition title.'],
                'sort' => ['type' => 'string', 'enum' => ['recent', 'closing_soon']],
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
        $statuses = CompetitionFacts::statusGroup($arguments['status_group'] ?? 'all');
        $q = is_string($arguments['q'] ?? null) ? trim($arguments['q']) : '';
        $limit = CompetitionFacts::limit($arguments['limit'] ?? null);

        $query = Competition::query()
            ->with(['category', 'region', 'organization.logoFile'])
            ->where('organization_id', $context->organization->id)
            ->withCount([
                'invitations' => static fn ($i) => $i->where('status', '!=', InvitationStatus::Revoked->value),
                'invitations as joined_count' => static fn ($i) => $i->where('status', InvitationStatus::Joined->value),
            ])
            ->when($statuses !== [], static fn (Builder $b) => $b->whereIn('status', $statuses))
            ->when($q !== '', static fn (Builder $b) => $b->where('title', 'ilike', '%'.addcslashes(mb_substr($q, 0, 100), '%_\\').'%'));

        ($arguments['sort'] ?? 'recent') === 'closing_soon'
            ? $query->orderByRaw('effective_close_at asc nulls last')
            : $query->orderByDesc('updated_at');

        $competitions = $query->orderByDesc('id')->limit($limit + 1)->get();
        $items = $this->list->issuerItems($competitions->take($limit));

        return [
            'competitions' => array_map(static fn (array $item): array => [
                ...CompetitionFacts::head($item, $context->locale),
                'invited' => $item['counts']['invitations'] ?? null,
                'joined' => $item['counts']['joined'] ?? null,
                'participants_with_offers' => $item['counts']['participants_with_offers'] ?? null,
                // Null while the issuer may not see it (blind until close): never guess it.
                'leading_amount' => CompetitionFacts::money($item['leading_amount_minor'] ?? null, $context->locale),
            ], $items),
            'has_more' => $competitions->count() > $limit,
            'links' => ['all' => '/dashboard/competitions', 'new' => '/dashboard/competitions/new'],
        ];
    }
}
