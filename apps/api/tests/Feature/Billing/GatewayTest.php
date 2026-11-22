<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\PassStatus;
use App\Modules\Billing\Enums\PaymentStatus;
use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Billing\Events\PaymentFailed;
use App\Modules\Billing\Events\PaymentSucceeded;
use App\Modules\Billing\Models\Payment;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\SponsoredPass;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Services\Gateways\MoyasarPaymentGateway;
use App\Modules\Billing\Services\Gateways\PaymentReturnUrl;
use App\Modules\Competitions\Models\Invitation;
use App\Support\Idempotency\IdempotencyKey;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\Billing\Billing;

/*
 * The Moyasar driver (ARCHITECTURE §13.6, docs/build/PRODUCTION_READINESS.json «بوابة الدفع
 * الإلكتروني»): hosted invoices whose success/back URLs return the browser to the web app, whose
 * callback_url (signed) and dashboard webhook (secret_token) reach the API, and whose state is
 * always re-read from Moyasar before a payment is settled. Without keys the payment endpoints
 * answer 503 payments_unavailable and the rest of billing keeps working.
 */

const MOYASAR_TEST_WEB_RETURN = 'https://web.bafo.test/ar/dashboard/billing/checkout/return';

beforeEach(function () {
    Storage::fake('private');
    Http::preventStrayRequests();
    Billing::plans();
    config([
        'app.url' => 'https://api.bafo.test',
        'bafo.billing.allowed_return_urls' => ['https://web.bafo.test'],
        'bafo.billing.gateway.moyasar.base_url' => 'https://moyasar.test',
        'bafo.billing.gateway.moyasar.secret_key' => 'sk_test_placeholder',
        'bafo.billing.gateway.moyasar.webhook_secret' => 'whsec_placeholder',
    ]);
});

function billingMoyasarPayment(array $attributes = []): Payment
{
    return Payment::factory()->create([
        'gateway' => 'moyasar',
        'gateway_reference' => 'inv_123',
        ...$attributes,
    ]);
}

/**
 * The invoice Moyasar returns for the payment (defaults: paid in full, ours).
 */
function billingMoyasarInvoice(Payment $payment, array $overrides = []): array
{
    return [
        'id' => $payment->gateway_reference,
        'status' => 'paid',
        'amount' => $payment->total_minor,
        'currency' => 'SAR',
        'metadata' => ['payment_id' => $payment->public_id],
        ...$overrides,
    ];
}

function billingMoyasarWebhook(array $body): TestResponse
{
    return test()->postJson('/api/app/v1/billing/gateway-webhooks/moyasar', $body);
}

/**
 * Posts to the payment's callback_url exactly as built for Moyasar (path and query).
 */
function billingMoyasarCallback(string $callbackUrl, array $body = []): TestResponse
{
    $parts = parse_url($callbackUrl);

    return test()->postJson(($parts['path'] ?? '').'?'.($parts['query'] ?? ''), $body);
}

function billingMoyasarCheckout(array $body = [], array $headers = []): TestResponse
{
    return test()->postJson('/api/app/v1/billing/checkout/subscription', [
        'plan_id' => Plan::query()->where('code', 'pro')->value('public_id'),
        'interval' => 'monthly',
        'return_url' => MOYASAR_TEST_WEB_RETURN,
        ...$body,
    ], $headers);
}

describe('checkout through Moyasar', function () {
    beforeEach(fn () => config(['bafo.billing.gateway.driver' => 'moyasar']));

    it('opens a hosted invoice: the browser returns to the web app, the server callback goes to the API', function () {
        Http::fake(['moyasar.test/v1/invoices' => Http::response(['id' => 'inv_999', 'status' => 'initiated', 'url' => 'https://checkout.moyasar.test/invoices/inv_999'], 201)]);
        Billing::actingAs(Billing::member());

        $response = billingMoyasarCheckout()
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.total_minor', 172_500)
            ->assertJsonPath('data.redirect_url', 'https://checkout.moyasar.test/invoices/inv_999');

        $payment = Payment::query()->where('public_id', $response->json('data.id'))->firstOrFail();
        $webReturn = MOYASAR_TEST_WEB_RETURN.'?payment='.$payment->public_id.'&gateway=moyasar';

        expect($payment->gateway)->toBe('moyasar')
            ->and($payment->gateway_reference)->toBe('inv_999');

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $request) use ($payment, $webReturn): bool {
            $callback = (string) $request['callback_url'];
            parse_str((string) parse_url($callback, PHP_URL_QUERY), $query);

            return $request->method() === 'POST'
                && $request->url() === 'https://moyasar.test/v1/invoices'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('sk_test_placeholder:'))
                && $request['amount'] === 172_500
                && $request['currency'] === 'SAR'
                && $request['description'] === 'طلب بافو '.$payment->public_id
                && $request['success_url'] === $webReturn
                && $request['back_url'] === $webReturn
                && str_starts_with($callback, 'https://api.bafo.test/api/app/v1/billing/gateway-webhooks/moyasar?')
                && $query['payment'] === $payment->public_id
                && is_string($query['signature']) && strlen($query['signature']) === 64
                && $request['expired_at'] === $payment->expires_at->utc()->toIso8601ZuluString()
                && $request['metadata'] === ['payment_id' => $payment->public_id, 'purpose' => 'subscription'];
        });
    });

    it('only returns the browser to an allow-listed web origin', function (string $returnUrl) {
        Billing::actingAs(Billing::member());

        billingMoyasarCheckout(['return_url' => $returnUrl])
            ->assertStatus(422)
            ->assertJsonPath('code', 'return_url_not_allowed');

        Http::assertNothingSent();
        expect(Payment::query()->count())->toBe(0);
    })->with([
        'another site' => ['https://evil.test/ar/dashboard/billing/checkout/return'],
        'the API host' => ['https://api.bafo.test/api/app/v1/billing/gateway-webhooks/moyasar'],
        'a look-alike host' => ['https://web.bafo.test.evil.test/return'],
        'plain http' => ['http://web.bafo.test/ar/dashboard/billing/checkout/return'],
    ]);

    it('fails the payment and answers 502 when Moyasar returns no hosted page', function (array $body) {
        Http::fake(['moyasar.test/v1/invoices' => Http::response($body, 201)]);
        Billing::actingAs(Billing::member());

        billingMoyasarCheckout()->assertStatus(502)->assertJsonPath('code', 'gateway_error');

        $payment = Payment::query()->firstOrFail();
        expect($payment->status)->toBe(PaymentStatus::Failed)
            ->and($payment->subscription->status)->toBe(SubscriptionStatus::Cancelled);
    })->with([
        'no url' => [['id' => 'inv_1']],
        'not https' => [['id' => 'inv_1', 'url' => 'http://checkout.moyasar.test/invoices/inv_1']],
        'no id' => [['url' => 'https://checkout.moyasar.test/invoices/inv_1']],
    ]);

    it('settles only after Moyasar confirms, never from the return URL', function () {
        Event::fake([PaymentSucceeded::class]);
        Http::fake(['moyasar.test/v1/invoices' => Http::response(['id' => 'inv_777', 'url' => 'https://checkout.moyasar.test/invoices/inv_777'], 201)]);
        $owner = Billing::actingAs(Billing::member());
        $payment = Payment::query()->where('public_id', billingMoyasarCheckout()->assertCreated()->json('data.id'))->firstOrFail();

        // The browser is back on the web page; whatever its query says, show does not settle.
        $this->getJson('/api/app/v1/billing/payments/'.$payment->public_id.'?status=paid&id=inv_777')
            ->assertOk()
            ->assertJsonPath('data.status', 'pending');

        // verify asks Moyasar: still initiated → pending.
        Http::fake(['moyasar.test/v1/invoices/inv_777' => Http::sequence()
            ->push(billingMoyasarInvoice($payment, ['status' => 'initiated']))
            ->push(billingMoyasarInvoice($payment))]);

        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')->assertOk()->assertJsonPath('data.status', 'pending');
        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')->assertOk()->assertJsonPath('data.status', 'succeeded');

        expect($payment->refresh()->subscription->status)->toBe(SubscriptionStatus::Active)
            ->and($payment->created_by_user_id)->toBe($owner->id);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'GET' && $request->url() === 'https://moyasar.test/v1/invoices/inv_777');
    });
});

describe('the return URL Moyasar sends the browser to', function () {
    beforeEach(fn () => config(['bafo.billing.gateway.driver' => 'moyasar']));

    it('keeps the payment id intact whatever query Moyasar appends', function (string $glue) {
        Http::fake(['moyasar.test/v1/invoices' => Http::response(['id' => 'inv_999', 'url' => 'https://checkout.moyasar.test/invoices/inv_999'], 201)]);
        Billing::actingAs(Billing::member());
        $paymentId = billingMoyasarCheckout()->assertCreated()->json('data.id');

        $urls = [];
        Http::assertSent(function (HttpRequest $request) use (&$urls): bool {
            $urls = [(string) $request['success_url'], (string) $request['back_url']];

            return true;
        });

        foreach ($urls as $url) {
            // As the browser arrives: Moyasar's own parameters merged with `&`, or added after a second `?`.
            parse_str((string) parse_url($url.$glue.'id=inv_999&status=paid&message=APPROVED', PHP_URL_QUERY), $query);

            expect($query['payment'] ?? null)->toBe($paymentId);
        }
    })->with(['merged' => ['&'], 'second question mark' => ['?']]);
});

describe('retrying a checkout after a Moyasar error', function () {
    beforeEach(fn () => config(['bafo.billing.gateway.driver' => 'moyasar']));

    it('opens a new hosted invoice for the same Idempotency-Key instead of replaying the failure', function () {
        Http::fake(['moyasar.test/v1/invoices' => Http::sequence()
            ->push(['type' => 'api_error', 'message' => 'boom'], 500)
            ->push(['id' => 'inv_2', 'url' => 'https://checkout.moyasar.test/invoices/inv_2'], 201)]);
        Billing::actingAs(Billing::member());
        $headers = ['Idempotency-Key' => 'checkout-retry-0001'];

        billingMoyasarCheckout(headers: $headers)->assertStatus(502)->assertJsonPath('code', 'gateway_error');
        $failed = Payment::query()->firstOrFail();

        $retry = billingMoyasarCheckout(headers: $headers)
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.redirect_url', 'https://checkout.moyasar.test/invoices/inv_2');
        $opened = Payment::query()->where('public_id', $retry->json('data.id'))->firstOrFail();

        expect($opened->id)->not->toBe($failed->id)
            ->and($opened->idempotency_key)->toBe('checkout-retry-0001')
            ->and($opened->subscription->status)->toBe(SubscriptionStatus::PendingPayment)
            ->and($failed->refresh()->status)->toBe(PaymentStatus::Failed)
            ->and($failed->idempotency_key)->toBeNull()
            ->and($failed->metadata['released_idempotency_key'] ?? null)->toBe('checkout-retry-0001')
            ->and($failed->subscription->status)->toBe(SubscriptionStatus::Cancelled);

        // The opened checkout is now what the key answers.
        billingMoyasarCheckout(headers: $headers)->assertCreated()->assertJsonPath('data.id', $opened->public_id);
        Http::assertSentCount(2);
    });

    it('opens a new sponsorship checkout for the same Idempotency-Key, holding the passes again', function () {
        Http::fake(['moyasar.test/v1/invoices' => Http::sequence()
            ->push(['type' => 'api_error', 'message' => 'boom'], 503)
            ->push(['id' => 'inv_3', 'url' => 'https://checkout.moyasar.test/invoices/inv_3'], 201)]);
        Billing::fakeCompetitionActions();
        [$owner, $competition] = Billing::sponsoringIssuer();
        Billing::sponsorship($competition);
        Invitation::factory()->count(2)->create(['competition_id' => $competition->id]);
        Billing::actingAs($owner);
        $checkout = fn (): TestResponse => $this->postJson("/api/app/v1/competitions/{$competition->public_id}/sponsorship/checkout", [
            'intent' => 'publish',
            'return_url' => MOYASAR_TEST_WEB_RETURN,
        ], ['Idempotency-Key' => 'sponsor-retry-0001']);

        $checkout()->assertStatus(502)->assertJsonPath('code', 'gateway_error');
        $failed = Payment::query()->firstOrFail();
        $openedId = $checkout()
            ->assertCreated()
            ->assertJsonPath('data.redirect_url', 'https://checkout.moyasar.test/invoices/inv_3')
            ->json('data.id');
        $opened = Payment::query()->where('public_id', $openedId)->firstOrFail();

        expect($opened->id)->not->toBe($failed->id)
            ->and($failed->refresh()->idempotency_key)->toBeNull()
            ->and($opened->idempotency_key)->toBe('sponsor-retry-0001')
            ->and(SponsoredPass::query()->where('payment_id', $failed->id)->where('status', '!=', PassStatus::Void->value)->count())->toBe(0)
            ->and(SponsoredPass::query()->where('payment_id', $opened->id)->where('status', PassStatus::Pending->value)->count())->toBeGreaterThan(0);
    });

    it('still replays a checkout that opened, even after the payer was declined', function () {
        Http::fake(['moyasar.test/v1/invoices' => Http::response(['id' => 'inv_4', 'url' => 'https://checkout.moyasar.test/invoices/inv_4'], 201)]);
        Billing::actingAs(Billing::member());
        $headers = ['Idempotency-Key' => 'checkout-replay-0001'];
        $id = billingMoyasarCheckout(headers: $headers)->assertCreated()->json('data.id');
        Payment::query()->where('public_id', $id)->update(['status' => PaymentStatus::Failed->value, 'failure_code' => 'canceled']);
        // Past the idempotency middleware's own 24 h replay: the checkout action answers.
        IdempotencyKey::query()->delete();

        billingMoyasarCheckout(headers: $headers)->assertCreated()->assertJsonPath('data.id', $id)->assertJsonPath('data.status', 'failed');

        expect(Payment::query()->count())->toBe(1);
        Http::assertSentCount(1);
    });
});

describe('the invoice callback_url', function () {
    it('settles a paid invoice after re-reading it from Moyasar, ignoring the body', function () {
        Event::fake([PaymentSucceeded::class]);
        $payment = billingMoyasarPayment();
        Http::fake(['moyasar.test/v1/invoices/inv_123' => Http::response(billingMoyasarInvoice($payment))]);

        billingMoyasarCallback(app(MoyasarPaymentGateway::class)->callbackUrl($payment), [
            'id' => 'inv_other', 'status' => 'failed', 'amount' => 1,
        ])->assertOk()->assertJsonPath('data', []);

        expect($payment->refresh()->status)->toBe(PaymentStatus::Succeeded);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://moyasar.test/v1/invoices/inv_123');
    });

    it('rejects a forged or borrowed signature without calling Moyasar', function () {
        $payment = billingMoyasarPayment();
        $other = billingMoyasarPayment(['gateway_reference' => 'inv_456']);
        $otherCallback = app(MoyasarPaymentGateway::class)->callbackUrl($other);
        parse_str((string) parse_url($otherCallback, PHP_URL_QUERY), $otherQuery);

        $forged = '/api/app/v1/billing/gateway-webhooks/moyasar?'.http_build_query(['payment' => $payment->public_id, 'signature' => str_repeat('0', 64)]);
        $borrowed = '/api/app/v1/billing/gateway-webhooks/moyasar?'.http_build_query(['payment' => $payment->public_id, 'signature' => $otherQuery['signature']]);

        $this->postJson($forged, ['status' => 'paid'])->assertStatus(400)->assertJsonPath('code', 'invalid_webhook');
        $this->postJson($borrowed, ['status' => 'paid'])->assertStatus(400)->assertJsonPath('code', 'invalid_webhook');

        Http::assertNothingSent();
        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
    });

    it('signs with APP_KEY, so a callback signed under another key is rejected', function () {
        $payment = billingMoyasarPayment();
        $callback = app(MoyasarPaymentGateway::class)->callbackUrl($payment);
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

        billingMoyasarCallback($callback)->assertStatus(400)->assertJsonPath('code', 'invalid_webhook');
        Http::assertNothingSent();
    });
});

describe('the dashboard webhook', function () {
    it('re-reads a verified payment_paid event from Moyasar and fulfils it', function () {
        $payment = billingMoyasarPayment();
        Http::fake(['moyasar.test/v1/invoices/inv_123' => Http::response(billingMoyasarInvoice($payment))]);

        billingMoyasarWebhook([
            'id' => 'evt_1',
            'type' => 'payment_paid',
            'secret_token' => 'whsec_placeholder',
            'live' => false,
            'data' => ['id' => 'pay_1', 'invoice_id' => 'inv_123', 'status' => 'paid', 'amount' => 1, 'currency' => 'USD'],
        ])->assertOk()->assertJsonPath('data', []);

        expect($payment->refresh()->status)->toBe(PaymentStatus::Succeeded)
            ->and($payment->paid_at)->not->toBeNull();
    });

    it('is idempotent: a repeated delivery changes nothing and does not call Moyasar again', function () {
        Event::fake([PaymentSucceeded::class]);
        $payment = billingMoyasarPayment();
        Http::fake(['moyasar.test/v1/invoices/inv_123' => Http::response(billingMoyasarInvoice($payment))]);
        $event = ['type' => 'payment_paid', 'secret_token' => 'whsec_placeholder', 'data' => ['id' => 'pay_1', 'invoice_id' => 'inv_123']];

        billingMoyasarWebhook($event)->assertOk();
        $paidAt = $payment->refresh()->paid_at;

        billingMoyasarWebhook($event)->assertOk();
        billingMoyasarCallback(app(MoyasarPaymentGateway::class)->callbackUrl($payment))->assertOk();

        expect($payment->refresh()->status)->toBe(PaymentStatus::Succeeded)
            ->and($payment->paid_at?->equalTo($paidAt))->toBeTrue()
            ->and(Subscription::query()->where('payment_id', $payment->id)->where('status', SubscriptionStatus::Active->value)->count())->toBeLessThanOrEqual(1);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        Http::assertSentCount(1);
    });

    it('rejects a tampered or forged webhook with 400 invalid_webhook', function (array $body, array $config = []) {
        config($config);
        $payment = billingMoyasarPayment();

        billingMoyasarWebhook($body)->assertStatus(400)->assertJsonPath('code', 'invalid_webhook');

        Http::assertNothingSent();
        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
    })->with([
        'wrong secret' => [['type' => 'payment_paid', 'secret_token' => 'nope', 'data' => ['invoice_id' => 'inv_123', 'status' => 'paid']]],
        'secret prefix' => [['type' => 'payment_paid', 'secret_token' => 'whsec_', 'data' => ['invoice_id' => 'inv_123']]],
        'secret inside data' => [['type' => 'payment_paid', 'data' => ['invoice_id' => 'inv_123', 'secret_token' => 'whsec_placeholder']]],
        'no secret' => [['type' => 'payment_paid', 'data' => ['invoice_id' => 'inv_123', 'status' => 'paid']]],
        'secret not a string' => [['type' => 'payment_paid', 'secret_token' => ['whsec_placeholder'], 'data' => ['invoice_id' => 'inv_123']]],
        'no webhook secret configured' => [
            ['type' => 'payment_paid', 'secret_token' => '', 'data' => ['invoice_id' => 'inv_123']],
            ['bafo.billing.gateway.moyasar.webhook_secret' => ''],
        ],
    ]);

    it('acknowledges the webhook verification event and logs its code for ops', function () {
        Log::spy();

        billingMoyasarWebhook([
            'type' => 'webhook_verification',
            'secret_token' => 'whsec_placeholder',
            'data' => ['webhook_id' => 'wh_1', 'verification_code' => '482913'],
        ])->assertOk();

        Http::assertNothingSent();
        Log::shouldHaveReceived('notice')->withArgs(fn (string $message, array $context): bool => $context['verification_code'] === '482913'
            && $context['webhook_id'] === 'wh_1')->once();
    });

    it('acknowledges events about Moyasar payments that are not BAFO invoices', function (array $data) {
        $payment = billingMoyasarPayment();

        billingMoyasarWebhook(['type' => 'payment_paid', 'secret_token' => 'whsec_placeholder', 'data' => $data])->assertOk();

        Http::assertNothingSent();
        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
    })->with([
        'no invoice' => [['id' => 'inv_123', 'status' => 'paid']],
        'unknown invoice' => [['id' => 'pay_9', 'invoice_id' => 'inv_unknown']],
    ]);

    it('has no webhooks on the fake gateway', function () {
        $this->postJson('/api/app/v1/billing/gateway-webhooks/fake', [])->assertStatus(400)->assertJsonPath('code', 'invalid_webhook');
    });

    it('answers 404 for an unknown gateway', function () {
        $this->postJson('/api/app/v1/billing/gateway-webhooks/paypal', [])->assertNotFound();
    });
});

describe('what Moyasar reports', function () {
    it('maps the invoice status', function (string $status, PaymentStatus $expected) {
        $payment = billingMoyasarPayment();
        Http::fake(['moyasar.test/*' => Http::response(billingMoyasarInvoice($payment, ['status' => $status]))]);
        Billing::actingAs(Billing::member($payment->organization));

        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')
            ->assertOk()
            ->assertJsonPath('data.status', $expected->value);
    })->with([
        ['paid', PaymentStatus::Succeeded],
        // A declined attempt: the hosted invoice stays payable until it expires.
        ['failed', PaymentStatus::Pending],
        ['expired', PaymentStatus::Failed],
        ['canceled', PaymentStatus::Failed],
        ['voided', PaymentStatus::Failed],
        ['refunded', PaymentStatus::Failed],
        ['initiated', PaymentStatus::Pending],
        ['on_hold', PaymentStatus::Pending],
    ]);

    it('rejects a paid amount or currency that does not match and flags the payment for review', function (array $overrides) {
        Event::fake([PaymentSucceeded::class]);
        $payment = billingMoyasarPayment();
        $overrides = array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value($payment) : $value, $overrides);
        Http::fake(['moyasar.test/v1/invoices/inv_123' => Http::response(billingMoyasarInvoice($payment, $overrides))]);

        billingMoyasarWebhook(['type' => 'payment_paid', 'secret_token' => 'whsec_placeholder', 'data' => ['invoice_id' => 'inv_123']])->assertOk();

        $payment->refresh();
        expect($payment->status)->toBe(PaymentStatus::Failed)
            ->and($payment->failure_code)->toBe('amount_mismatch')
            ->and($payment->metadata['needs_manual_review'] ?? null)->toBeTrue()
            ->and($payment->subscription?->status)->not->toBe(SubscriptionStatus::Active);
        Event::assertNotDispatched(PaymentSucceeded::class);
    })->with([
        'less' => [['amount' => fn (Payment $payment): int => $payment->total_minor - 1]],
        'more' => [['amount' => fn (Payment $payment): int => $payment->total_minor + 100]],
        'currency' => [['currency' => 'USD']],
    ]);

    it('refuses an invoice that is not the payment\'s', function (array $overrides) {
        $payment = billingMoyasarPayment();
        Http::fake(['moyasar.test/v1/invoices/inv_123' => Http::response(billingMoyasarInvoice($payment, $overrides))]);
        Billing::actingAs(Billing::member($payment->organization));

        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')
            ->assertStatus(502)
            ->assertJsonPath('code', 'gateway_error')
            ->assertJsonPath('details.reason', 'reference_mismatch');

        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
    })->with([
        'another invoice' => [['id' => 'inv_other']],
        'another payment' => [['metadata' => ['payment_id' => '01hzzzzzzzzzzzzzzzzzzzzzzz']]],
    ]);

    it('keeps a declined attempt payable: the invoice failed, then the payer paid on the same page', function () {
        Event::fake([PaymentSucceeded::class, PaymentFailed::class]);
        config(['bafo.billing.gateway.driver' => 'moyasar']);
        Http::fake(['moyasar.test/v1/invoices' => Http::response(['id' => 'inv_555', 'url' => 'https://checkout.moyasar.test/invoices/inv_555'], 201)]);
        Billing::actingAs(Billing::member());
        $payment = Payment::query()->where('public_id', billingMoyasarCheckout()->assertCreated()->json('data.id'))->firstOrFail();
        Http::fake(['moyasar.test/v1/invoices/inv_555' => Http::sequence()
            ->push(billingMoyasarInvoice($payment, ['status' => 'failed']))
            ->push(billingMoyasarInvoice($payment))]);
        $event = fn (string $type): array => ['type' => $type, 'secret_token' => 'whsec_placeholder', 'data' => ['id' => 'pay_1', 'invoice_id' => 'inv_555']];

        billingMoyasarWebhook($event('payment_failed'))->assertOk();

        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending)
            ->and($payment->subscription->status)->toBe(SubscriptionStatus::PendingPayment);

        billingMoyasarWebhook($event('payment_paid'))->assertOk();

        $payment->refresh();
        expect($payment->status)->toBe(PaymentStatus::Succeeded)
            ->and($payment->subscription->status)->toBe(SubscriptionStatus::Active)
            ->and($payment->metadata['needs_manual_review'] ?? null)->toBeNull();
        Event::assertNotDispatched(PaymentFailed::class);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    });

    it('expires a payment whose invoice failed once the checkout hold has passed', function () {
        $payment = billingMoyasarPayment();
        Http::fake(['moyasar.test/v1/invoices/inv_123' => Http::response(billingMoyasarInvoice($payment, ['status' => 'failed']))]);
        $this->travel(31)->minutes();

        $this->artisan('billing:reconcile-payments')->assertSuccessful();

        expect($payment->refresh()->status)->toBe(PaymentStatus::Expired)
            ->and($payment->failure_code)->toBe('expired');
    });

    it('applies money Moyasar takes after it failed the payment, flagged for review when the order is gone', function () {
        Event::fake([PaymentSucceeded::class, PaymentFailed::class]);
        Log::spy();
        config(['bafo.billing.gateway.driver' => 'moyasar']);
        Http::fake(['moyasar.test/v1/invoices' => Http::response(['id' => 'inv_666', 'url' => 'https://checkout.moyasar.test/invoices/inv_666'], 201)]);
        Billing::actingAs(Billing::member());
        $payment = Payment::query()->where('public_id', billingMoyasarCheckout()->assertCreated()->json('data.id'))->firstOrFail();
        Http::fake(['moyasar.test/v1/invoices/inv_666' => Http::sequence()
            ->push(billingMoyasarInvoice($payment, ['status' => 'canceled']))
            ->push(billingMoyasarInvoice($payment))]);
        $event = ['type' => 'payment_paid', 'secret_token' => 'whsec_placeholder', 'data' => ['id' => 'pay_1', 'invoice_id' => 'inv_666']];

        billingMoyasarWebhook($event)->assertOk();

        expect($payment->refresh()->status)->toBe(PaymentStatus::Failed)
            ->and($payment->failure_code)->toBe('canceled')
            ->and($payment->subscription->status)->toBe(SubscriptionStatus::Cancelled);

        // The payer's verify and the reconciler leave a failed payment alone (no Moyasar call).
        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')->assertOk()->assertJsonPath('data.status', 'failed');
        $this->travel(6)->minutes();
        $this->artisan('billing:reconcile-payments')->assertSuccessful();
        Http::assertSentCount(1); // since the second Http::fake: the one GET that answered `canceled`

        // An authentic webhook: Moyasar now reports the invoice paid, which is never ignored.
        billingMoyasarWebhook($event)->assertOk();

        $payment->refresh();
        expect($payment->status)->toBe(PaymentStatus::Succeeded)
            ->and($payment->paid_at)->not->toBeNull()
            ->and($payment->metadata['needs_manual_review'] ?? null)->toBeTrue()
            ->and($payment->subscription->status)->toBe(SubscriptionStatus::Cancelled);
        Event::assertDispatchedTimes(PaymentFailed::class, 1);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'it had failed as paid'))->once();
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'could not be fulfilled'))->once();

        // Repeated deliveries change nothing and no longer call Moyasar.
        billingMoyasarWebhook($event)->assertOk();
        Http::assertSentCount(2);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    });

    it('flags late money of another amount on a failed payment without failing it twice', function () {
        Event::fake([PaymentSucceeded::class, PaymentFailed::class]);
        $payment = billingMoyasarPayment(['status' => PaymentStatus::Failed, 'failure_code' => 'canceled', 'failed_at' => now()]);
        Http::fake(['moyasar.test/v1/invoices/inv_123' => Http::response(billingMoyasarInvoice($payment, ['amount' => $payment->total_minor - 1]))]);
        $event = ['type' => 'payment_paid', 'secret_token' => 'whsec_placeholder', 'data' => ['invoice_id' => 'inv_123']];

        billingMoyasarWebhook($event)->assertOk();
        billingMoyasarWebhook($event)->assertOk();

        $payment->refresh();
        expect($payment->status)->toBe(PaymentStatus::Failed)
            ->and($payment->failure_code)->toBe('amount_mismatch')
            ->and($payment->metadata['needs_manual_review'] ?? null)->toBeTrue()
            ->and($payment->metadata['gateway_amount_minor'] ?? null)->toBe($payment->total_minor - 1);
        Event::assertNotDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentSucceeded::class);
        // The second delivery: an amount mismatch is already with the admins and is not re-read.
        Http::assertSentCount(1);
    });

    it('answers 502 gateway_error when Moyasar fails', function () {
        Http::fake(['moyasar.test/*' => Http::response(['type' => 'api_error', 'message' => 'boom'], 500)]);
        $payment = billingMoyasarPayment();
        Billing::actingAs(Billing::member($payment->organization));

        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')
            ->assertStatus(502)
            ->assertJsonPath('code', 'gateway_error');

        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
    });
});

describe('without Moyasar keys', function () {
    beforeEach(fn () => config([
        'bafo.billing.gateway.driver' => 'moyasar',
        'bafo.billing.gateway.moyasar.secret_key' => '',
        'bafo.billing.gateway.moyasar.publishable_key' => '',
        'bafo.billing.gateway.moyasar.webhook_secret' => '',
    ]));

    it('answers the subscription checkout with 503 payments_unavailable and stores nothing', function (string $locale) {
        Billing::actingAs(Billing::member());

        billingMoyasarCheckout(headers: ['Accept-Language' => $locale])
            ->assertStatus(503)
            ->assertJsonPath('code', 'payments_unavailable')
            ->assertJsonPath('message', __('billing.errors.gateway_not_configured', [], $locale));

        Http::assertNothingSent();
        expect(Payment::query()->count())->toBe(0)
            ->and(Subscription::query()->count())->toBe(0);
    })->with(['ar', 'en']);

    it('answers the sponsorship checkout with 503 payments_unavailable and holds no passes', function () {
        Billing::fakeCompetitionActions();
        [$owner, $competition] = Billing::sponsoringIssuer();
        Billing::sponsorship($competition);
        Invitation::factory()->count(2)->create(['competition_id' => $competition->id]);
        Billing::actingAs($owner);

        $this->postJson("/api/app/v1/competitions/{$competition->public_id}/sponsorship/checkout", [
            'intent' => 'publish',
            'return_url' => MOYASAR_TEST_WEB_RETURN,
        ])->assertStatus(503)->assertJsonPath('code', 'payments_unavailable');

        expect(Payment::query()->count())->toBe(0)
            ->and(SponsoredPass::query()->count())->toBe(0);
    });

    it('answers verify and an authentic callback with 503 payments_unavailable, a forged webhook with 400', function () {
        $payment = billingMoyasarPayment();
        Billing::actingAs(Billing::member($payment->organization));

        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')
            ->assertStatus(503)
            ->assertJsonPath('code', 'payments_unavailable');
        billingMoyasarCallback(app(MoyasarPaymentGateway::class)->callbackUrl($payment))
            ->assertStatus(503)
            ->assertJsonPath('code', 'payments_unavailable');
        billingMoyasarWebhook(['type' => 'payment_paid', 'secret_token' => '', 'data' => ['invoice_id' => 'inv_123']])
            ->assertStatus(400)
            ->assertJsonPath('code', 'invalid_webhook');

        $this->getJson('/api/app/v1/billing/payments/'.$payment->public_id)->assertOk()->assertJsonPath('data.status', 'pending');
        Http::assertNothingSent();
    });

    it('keeps the plans and the 30-day trial working in production', function () {
        $this->app['env'] = 'production';

        try {
            Billing::actingAs(Billing::member());

            $this->getJson('/api/app/v1/plans')->assertOk();
            billingMoyasarCheckout()->assertStatus(503)->assertJsonPath('code', 'payments_unavailable');
            $this->postJson('/api/app/v1/billing/trial')
                ->assertCreated()
                ->assertJsonPath('data.source', 'trial')
                ->assertJsonPath('data.total_days', 30);
            $this->getJson('/api/app/v1/billing/subscription')->assertOk();
        } finally {
            $this->app['env'] = 'testing';
        }

        Http::assertNothingSent();
    });

    it('still refuses the fake gateway in production', function () {
        config(['bafo.billing.gateway.driver' => 'fake']);
        $this->app['env'] = 'production';

        try {
            Billing::actingAs(Billing::member());
            billingMoyasarCheckout()->assertStatus(503)->assertJsonPath('code', 'payments_unavailable');
        } finally {
            $this->app['env'] = 'testing';
        }

        expect(Payment::query()->count())->toBe(0);
    });

    it('answers 503 payments_unavailable for an unknown driver name', function () {
        config(['bafo.billing.gateway.driver' => 'moyassar']);
        Billing::actingAs(Billing::member());

        billingMoyasarCheckout()->assertStatus(503)->assertJsonPath('code', 'payments_unavailable');
        expect(Payment::query()->count())->toBe(0);
    });
});

describe('Moyasar keys in production', function () {
    beforeEach(function () {
        config(['bafo.billing.gateway.driver' => 'moyasar']);
        $this->app['env'] = 'production';
    });

    afterEach(function () {
        $this->app['env'] = 'testing';
    });

    it('refuses a test secret key: payments answer 503 and the misconfiguration is logged as critical', function () {
        Log::spy();
        Billing::actingAs(Billing::member());

        billingMoyasarCheckout()->assertStatus(503)->assertJsonPath('code', 'payments_unavailable');

        Http::assertNothingSent();
        expect(Payment::query()->count())->toBe(0);
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message): bool => str_contains($message, 'test secret key'))->atLeast()->once();
    });

    it('does not settle through a test key either', function () {
        $payment = billingMoyasarPayment();

        billingMoyasarCallback(app(MoyasarPaymentGateway::class)->callbackUrl($payment))
            ->assertStatus(503)
            ->assertJsonPath('code', 'payments_unavailable');

        Http::assertNothingSent();
        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
    });

    it('takes payments with a live key, or with a test key when MOYASAR_ALLOW_TEST_KEYS is set', function (array $config) {
        config($config);
        Http::fake(['moyasar.test/v1/invoices' => Http::response(['id' => 'inv_1', 'url' => 'https://checkout.moyasar.test/invoices/inv_1'], 201)]);
        Billing::actingAs(Billing::member());

        billingMoyasarCheckout()->assertCreated()->assertJsonPath('data.redirect_url', 'https://checkout.moyasar.test/invoices/inv_1');
    })->with([
        'live key' => [['bafo.billing.gateway.moyasar.secret_key' => 'sk_live_placeholder']],
        'test key on a staging stack' => [['bafo.billing.gateway.moyasar.allow_test_keys' => true]],
    ]);
});

describe('the return URL', function () {
    it('adds the payment id, keeping an existing query and fragment', function (string $returnUrl, string $expected) {
        $payment = Payment::factory()->make(['public_id' => '01jabc']);

        expect(PaymentReturnUrl::for($payment, $returnUrl))->toBe($expected);
    })->with([
        ['https://web.bafo.test/ar/return', 'https://web.bafo.test/ar/return?payment=01jabc'],
        ['https://web.bafo.test/ar/return?x=1', 'https://web.bafo.test/ar/return?x=1&payment=01jabc'],
        ['https://web.bafo.test/ar/return#top', 'https://web.bafo.test/ar/return?payment=01jabc#top'],
    ]);

    it('puts trailing parameters after the payment id, never replacing it', function () {
        $payment = Payment::factory()->make(['public_id' => '01jabc']);

        expect(PaymentReturnUrl::for($payment, 'https://web.bafo.test/ar/return', ['gateway' => 'moyasar']))
            ->toBe('https://web.bafo.test/ar/return?payment=01jabc&gateway=moyasar')
            ->and(PaymentReturnUrl::for($payment, 'https://web.bafo.test/ar/return', ['payment' => 'other', 'gateway' => 'moyasar']))
            ->toBe('https://web.bafo.test/ar/return?payment=01jabc&gateway=moyasar');
    });

    it('reads the allowed origins from BILLING_ALLOWED_RETURN_ORIGINS, then the old name, then WEB_URL', function (array $env, array $expected) {
        $keys = ['BILLING_ALLOWED_RETURN_ORIGINS', 'BILLING_ALLOWED_RETURN_URLS', 'WEB_URL'];
        $saved = [];

        foreach ($keys as $key) {
            $saved[$key] = getenv($key);
            $value = $env[$key] ?? null;
            putenv($value === null ? $key : "{$key}={$value}");

            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
        }

        try {
            $config = require app_path('Modules/Billing/config.php');
            expect($config['allowed_return_urls'])->toBe($expected);
        } finally {
            foreach ($saved as $key => $value) {
                putenv($value === false ? $key : "{$key}={$value}");

                if ($value === false) {
                    unset($_ENV[$key], $_SERVER[$key]);
                } else {
                    $_ENV[$key] = $_SERVER[$key] = $value;
                }
            }
        }
    })->with([
        'contract name' => [
            ['BILLING_ALLOWED_RETURN_ORIGINS' => 'https://web.bafo.test, https://bafo.sa', 'BILLING_ALLOWED_RETURN_URLS' => 'https://old.test', 'WEB_URL' => 'https://web.test'],
            ['https://web.bafo.test', 'https://bafo.sa'],
        ],
        'old name' => [['BILLING_ALLOWED_RETURN_URLS' => 'https://old.test', 'WEB_URL' => 'https://web.test'], ['https://old.test']],
        'web url' => [['WEB_URL' => 'https://web.test'], ['https://web.test']],
        'nothing' => [[], ['http://localhost:3000']],
    ]);
});
