<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Services\AssistantContext;
use App\Modules\Competitions\Queries\HomeStats;

/**
 * The home dashboard summary: counters as issuer and as participant, the subscription, and the
 * alerts the home page shows (plan required, trial available, expiring, billing profile...).
 * Team counts and the activity feed are left out.
 */
final readonly class GetDashboardSummaryTool implements AssistantTool
{
    public function __construct(private HomeStats $stats) {}

    public function name(): string
    {
        return 'get_dashboard_summary';
    }

    public function description(): string
    {
        return 'Get the customer\'s dashboard summary: how many competitions they run (by state) and take part in, pending invitations, the subscription, and the alerts they should act on (for example plan required, trial available, subscription expiring or expired, billing profile incomplete, invitations waiting for a plan). Use it for "what should I do next", "do I have anything pending" and similar questions.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass, 'additionalProperties' => false];
    }

    public function forGuests(): bool
    {
        return false;
    }

    public function run(array $arguments, AssistantContext $context): array
    {
        $stats = $this->stats->for($context->organization);

        return [
            'as_issuer' => $stats['issuer'] ?? null,
            'as_participant' => $stats['participant'] ?? null,
            'subscription' => $stats['subscription'] ?? null,
            'alerts' => $stats['alerts'] ?? [],
            'links' => ['home' => '/dashboard', 'my_competitions' => '/dashboard/competitions', 'participating' => '/dashboard/participating'],
        ];
    }
}
