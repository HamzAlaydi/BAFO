<?php

declare(strict_types=1);

use App\Modules\Billing\Models\CompetitionSponsorship;
use App\Modules\Billing\Models\SponsoredPass;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Region;
use App\Modules\Competitions\Data\InvitationMailData;
use App\Modules\Competitions\Enums\InvitationMailVariant;
use App\Modules\Competitions\Mail\CompetitionInvitationMail;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Models\Invitation;
use App\Modules\Competitions\Services\InvitationSender;
use App\Modules\Identity\Models\Organization;
use App\Support\Settings\Settings;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Bidding\Scenario;
use Tests\Support\Competitions\Fixtures;
use Tests\Support\Identity\Accounts;

/*
|--------------------------------------------------------------------------
| The invitation e-mail (FEEDBACK_R1 §12.4, item 19)
|--------------------------------------------------------------------------
|
| Four variants (subscriber, non-subscriber, sponsored, unknown e-mail), each with the full
| details block, the key rules, its call to action and the timing sentence. The token travels in
| the URL fragment only; no offer amount ever appears.
|
*/

beforeEach(function (): void {
    Mail::fake();
    [$this->org, $this->owner] = Fixtures::issuer(['name' => 'شركة المثال للتجارة', 'verified_at' => now()]);
    $this->competition = Competition::factory()->scheduled()->create([
        'organization_id' => $this->org->id,
        'created_by_user_id' => $this->owner->id,
        'title' => 'توريد أجهزة حاسب محمول',
        'category_id' => Category::factory()->create(['name' => ['ar' => 'أجهزة الحاسب', 'en' => 'IT hardware']])->id,
        'region_id' => Region::factory()->create(['name' => ['ar' => 'منطقة الرياض', 'en' => 'Riyadh Region']])->id,
        'start_price_minor' => 25_000_000,
        'min_step_bps' => 50,
        'min_step_minor' => null,
    ]);
});

function invitationMailFor(Competition $competition, Invitation $invitation, string $locale = 'ar', bool $sponsored = false): InvitationMailData
{
    return app(InvitationSender::class)->mailData($competition, $invitation, 'tok-abc', $locale, $sponsored);
}

describe('variant selection', function (): void {
    it('picks subscriber for an organisation with a plan', function (): void {
        [$invitation] = Fixtures::invitee($this->competition);

        $data = invitationMailFor($this->competition, $invitation);

        expect($data->variant)->toBe(InvitationMailVariant::Subscriber)->and($data->cta)->toBe('open_competition');
    });

    it('picks non-subscriber with the trial, then subscribe once the trial was used', function (): void {
        [$invitation, $organization] = Fixtures::invitee($this->competition, plan: false);

        expect(invitationMailFor($this->competition, $invitation)->cta)->toBe('start_trial')
            ->and(invitationMailFor($this->competition, $invitation)->variant)->toBe(InvitationMailVariant::NonSubscriber);

        $organization->forceFill(['trial_used_at' => now()->subYear()])->save();

        expect(invitationMailFor($this->competition, $invitation)->cta)->toBe('subscribe');
    });

    it('picks sponsored when a pass is reserved', function (): void {
        $invitation = Invitation::factory()->sent()->create(['competition_id' => $this->competition->id]);

        $data = invitationMailFor($this->competition, $invitation, sponsored: true);

        expect($data->variant)->toBe(InvitationMailVariant::Sponsored)->and($data->cta)->toBe('open_invitation');
    });

    it('picks unknown e-mail without an organisation, and the user organisation for a known address', function (): void {
        $invitation = Invitation::factory()->sent()->create(['competition_id' => $this->competition->id, 'email' => 'nobody@example.sa']);

        expect(invitationMailFor($this->competition, $invitation)->variant)->toBe(InvitationMailVariant::UnknownEmail)
            ->and(invitationMailFor($this->competition, $invitation)->cta)->toBe('create_account');

        $owner = Accounts::owner(Organization::factory()->create());
        $known = Invitation::factory()->sent()->create(['competition_id' => $this->competition->id, 'email' => $owner->email]);

        expect(invitationMailFor($this->competition, $known)->variant)->toBe(InvitationMailVariant::NonSubscriber);
    });

    it('sends the sponsored variant when the issuer covers every invitee', function (): void {
        $this->org->forceFill(['sponsorship_enabled' => true])->save();
        $sponsorship = CompetitionSponsorship::factory()->funded()->create(['competition_id' => $this->competition->id, 'organization_id' => $this->org->id]);
        $invitation = Invitation::factory()->sent()->create(['competition_id' => $this->competition->id, 'sponsored_requested' => true]);
        SponsoredPass::factory()->create(['sponsorship_id' => $sponsorship->id, 'competition_id' => $this->competition->id, 'invitation_id' => $invitation->id]);
        Fixtures::signIn($this->owner);

        $this->postJson("/api/app/v1/competitions/{$this->competition->public_id}/invitations/{$invitation->public_id}/resend")->assertNoContent();

        Mail::assertQueued(CompetitionInvitationMail::class, fn (CompetitionInvitationMail $mail): bool => $mail->data->variant === InvitationMailVariant::Sponsored);
    });
});

describe('content', function (): void {
    it('shows every detail row, the key rules, the variant block and the timing sentence', function (): void {
        app(Settings::class)->set('app.support', ['email' => 'help@bafo.example', 'phone' => '+966500000001', 'whatsapp' => ''], null);
        [$invitation] = Fixtures::invitee($this->competition, plan: false);
        $html = (new CompetitionInvitationMail(invitationMailFor($this->competition, $invitation)))->render();

        expect($html)->toContain(
            'dir="rtl"',
            'أفضل عرض نهائي',
            'تدعوكم شركة المثال للتجارة للمشاركة في مناقصة «توريد أجهزة حاسب محمول» على منصة بافو.',
            'تفاصيل المنافسة',
            'الجهة الداعية', 'شركة المثال للتجارة · موثّقة',
            'النوع', 'مناقصة · الأقل سعراً يفوز',
            'الرقم المرجعي', (string) $this->competition->reference_no,
            'الفئة', 'أجهزة الحاسب',
            'المنطقة', 'منطقة الرياض',
            'يبدأ استقبال العروض', 'يُغلق', '(بتوقيت الرياض)',
            'سعر السقف', '250,000.00 ر.س',
            'الحد الأدنى للتحسين', '0.5%',
            'قواعد أساسية',
            'يتطلب قبول الدعوة والدخول في المنافسة اشتراكاً فعّالاً في بافو.',
            'ابدأ الفترة التجريبية المجانية',
            'يمكنكم الانضمام في أي وقت حتى إغلاق المنافسة.',
            'قد تطرأ تعديلات في وقت المنافسة، لذا نأمل متابعة الإشعارات.',
            'الاعتذار عن المشاركة',
            'هذه الدعوة شخصية، يُرجى عدم إعادة توجيهها.',
            'help@bafo.example · +966500000001',
        );
    });

    it('renders English left to right with the English subject', function (): void {
        [$invitation] = Fixtures::invitee($this->competition);
        $mail = new CompetitionInvitationMail(invitationMailFor($this->competition, $invitation, 'en'));

        expect($mail->envelope()->subject)->toBe('شركة المثال للتجارة invites you to a tender: توريد أجهزة حاسب محمول')
            ->and($mail->render())->toContain('dir="ltr"', 'Competition details', 'Tender · lowest price wins', 'Open the competition',
                'Your company has an active BAFO subscription', 'Changes to the competition timing may occur', '(Riyadh time)');
    });

    it('puts the token in the URL fragment only, on every link', function (): void {
        [$invitation] = Fixtures::invitee($this->competition, plan: false);
        $html = (new CompetitionInvitationMail(invitationMailFor($this->competition, $invitation)))->render();

        preg_match_all('/href="([^"]+)"/', $html, $links);
        $tokenLinks = array_values(array_filter($links[1], static fn (string $link): bool => str_contains($link, 'tok-abc')));

        expect($tokenLinks)->not->toBeEmpty();

        foreach ($tokenLinks as $link) {
            expect($link)->toStartWith('http://localhost:3000/ar/invitations#t=tok-abc');
        }
    });

    it('never shows an offer amount', function (): void {
        $s = Scenario::make($this, attributes: ['start_price_minor' => 10_000_000, 'min_step_bps' => 50, 'min_step_minor' => null]);
        $s->offer(0, 9_876_500)->assertCreated();
        $invitation = Invitation::factory()->sent()->create(['competition_id' => $s->competition->id]);

        $html = (new CompetitionInvitationMail(app(InvitationSender::class)->mailData($s->refresh(), $invitation, 'tok', 'ar', false)))->render();

        expect($html)->toContain('100,000.00 ر.س')->not->toContain('98,765.00')->not->toContain('9876500');
    });

    it('sends the e-mail when inviting after publish, in the variant of each invitee', function (): void {
        [, $owner] = Fixtures::supplier(plan: false);
        Fixtures::signIn($this->owner);

        $this->postJson("/api/app/v1/competitions/{$this->competition->public_id}/invitations", ['invitations' => [
            ['email' => $owner->email],
            ['email' => 'stranger@example.sa'],
        ]])->assertCreated();

        Mail::assertQueued(CompetitionInvitationMail::class, fn (CompetitionInvitationMail $mail): bool => $mail->hasTo($owner->email)
            && $mail->data->variant === InvitationMailVariant::NonSubscriber);
        Mail::assertQueued(CompetitionInvitationMail::class, fn (CompetitionInvitationMail $mail): bool => $mail->hasTo('stranger@example.sa')
            && $mail->data->variant === InvitationMailVariant::UnknownEmail
            && str_contains($mail->render(), 'أنشئوا حساب منشأتكم في بافو'));
    });
});
