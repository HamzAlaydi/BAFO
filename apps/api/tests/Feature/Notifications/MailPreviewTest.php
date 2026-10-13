<?php

declare(strict_types=1);

use App\Modules\Notifications\NotificationsServiceProvider;
use App\Modules\Notifications\Support\MailPreviewGate;
use App\Modules\Notifications\Support\MailPreviewRegistry;
use Illuminate\Routing\Router;

/*
|--------------------------------------------------------------------------
| E-mail previews (FEEDBACK_R1 §12.3, item 18)
|--------------------------------------------------------------------------
|
| /dev/mail-previews lists every e-mail and renders each one in Arabic and English with sample
| data. Never in production; in `local` always; elsewhere only with DEMO_MAIL_PREVIEW=true.
|
*/

/**
 * Switches the environment and the flag, then registers the routes as a boot would.
 */
function previewEnvironment(object $test, string $environment, bool $flag): void
{
    app()['env'] = $environment;
    config(['bafo.notifications.mail_preview' => $flag]);

    NotificationsServiceProvider::registerMailPreviewRoutes();
    app(Router::class)->getRoutes()->refreshNameLookups();
    app(Router::class)->getRoutes()->refreshActionLookups();
}

it('is not registered in the test environment', function () {
    expect(MailPreviewGate::enabled())->toBeFalse();

    $this->get('/dev/mail-previews')->assertNotFound();
    $this->get('/dev/mail')->assertNotFound();
});

it('follows the gate matrix', function (string $environment, bool $flag, int $status) {
    previewEnvironment($this, $environment, $flag);

    expect(MailPreviewGate::enabled())->toBe($status === 200);

    $this->get('/dev/mail-previews')->assertStatus($status);
    $this->get('/dev/mail-previews/invitation.subscriber?locale=en')->assertStatus($status);
})->with([
    'production with the flag' => ['production', true, 404],
    'staging with the flag' => ['staging', true, 200],
    'staging without the flag' => ['staging', false, 404],
    'local without the flag' => ['local', false, 200],
]);

it('lists every e-mail by group with its subjects and never lets robots or caches keep it', function () {
    previewEnvironment($this, 'staging', true);

    $response = $this->get('/dev/mail-previews')
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    foreach ([
        'invitation.non_subscriber', 'invitation.subscriber', 'invitation.sponsored', 'invitation.unknown_email',
        'otp.email_verification', 'otp.password_reset', 'otp.invitation_claim', 'team.invitation', 'account.deletion_scheduled',
        'award.won', 'award.not_selected', 'competition.cancelled', 'competition.extended', 'competition.updated',
        'subscription.activated', 'invoice.issued', 'enterprise_lead.received', 'enterprise_lead.internal',
    ] as $key) {
        $response->assertSee('/dev/mail-previews/'.$key.'?locale=ar', false)
            ->assertSee('/dev/mail-previews/'.$key.'?locale=en', false);
    }

    $response->assertSee('دعوة من شركة المثال للتجارة للمشاركة في مناقصة: توريد أجهزة حاسب محمول')
        ->assertSee('الدعوات')
        ->assertSee('الحساب')
        ->assertSee('الفوترة');
});

it('renders every registered e-mail in Arabic and English', function () {
    previewEnvironment($this, 'staging', true);
    $keys = app(MailPreviewRegistry::class)->keys();

    expect(count($keys))->toBeGreaterThan(25);

    foreach ($keys as $key) {
        $ar = $this->get("/dev/mail-previews/{$key}?locale=ar")->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->getContent();
        $en = $this->get("/dev/mail-previews/{$key}?locale=en")->assertOk()->getContent();

        // A missing translation would show as its key, e.g. `competitions.mail.invitation.intro`.
        expect($ar)->toContain('dir="rtl"')
            ->and($en)->toContain('dir="ltr"')
            ->and($ar.$en)->not->toMatch('/\b(competitions|notifications|billing|identity)\.[a-z_]+\.[a-z_]+/');
    }
});

it('answers an unknown key with 404 and redirects the old /dev/mail permanently', function () {
    previewEnvironment($this, 'local', false);

    $this->get('/dev/mail-previews/nope.nothing')->assertNotFound();
    $this->get('/dev/mail')->assertStatus(301)->assertRedirect('/dev/mail-previews');
    $this->get('/dev/mail/award.won')->assertStatus(301)->assertRedirect('/dev/mail-previews');
});

it('says why a person without a BAFO account got the e-mail', function (string $key, string $ar, string $en) {
    previewEnvironment($this, 'staging', true);

    $this->get("/dev/mail-previews/{$key}?locale=ar")->assertOk()->assertSee($ar)
        ->assertDontSee('تصلك هذه الرسالة لأن لديك حساباً في منصة بافو.');
    $this->get("/dev/mail-previews/{$key}?locale=en")->assertOk()->assertSee($en);
})->with([
    'invitation to an unknown address' => ['invitation.unknown_email', 'لأن هذا البريد الإلكتروني دُعي إلى منصة بافو', 'because this address was invited to BAFO'],
    'team invitation' => ['team.invitation', 'لأن هذا البريد الإلكتروني دُعي إلى منصة بافو', 'because this address was invited to BAFO'],
    'quote request confirmation' => ['enterprise_lead.received', 'لأنك أرسلت طلب عرض سعر إلى بافو', 'because you sent a quote request to BAFO'],
    'quote request to sales' => ['enterprise_lead.internal', 'مضبوط لتلقي طلبات عروض الأسعار', 'set to receive BAFO quote requests'],
]);

it('keeps the account footer for e-mails to account holders', function () {
    previewEnvironment($this, 'staging', true);

    $this->get('/dev/mail-previews/invitation.subscriber?locale=ar')->assertOk()->assertSee('تصلك هذه الرسالة لأن لديك حساباً في منصة بافو.');
    $this->get('/dev/mail-previews/competition.extended?locale=en')->assertOk()->assertSee('because you have a BAFO account');
});
