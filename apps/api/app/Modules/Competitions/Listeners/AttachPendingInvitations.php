<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Listeners;

use App\Modules\Competitions\Enums\InvitationStatus;
use App\Modules\Competitions\Models\Invitation;
use App\Modules\Identity\Events\EmailVerified;
use App\Modules\Identity\Events\UserLoggedIn;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

/**
 * When a user verifies an e-mail (ARCHITECTURE §10 `Identity\EmailVerified`) and again at every
 * sign-in (`Identity\UserLoggedIn`), the sent or viewed invitations addressed to it without an
 * organization get the user's organization, so they appear in its "participating" list with
 * their access state (`plan_required` for an organization without a plan).
 *
 * FEEDBACK_R1 §7.1 (item 1): synchronous, so the invitation is there on the very next request;
 * a queued binding could lag or be lost on a host whose worker shares the API container.
 */
final class AttachPendingInvitations implements ShouldHandleEventsAfterCommit
{
    public function handle(EmailVerified|UserLoggedIn $event): void
    {
        $user = $event->user->loadMissing('membership');
        $organizationId = $user->membership?->organization_id;

        if ($organizationId === null || ! $user->hasVerifiedEmail()) {
            return;
        }

        Invitation::query()
            ->where('email', mb_strtolower($user->email))
            ->whereNull('organization_id')
            ->whereIn('status', [InvitationStatus::Sent->value, InvitationStatus::Viewed->value])
            // Never bind an issuer to an invitation of its own competition.
            ->whereHas('competition', static fn ($q) => $q->where('organization_id', '!=', $organizationId))
            ->update(['organization_id' => $organizationId, 'updated_at' => now()]);
    }
}
