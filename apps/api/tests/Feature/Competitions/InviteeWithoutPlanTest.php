<?php

declare(strict_types=1);

use App\Modules\Billing\Models\CompetitionSponsorship;
use App\Modules\Billing\Models\SponsoredPass;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Models\Invitation;
use App\Modules\Identity\Enums\OrgRole;
use App\Modules\Identity\Models\Organization;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Enums\NotificationType;
use App\Modules\Notifications\Services\CompetitionNotifier;
use App\Modules\Notifications\Services\NotificationRenderer;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Competitions\Fixtures;
use Tests\Support\Identity\Accounts;

/*
|--------------------------------------------------------------------------
| An invitation reaches a supplier without a plan (FEEDBACK_R1 §7.1, item 1)
|--------------------------------------------------------------------------
|
| The invitation always shows, with `access.state = plan_required` and `access.cta`
| (`start_trial` / `subscribe`). Binding by e-mail is synchronous at verification and runs again
| at every sign-in; Home leads with `invitations_waiting_plan`; the guest lookup says whether a
| subscription is needed; the in-app invitation says it too.
|
*/

beforeEach(function (): void {
    Mail::fake();
    Accounts::seedCatalog();
    Accounts::publishLegalDocuments();
    config(['bafo.identity.otp.fake_code' => '123456']);
    [$this->issuerOrg, $this->issuer] = Fixtures::issuer();
    $this->competition = Competition::factory()->scheduled()->create(['organization_id' => $this->issuerOrg->id, 'created_by_user_id' => $this->issuer->id]);
});

/**
 * The participating list as the user sees it (a real token).
 *
 * @return array<string, mixed>
 */
function participatingItem(object $test, User $user, Competition $competition): array
{
    $items = $test->getJson('/api/app/v1/competitions?role=participant', Accounts::headers($user))->assertOk()->json('data');

    return collect($items)->firstWhere('id', $competition->public_id) ?? [];
}

it('shows the invitation of a supplier registered before the invite, with the trial CTA', function (): void {
    $supplier = Organization::factory()->create();
    $owner = Accounts::owner($supplier);
    Invitation::factory()->forOrganization($supplier)->sent()->create(['competition_id' => $this->competition->id]);

    $item = participatingItem($this, $owner, $this->competition);

    expect($item['access'])->toMatchArray(['state' => 'plan_required', 'cta' => 'start_trial'])
        ->and($item['invitation']['status'])->toBe('sent');

    $this->getJson("/api/app/v1/competitions/{$this->competition->public_id}", Accounts::headers($owner))
        ->assertOk()
        ->assertJsonPath('data.viewer_role', 'invitee')
        ->assertJsonPath('data.access.state', 'plan_required')
        ->assertJsonPath('data.access.cta', 'start_trial')
        ->assertJsonPath('data.permissions.can_join', false)
        ->assertJsonPath('data.permissions.can_decline', true);
});

it('offers subscribe once the trial was used', function (): void {
    $supplier = Organization::factory()->create(['trial_used_at' => now()->subMonths(3)]);
    $owner = Accounts::owner($supplier);
    Invitation::factory()->forOrganization($supplier)->sent()->create(['competition_id' => $this->competition->id]);

    expect(participatingItem($this, $owner, $this->competition)['access'])->toMatchArray(['state' => 'plan_required', 'cta' => 'subscribe']);
});

it('keeps cta null outside plan_required', function (): void {
    [$invitation, , $owner] = Fixtures::invitee($this->competition);

    expect(participatingItem($this, $owner, $this->competition)['access'])->toMatchArray(['state' => 'join_required', 'cta' => null]);
});

it('binds the invitation synchronously when a supplier registers later with the same e-mail', function (): void {
    $invitation = Invitation::factory()->sent()->create(['competition_id' => $this->competition->id, 'email' => 'owner@acme.sa']);

    $this->postJson('/api/app/v1/auth/register', Accounts::registration())->assertCreated();

    $token = $this->postJson('/api/app/v1/auth/otp/verify', [
        'email' => 'owner@acme.sa',
        'code' => '123456',
        'purpose' => 'email_verification',
        'device_name' => 'web',
    ])->assertOk()->json('data.token');

    $organization = Organization::query()->where('email', 'owner@acme.sa')->sole();

    expect($invitation->refresh()->organization_id)->toBe($organization->id);

    $items = $this->getJson('/api/app/v1/competitions?role=participant', Accounts::bearer($token))->assertOk()->json('data');

    expect($items[0]['id'])->toBe($this->competition->public_id)
        ->and($items[0]['access'])->toMatchArray(['state' => 'plan_required', 'cta' => 'start_trial']);
});

it('binds again at every sign-in', function (): void {
    $supplier = Organization::factory()->create();
    $owner = Accounts::owner($supplier);
    $invitation = Invitation::factory()->sent()->create(['competition_id' => $this->competition->id, 'email' => $owner->email]);

    expect($invitation->organization_id)->toBeNull();

    $this->postJson('/api/app/v1/auth/login', ['email' => $owner->email, 'password' => Accounts::PASSWORD, 'device_name' => 'web'])->assertOk();

    expect($invitation->refresh()->organization_id)->toBe($supplier->id);
});

it('never binds an issuer to its own competition at sign-in', function (): void {
    $invitation = Invitation::factory()->sent()->create(['competition_id' => $this->competition->id, 'email' => $this->issuer->email]);
    $this->issuer->forceFill(['password' => Accounts::PASSWORD])->save();

    $this->postJson('/api/app/v1/auth/login', ['email' => $this->issuer->email, 'password' => Accounts::PASSWORD, 'device_name' => 'web'])->assertOk();

    expect($invitation->refresh()->organization_id)->toBeNull();
});

it('binds by token and code when the invited e-mail differs, and still shows plan_required', function (): void {
    $supplier = Organization::factory()->create();
    $owner = Accounts::owner($supplier);
    Invitation::factory()->sent('claim-other')->create(['competition_id' => $this->competition->id, 'email' => 'buyer@other.sa']);
    $headers = Accounts::headers($owner);

    $this->postJson('/api/app/v1/invitations/claim', ['token' => 'claim-other'], $headers)->assertStatus(202);
    $this->postJson('/api/app/v1/invitations/claim', ['token' => 'claim-other', 'code' => '123456'], $headers)
        ->assertOk()
        ->assertJsonPath('data.competition.access.state', 'plan_required')
        ->assertJsonPath('data.competition.access.cta', 'start_trial');

    expect(participatingItem($this, $owner, $this->competition)['access']['state'])->toBe('plan_required');
});

it('puts invitations_waiting_plan first on Home', function (): void {
    $supplier = Organization::factory()->create();
    $owner = Accounts::owner($supplier);
    Invitation::factory()->forOrganization($supplier)->sent()->create(['competition_id' => $this->competition->id]);
    $live = Competition::factory()->live()->create(['organization_id' => $this->issuerOrg->id]);
    Invitation::factory()->forOrganization($supplier)->viewed()->create(['competition_id' => $live->id]);
    $closed = Competition::factory()->closed()->create(['organization_id' => $this->issuerOrg->id]);
    Invitation::factory()->forOrganization($supplier)->sent()->create(['competition_id' => $closed->id]);

    $alerts = $this->getJson('/api/app/v1/home', Accounts::headers($owner))->assertOk()->json('data.alerts');

    expect($alerts[0])->toBe(['code' => 'invitations_waiting_plan', 'params' => ['count' => 2]]);
});

it('leaves the Home alert out once the organisation has a plan', function (): void {
    [, , $owner] = Fixtures::invitee($this->competition);

    $codes = collect($this->getJson('/api/app/v1/home', Accounts::headers($owner))->assertOk()->json('data.alerts'))->pluck('code');

    expect($codes)->not->toContain('invitations_waiting_plan');
});

it('tells a guest whether a subscription is required', function (): void {
    Invitation::factory()->sent('guest-plain')->create(['competition_id' => $this->competition->id]);

    $this->postJson('/api/app/v1/invitations/lookup', ['token' => 'guest-plain'])
        ->assertOk()
        ->assertJsonPath('data.invitation.requires_subscription', true);

    $sponsorship = CompetitionSponsorship::factory()->funded()->create([
        'competition_id' => $this->competition->id,
        'organization_id' => $this->issuerOrg->id,
    ]);
    $covered = Invitation::factory()->sent('guest-covered')->create(['competition_id' => $this->competition->id, 'sponsored_requested' => true]);
    SponsoredPass::factory()->create(['sponsorship_id' => $sponsorship->id, 'competition_id' => $this->competition->id, 'invitation_id' => $covered->id]);

    $this->postJson('/api/app/v1/invitations/lookup', ['token' => 'guest-covered'])
        ->assertOk()
        ->assertJsonPath('data.invitation.sponsored', true)
        ->assertJsonPath('data.invitation.requires_subscription', false);
});

it('says in the in-app invitation that joining needs a subscription', function (): void {
    Notification::fake();
    $supplier = Organization::factory()->create();
    $owner = User::factory()->withMembership($supplier, OrgRole::Owner)->create();
    $invitation = Invitation::factory()->forOrganization($supplier)->sent()->create(['competition_id' => $this->competition->id]);

    expect(app(CompetitionNotifier::class)->invited($invitation))->toBe(1);

    Notification::assertSentTo($owner, NotificationType::CompetitionInvited->notificationClass(), function ($notification): bool {
        $renderer = app(NotificationRenderer::class);

        return $notification->params['requires_plan'] === true
            && str_ends_with($renderer->body(NotificationType::CompetitionInvited, $notification->params, 'ar'), ' يتطلب الانضمام اشتراكاً فعّالاً.')
            && str_ends_with($renderer->body(NotificationType::CompetitionInvited, $notification->params, 'en'), ' Joining requires an active subscription.');
    });

    [$paidInvitation, , $paidOwner] = Fixtures::invitee($this->competition);
    app(CompetitionNotifier::class)->invited($paidInvitation);

    Notification::assertSentTo($paidOwner, NotificationType::CompetitionInvited->notificationClass(),
        fn ($notification): bool => $notification->params['requires_plan'] === false);
});
