<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Services;

use App\Modules\Billing\Contracts\AccessPolicy;
use App\Modules\Billing\Enums\Coverage;
use App\Modules\Competitions\Data\InvitationMailData;
use App\Modules\Competitions\Enums\InvitationMailVariant;
use App\Modules\Competitions\Enums\InvitationStatus;
use App\Modules\Competitions\Events\InvitationSent;
use App\Modules\Competitions\Mail\CompetitionInvitationMail;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Models\Invitation;
use App\Modules\Identity\Models\Organization;
use App\Modules\Identity\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Actor;
use App\Support\Money\Money;
use App\Support\Settings\Settings;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Mail;

/**
 * Sends invitations (ARCHITECTURE §6.2 `→ sent`, §13.11): a new one-time token (40 random bytes,
 * base64url; only its sha256 is stored), the token-carrying mail (queued after commit), and
 * InvitationSent. Resending issues a new token, which invalidates the old one.
 */
final readonly class InvitationSender
{
    public function __construct(private AccessPolicy $access) {}

    /**
     * @param  Collection<int, Invitation>  $invitations
     */
    public function sendAll(Competition $competition, Collection $invitations, Actor $actor, string $auditAction = 'invitation.sent'): void
    {
        if ($invitations->isEmpty()) {
            return;
        }

        $competition->loadMissing('organization');
        $invitations->each(static fn (Invitation $invitation): Invitation => $invitation->setRelation('competition', $competition));
        $coverage = $this->access->coverageFor($invitations);

        foreach ($invitations as $invitation) {
            $this->send($competition, $invitation, $actor, ($coverage[$invitation->id] ?? null) === Coverage::Sponsored, $auditAction);
        }
    }

    public function send(Competition $competition, Invitation $invitation, Actor $actor, bool $sponsored, string $auditAction = 'invitation.sent'): string
    {
        $token = self::newToken();
        $now = Date::now();

        $invitation->forceFill([
            'status' => $invitation->status === InvitationStatus::Draft ? InvitationStatus::Sent : $invitation->status,
            'token_hash' => self::hash($token),
            'sent_at' => $now,
        ])->save();

        // CONTRACT-GAP: the mail goes in the invited user's language when the e-mail belongs to a
        // user, otherwise in Arabic (the default language).
        $user = User::query()->where('email', $invitation->email)->first();
        $locale = $user !== null && in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar';

        Mail::to($invitation->email)->queue(new CompetitionInvitationMail($this->mailData($competition, $invitation, $token, $locale, $sponsored)));

        AuditLogger::log($auditAction, $invitation, meta: ['competition_id' => $competition->public_id], actor: $actor,
            organizationId: $competition->organization_id);

        event(new InvitationSent($invitation, $actor));

        return $token;
    }

    /**
     * The invitation e-mail content (FEEDBACK_R1 §12.4): the variant and its call to action, the
     * details block and the key rules, in `$locale`.
     */
    public function mailData(Competition $competition, Invitation $invitation, string $token, string $locale, bool $sponsored): InvitationMailData
    {
        $competition->loadMissing(['organization', 'category', 'region']);
        [$variant, $cta] = $this->variant($invitation, $sponsored);
        $close = $competition->effective_close_at ?? $competition->scheduled_close_at;

        return new InvitationMailData(
            plainToken: $token,
            locale: $locale,
            variant: $variant,
            cta: $cta,
            issuerName: $competition->organization->name,
            issuerVerified: $competition->organization->isVerified(),
            direction: $competition->direction->value,
            title: $competition->title,
            referenceNo: (string) $competition->reference_no,
            categoryName: self::categoryName($competition, $locale),
            regionName: (string) ($competition->region?->translated('name', $locale) ?? ''),
            opensAt: $competition->bidding_opens_at !== null ? self::riyadh($competition->bidding_opens_at, $locale) : null,
            closesAt: $close !== null ? self::riyadh($close, $locale) : '',
            startPrice: $competition->start_price_minor !== null ? Money::format($competition->start_price_minor, $locale) : null,
            minStep: RulesSummary::minStep($competition, $locale),
            ruleLines: RulesSummary::invitationLines($competition, $locale),
            contactName: $invitation->name,
            support: $this->support(),
        );
    }

    /**
     * FEEDBACK_R1 §12.4 variant selection. An invitation without an organisation addressed to a
     * verified user's e-mail is read as that user's organisation (it binds at the next sign-in).
     *
     * @return array{0: InvitationMailVariant, 1: string}
     */
    private function variant(Invitation $invitation, bool $sponsored): array
    {
        if ($sponsored) {
            return [InvitationMailVariant::Sponsored, InvitationMailData::CTA_OPEN_INVITATION];
        }

        $organization = $invitation->organization_id !== null
            ? Organization::query()->find($invitation->organization_id)
            : (($proven = User::provenOrganizationIdFor($invitation->email)) !== null ? Organization::query()->find($proven) : null);

        if ($organization === null) {
            return [InvitationMailVariant::UnknownEmail, InvitationMailData::CTA_CREATE_ACCOUNT];
        }

        if ($this->access->canIssue($organization)) {
            return [InvitationMailVariant::Subscriber, InvitationMailData::CTA_OPEN_COMPETITION];
        }

        return [
            InvitationMailVariant::NonSubscriber,
            $this->access->trialAvailable($organization) ? InvitationMailData::CTA_START_TRIAL : InvitationMailData::CTA_SUBSCRIBE,
        ];
    }

    private static function categoryName(Competition $competition, string $locale): string
    {
        $name = (string) ($competition->category?->translated('name', $locale) ?? '');
        $other = $competition->category_other_text;

        return $competition->category?->is_other === true && $other !== null && $other !== '' ? $name.': '.$other : $name;
    }

    /**
     * «9 نوفمبر 2026، 3:00 م (بتوقيت الرياض)» / "9 Nov 2026, 3:00 PM (Riyadh time)".
     */
    public static function riyadh(CarbonInterface $time, string $locale): string
    {
        $text = __('competitions.mail.invitation.riyadh_time', ['time' => DisplayTime::format($time, $locale)], $locale);

        return is_string($text) ? $text : DisplayTime::format($time, $locale);
    }

    /**
     * The support contacts of the app settings (`app.support`).
     *
     * @return array{email: string, phone: string}
     */
    private function support(): array
    {
        $support = app(Settings::class)->get('app.support', []);
        $support = is_array($support) ? $support : [];

        return [
            'email' => is_string($support['email'] ?? null) ? $support['email'] : '',
            'phone' => is_string($support['phone'] ?? null) ? $support['phone'] : '',
        ];
    }

    public static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
