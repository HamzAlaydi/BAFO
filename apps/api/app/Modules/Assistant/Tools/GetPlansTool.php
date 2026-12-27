<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Services\AssistantContext;
use App\Modules\Billing\Models\Plan;
use App\Support\Features\Feature;
use App\Support\Features\FeatureFlags;
use App\Support\Money\Money;

/**
 * The plans on sale, as `GET /plans` lists them (public): names, seats and monthly/annual prices
 * excluding VAT, formatted in the conversation language. The only data tool for visitors.
 */
final readonly class GetPlansTool implements AssistantTool
{
    public function __construct(private FeatureFlags $features) {}

    public function name(): string
    {
        return 'get_plans';
    }

    public function description(): string
    {
        return 'Get BAFO\'s current subscription plans with their names, descriptions, seats and monthly and annual prices (in Saudi riyals, excluding VAT), and which plans are "contact us" only. Use it for any question about prices or which plan to choose.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass, 'additionalProperties' => false];
    }

    public function forGuests(): bool
    {
        return true;
    }

    public function run(array $arguments, AssistantContext $context): array
    {
        $locale = $context->locale;

        $plans = Plan::query()
            ->where('is_active', true)
            ->when(! $this->features->enabled(Feature::CustomPlanQuote), static fn ($query) => $query->where('is_custom', false))
            ->orderBy('is_contact_only')
            ->orderBy('is_custom')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return [
            'plans' => $plans->map(static function (Plan $plan) use ($locale): array {
                $unpriced = $plan->is_contact_only || $plan->is_custom;

                return [
                    'name' => $plan->translated('name', $locale),
                    'description' => CompetitionFacts::text($plan->translated('description', $locale)),
                    'seats' => $unpriced ? null : $plan->seats,
                    'monthly_price' => $unpriced || $plan->monthly_price_minor === null ? null : Money::of((int) $plan->monthly_price_minor)->formatted($locale),
                    'annual_price' => $unpriced || $plan->annual_price_minor === null ? null : Money::of((int) $plan->annual_price_minor)->formatted($locale),
                    'contact_us_only' => (bool) $plan->is_contact_only,
                ];
            })->values()->all(),
            'prices_exclude_vat' => true,
            'links' => ['plans' => '/dashboard/billing/plans', 'enterprise' => '/enterprise'],
        ];
    }
}
