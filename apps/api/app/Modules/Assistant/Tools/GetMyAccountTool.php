<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Services\AssistantContext;
use App\Modules\Identity\Http\Resources\MeResource;
use Illuminate\Http\Request;

/**
 * The signed-in user's account: name, role and permissions, the organization's status and
 * verification, missing billing-profile fields, and the current plan or trial with its days left.
 * No contact details, CR/VAT numbers, addresses, files or tokens.
 */
final readonly class GetMyAccountTool implements AssistantTool
{
    public function __construct(private Request $request) {}

    public function name(): string
    {
        return 'get_my_account';
    }

    public function description(): string
    {
        return 'Get the signed-in customer\'s account: their name and role (owner/admin/member) with permissions, the organization status, whether it is verified, missing billing-profile fields, whether the free trial is still available, and the current subscription (plan, trial or paid, status, end date, days left). Use it for any question about "my plan", "my trial", "my account", "why can I not ...".';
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
        $me = (new MeResource($context->user))->resolve($this->request);
        $organization = is_array($me['organization'] ?? null) ? $me['organization'] : [];
        $subscription = is_array($me['subscription'] ?? null) ? $me['subscription'] : null;

        return [
            'user' => ['name' => $me['user']['name'] ?? null],
            'membership' => $me['membership'] ?? null,
            'permissions' => $me['permissions'] ?? [],
            'organization' => [
                'name' => $organization['name'] ?? null,
                'status' => $organization['status'] ?? null,
                'verified' => $organization['verified'] ?? null,
                'auction_enabled' => $organization['features']['auction_enabled'] ?? null,
                'billing_profile_complete' => $organization['billing_profile_complete'] ?? null,
                'billing_profile_missing' => $organization['billing_profile_missing'] ?? [],
                'trial_available' => $organization['trial_available'] ?? null,
            ],
            'subscription' => $subscription === null ? null : [
                'plan' => $subscription['plan']['name'] ?? null,
                'source' => $subscription['source'] ?? null,
                'status' => $subscription['status'] ?? null,
                'ends_at' => $subscription['ends_at'] ?? null,
                'days_left' => $subscription['days_left'] ?? null,
            ],
            'can_issue_competitions' => $me['entitlements']['can_issue'] ?? null,
            'unread_notifications' => $me['unread_notifications_count'] ?? 0,
            'links' => ['account' => '/dashboard/account', 'organization' => '/dashboard/organization', 'billing' => '/dashboard/billing', 'plans' => '/dashboard/billing/plans'],
        ];
    }
}
