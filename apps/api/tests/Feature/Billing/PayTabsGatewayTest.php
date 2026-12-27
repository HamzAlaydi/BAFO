<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\PaymentStatus;
use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Billing\Events\PaymentSucceeded;
use App\Modules\Billing\Models\Payment;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Services\Gateways\PayTabsPaymentGateway;
use App\Support\Settings\Settings;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\Billing\Billing;

/*
 * The PayTabs driver (ARCHITECTURE §13.6): a Hosted Payment Page whose browser return comes back
 * to the API with a form POST (303 to the web return page), whose server callback reaches the
 * signed webhook route, and whose state is always re-read from PayTabs (`/payment/query`) before a
 * payment is settled. Without keys the payment endpoints answer 503 payments_unavailable and the
 * rest of billing keeps working. In production a test profile (TST… references) never settles.
 */

const PAYTABS_TEST_WEB_RETURN = 'https://web.bafo.test/ar/dashboard/billing/checkout/return';
const PAYTABS_TEST_SERVER_KEY = 'SZJN9-TEST-SERVER-KEY';

beforeEach(function () {
    Storage::fake('private');
    Http::preventStrayRequests();
    Billing::plans();
    config([
        'app.url' => 'https://api.bafo.test',
        'bafo.billing.allowed_return_urls' => ['https://web.bafo.test'],
        'bafo.billing.gateway.driver' => 'paytabs',
        'bafo.billing.gateway.paytabs.base_url' => 'https://paytabs.test',
        'bafo.billing.gateway.paytabs.profile_id' => '87654',
        'bafo.billing.gateway.paytabs.server_key' => PAYTABS_TEST_SERVER_KEY,
        'bafo.billing.gateway.paytabs.allow_test_mode' => false,
    ]);
});

function billingPayTabsPayment(array $attributes = []): Payment
{
    return Payment::factory()->create([
        'gateway' => 'paytabs',
        'gateway_reference' => 'TST2411300000001',
        ...$attributes,
    ]);
}

/**
 * The transaction `/payment/query` returns for the payment (defaults: authorised in full, ours).
 */
function billingPayTabsTransaction(Payment $payment, array $overrides = [], string $status = 'A'): array
{
    return array_replace_recursive([
        'tran_ref' => $payment->gateway_reference,
        'tran_type' => 'Sale',
        'cart_id' => $payment->public_id,
        'cart_description' => 'BAFO',
        'cart_currency' => 'SAR',
        'cart_amount' => PayTabsPaymentGateway::majorAmount($payment->total_minor),
        'tran_currency' => 'SAR',
        'tran_total' => PayTabsPaymentGateway::majorAmount($payment->total_minor),
        'payment_result' => [
            'response_status' => $status,
            'response_code' => 'G12345',
            'response_message' => $status === 'A' ? 'Authorised' : 'Declined',
            'transaction_time' => '2026-11-23T10:00:00Z',
        ],
    ], $overrides);
}

function billingPayTabsCheckout(array $body = [], array $headers = []): TestResponse
{
    return test()->postJson('/api/app/v1/billing/checkout/subscription', [
        'plan_id' => Plan::query()->where('code', 'pro')->value('public_id'),
        'interval' => 'monthly',
        'return_url' => PAYTABS_TEST_WEB_RETURN,
        ...$body,
    ], $headers);
}

/**
 * Calls one of the payment's signed URLs (path and query as built) with a form POST, as PayTabs
 * does.
 */
function billingPayTabsPost(string $url, array $form = []): TestResponse
{
    $parts = parse_url($url);

    return test()->post(($parts['path'] ?? '').'?'.($parts['query'] ?? ''), $form);
}

/**
 * Posts JSON to one of the payment's signed URLs (path and query as built), as PayTabs' server
 * does for the callback.
 */
function billingPayTabsJson(string $url, array $body = []): TestResponse
{
    $parts = parse_url($url);

    return test()->postJson(($parts['path'] ?? '').'?'.($parts['query'] ?? ''), $body);
}

function billingPayTabsHostedPage(string $reference = 'TST2411300000099'): array
{
    return [
        'tran_ref' => $reference,
        'tran_type' => 'Sale',
        'cart_currency' => 'SAR',
        'redirect_url' => 'https://secure.paytabs.test/payment/wr/5DE4630082E4C42D',
        'serviceId' => 2,
        'profileId' => 87654,
        'merchantId' => 12345,
        'trace' => 'PMNT0401.6741.0001',
    ];
}

describe('checkout through PayTabs', function () {
    it('opens a hosted payment page: the browser returns to the API, the server callback goes to the API', function () {
        Http::fake(['paytabs.test/payment/request' => Http::response(billingPayTabsHostedPage())]);
        $member = Billing::actingAs(Billing::member());

        $response = billingPayTabsCheckout()
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.total_minor', 172_500)
            ->assertJsonPath('data.redirect_url', 'https://secure.paytabs.test/payment/wr/5DE4630082E4C42D');

        $payment = Payment::query()->where('public_id', $response->json('data.id'))->firstOrFail();

        expect($payment->gateway)->toBe('paytabs')
            ->and($payment->gateway_reference)->toBe('TST2411300000099');

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $request) use ($payment, $member): bool {
            parse_str((string) parse_url((string) $request['callback'], PHP_URL_QUERY), $callback);
            parse_str((string) parse_url((string) $request['return'], PHP_URL_QUERY), $return);

            return $request->method() === 'POST'
                && $request->url() === 'https://paytabs.test/payment/request'
                && $request->hasHeader('authorization', PAYTABS_TEST_SERVER_KEY)
                && $request['profile_id'] === 87654
                && $request['tran_type'] === 'sale'
                && $request['tran_class'] === 'ecom'
                && $request['cart_id'] === $payment->public_id
                && $request['cart_currency'] === 'SAR'
                && $request['cart_amount'] === '1725.00'
                && $request['cart_description'] === 'طلب بافو '.$payment->public_id
                && str_starts_with((string) $request['callback'], 'https://api.bafo.test/api/app/v1/billing/gateway-webhooks/paytabs?')
                && str_starts_with((string) $request['return'], 'https://api.bafo.test/api/app/v1/billing/gateway-returns/paytabs?')
                && $callback['payment'] === $payment->public_id && strlen((string) $callback['signature']) === 64
                && $return['payment'] === $payment->public_id && strlen((string) $return['signature']) === 64
                && $callback['signature'] !== $return['signature']
                && $request['paypage_lang'] === 'ar'
                && $request['paypage_ttl'] === 20
                && $request['hide_shipping'] === true
                && $request['customer_details'] === ['name' => $member->name, 'email' => $member->email, 'country' => 'SA'];
        });
    });

    it('opens the page in English for an English client', function () {
        Http::fake(['paytabs.test/payment/request' => Http::response(billingPayTabsHostedPage())]);
        Billing::actingAs(Billing::member());

        billingPayTabsCheckout(headers: ['Accept-Language' => 'en'])->assertCreated();

        Http::assertSent(fn (HttpRequest $request): bool => $request['paypage_lang'] === 'en'
            && $request['cart_description'] === __('billing.gateway.description', ['id' => $request['cart_id']], 'en'));
    });

    it('keeps the hosted page inside a shorter checkout hold', function () {
        Http::fake(['paytabs.test/payment/request' => Http::response(billingPayTabsHostedPage())]);
        app(Settings::class)->set('billing.checkout_hold_minutes', 7, null);
        Billing::actingAs(Billing::member());

        billingPayTabsCheckout()->assertCreated();

        Http::assertSent(fn (HttpRequest $request): bool => $request['paypage_ttl'] === 7);
    });

    it('fails the payment and answers 502 when PayTabs returns no payment page', function (array $body, int $status) {
        Http::fake(['paytabs.test/payment/request' => Http::response($body, $status)]);
        Billing::actingAs(Billing::member());

        billingPayTabsCheckout()->assertStatus(502)->assertJsonPath('code', 'gateway_error');

        $payment = Payment::query()->firstOrFail();
        expect($payment->status)->toBe(PaymentStatus::Failed)
            ->and($payment->subscription->status)->toBe(SubscriptionStatus::Cancelled);
    })->with([
        'no redirect url' => [['tran_ref' => 'TST1'], 200],
        'not https' => [['tran_ref' => 'TST1', 'redirect_url' => 'http://secure.paytabs.test/payment/wr/1'], 200],
        'no reference' => [['redirect_url' => 'https://secure.paytabs.test/payment/wr/1'], 200],
        'refused by PayTabs' => [['code' => 1, 'message' => 'Authentication failed. Check authentication header.', 'trace' => 'PMNT0401'], 400],
        'server error' => [['message' => 'boom'], 500],
    ]);

    it('settles only after PayTabs confirms, never from the browser return', function () {
        Event::fake([PaymentSucceeded::class]);
        Http::fake(['paytabs.test/payment/request' => Http::response(billingPayTabsHostedPage('TST2411300000777'))]);
        Billing::actingAs(Billing::member());
        $payment = Payment::query()->where('public_id', billingPayTabsCheckout()->assertCreated()->json('data.id'))->firstOrFail();

        // PayTabs posts the browser back with its own (unverified) result: a redirect, nothing settled.
        billingPayTabsPost(app(PayTabsPaymentGateway::class)->returnUrl($payment), [
            'tranRef' => 'TST2411300000777', 'respStatus' => 'A', 'respMessage' => 'Authorised', 'cartId' => $payment->public_id,
        ])->assertStatus(303);
        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);

        // verify asks PayTabs: pending, then authorised.
        Http::fake(['paytabs.test/payment/query' => Http::sequence()
            ->push(billingPayTabsTransaction($payment, status: 'P'))
            ->push(billingPayTabsTransaction($payment))]);

        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')->assertOk()->assertJsonPath('data.status', 'pending');
        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')->assertOk()->assertJsonPath('data.status', 'succeeded');

        expect($payment->refresh()->subscription->status)->toBe(SubscriptionStatus::Active);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://paytabs.test/payment/query'
            && $request->hasHeader('authorization', PAYTABS_TEST_SERVER_KEY)
            && $request['profile_id'] === 87654
            && $request['tran_ref'] === 'TST2411300000777'
            && ! isset($request['cart_id']));
    });
});

describe('the browser return', function () {
    it('sends the browser to the payment\'s web return page with a 303, for a POST or a GET', function (string $method) {
        $payment = billingPayTabsPayment(['return_url' => PAYTABS_TEST_WEB_RETURN.'?from=plans#top']);
        $url = app(PayTabsPaymentGateway::class)->returnUrl($payment);
        $parts = parse_url($url);
        $path = ($parts['path'] ?? '').'?'.($parts['query'] ?? '');

        $response = $method === 'POST'
            ? $this->post($path, ['tranRef' => 'TST1', 'respStatus' => 'D', 'signature' => 'whatever'])
            : $this->get($path);

        $response->assertStatus(303)
            ->assertHeader('Location', PAYTABS_TEST_WEB_RETURN.'?from=plans&payment='.$payment->public_id.'&gateway=paytabs#top');
        Http::assertNothingSent();
        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
    })->with(['POST', 'GET']);

    it('works without PayTabs keys (it only redirects)', function () {
        config(['bafo.billing.gateway.paytabs.server_key' => '', 'bafo.billing.gateway.paytabs.profile_id' => '']);
        $payment = billingPayTabsPayment(['return_url' => PAYTABS_TEST_WEB_RETURN]);

        billingPayTabsPost(app(PayTabsPaymentGateway::class)->returnUrl($payment))->assertStatus(303);
    });

    it('rejects an unsigned, forged or borrowed return with 400 invalid_webhook', function () {
        $payment = billingPayTabsPayment();
        $gateway = app(PayTabsPaymentGateway::class);
        parse_str((string) parse_url($gateway->callbackUrl($payment), PHP_URL_QUERY), $callback);
        $route = '/api/app/v1/billing/gateway-returns/paytabs';

        $this->post($route, ['tranRef' => 'TST1'])->assertStatus(400)->assertJsonPath('code', 'invalid_webhook');
        $this->post($route.'?'.http_build_query(['payment' => $payment->public_id, 'signature' => str_repeat('0', 64)]))
            ->assertStatus(400);
        // The callback's signature is for another purpose.
        $this->post($route.'?'.http_build_query(['payment' => $payment->public_id, 'signature' => $callback['signature']]))
            ->assertStatus(400);

        Http::assertNothingSent();
    });

    it('answers 404 for a gateway without a browser return, or an unknown gateway', function (string $gateway) {
        $this->post('/api/app/v1/billing/gateway-returns/'.$gateway)->assertNotFound();
    })->with(['fake', 'moyasar', 'paytabz']);

    it('answers 404 for the fake gateway in production instead of failing to resolve it', function () {
        $this->app['env'] = 'production';

        try {
            $this->post('/api/app/v1/billing/gateway-returns/fake')->assertNotFound();
        } finally {
            $this->app['env'] = 'testing';
        }
    });
});

describe('the transaction callback', function () {
    it('settles an authorised transaction after re-reading it from PayTabs, ignoring the body', function () {
        Event::fake([PaymentSucceeded::class]);
        $payment = billingPayTabsPayment();
        Http::fake(['paytabs.test/payment/query' => Http::response(billingPayTabsTransaction($payment))]);

        billingPayTabsJson(app(PayTabsPaymentGateway::class)->callbackUrl($payment), [
            'tran_ref' => 'TST-OTHER', 'cart_amount' => '1.00', 'payment_result' => ['response_status' => 'D'],
        ])->assertOk()->assertJsonPath('data', []);

        expect($payment->refresh()->status)->toBe(PaymentStatus::Succeeded);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        Http::assertSent(fn (HttpRequest $request): bool => $request['tran_ref'] === 'TST2411300000001');
    });

    it('is idempotent: a repeated delivery changes nothing and does not call PayTabs again', function () {
        Event::fake([PaymentSucceeded::class]);
        $payment = billingPayTabsPayment();
        Http::fake(['paytabs.test/payment/query' => Http::response(billingPayTabsTransaction($payment))]);
        $callback = app(PayTabsPaymentGateway::class)->callbackUrl($payment);

        billingPayTabsJson($callback)->assertOk();
        billingPayTabsJson($callback)->assertOk();

        expect($payment->refresh()->status)->toBe(PaymentStatus::Succeeded)
            ->and(Subscription::query()->where('payment_id', $payment->id)->where('status', SubscriptionStatus::Active->value)->count())->toBeLessThanOrEqual(1);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        Http::assertSentCount(1);
    });

    it('rejects a forged, borrowed or unsigned callback without calling PayTabs', function () {
        $payment = billingPayTabsPayment();
        $other = billingPayTabsPayment(['gateway_reference' => 'TST2411300000002']);
        $gateway = app(PayTabsPaymentGateway::class);
        parse_str((string) parse_url($gateway->callbackUrl($other), PHP_URL_QUERY), $otherCallback);
        parse_str((string) parse_url($gateway->returnUrl($payment), PHP_URL_QUERY), $ownReturn);
        $route = '/api/app/v1/billing/gateway-webhooks/paytabs';

        foreach ([
            $route,
            $route.'?'.http_build_query(['payment' => $payment->public_id, 'signature' => str_repeat('0', 64)]),
            $route.'?'.http_build_query(['payment' => $payment->public_id, 'signature' => $otherCallback['signature']]),
            // The browser return's signature cannot stand in for the callback's.
            $route.'?'.http_build_query(['payment' => $payment->public_id, 'signature' => $ownReturn['signature']]),
        ] as $url) {
            $this->postJson($url, billingPayTabsTransaction($payment))->assertStatus(400)->assertJsonPath('code', 'invalid_webhook');
        }

        Http::assertNothingSent();
        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
    });

    it('signs with APP_KEY, so a callback signed under another key is rejected', function () {
        $payment = billingPayTabsPayment();
        $callback = app(PayTabsPaymentGateway::class)->callbackUrl($payment);
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

        billingPayTabsJson($callback)->assertStatus(400)->assertJsonPath('code', 'invalid_webhook');
        Http::assertNothingSent();
    });

    it('acknowledges an authentic callback for a payment of another gateway without acting on it', function () {
        $payment = Payment::factory()->create(['gateway' => 'moyasar', 'gateway_reference' => 'inv_1']);

        billingPayTabsJson(app(PayTabsPaymentGateway::class)->callbackUrl($payment))->assertOk();

        Http::assertNothingSent();
        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
    });
});

describe('what PayTabs reports', function () {
    it('maps the response status', function (string $status, PaymentStatus $expected) {
        $payment = billingPayTabsPayment();
        Http::fake([
            'paytabs.test/payment/query' => fn (HttpRequest $request) => isset($request['cart_id'])
                ? Http::response([billingPayTabsTransaction($payment, status: $status)])
                : Http::response(billingPayTabsTransaction($payment, status: $status)),
        ]);
        Billing::actingAs(Billing::member($payment->organization));

        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')
            ->assertOk()
            ->assertJsonPath('data.status', $expected->value);
    })->with([
        'authorised' => ['A', PaymentStatus::Succeeded],
        'on hold' => ['H', PaymentStatus::Pending],
        'pending' => ['P', PaymentStatus::Pending],
        'declined' => ['D', PaymentStatus::Failed],
        'error' => ['E', PaymentStatus::Failed],
        'expired' => ['X', PaymentStatus::Failed],
        'voided' => ['V', PaymentStatus::Failed],
        'lower case' => ['a', PaymentStatus::Succeeded],
        'unknown' => ['Z', PaymentStatus::Pending],
    ]);

    it('records why PayTabs failed the payment', function () {
        $payment = billingPayTabsPayment();
        Http::fake([
            'paytabs.test/payment/query' => fn (HttpRequest $request) => isset($request['cart_id'])
                ? Http::response([billingPayTabsTransaction($payment, status: 'D')])
                : Http::response(billingPayTabsTransaction($payment, status: 'D')),
        ]);
        Billing::actingAs(Billing::member($payment->organization));

        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')->assertOk();

        expect($payment->refresh()->failure_code)->toBe('declined');
    });

    it('keeps a transaction without a result, or one PayTabs has not created yet, pending until the hold ends', function (array|string $answer, int $status) {
        $payment = billingPayTabsPayment();
        Http::fake(['paytabs.test/payment/query' => Http::response($answer, $status)]);
        Billing::actingAs(Billing::member($payment->organization));

        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')->assertOk()->assertJsonPath('data.status', 'pending');

        $this->travel(31)->minutes();
        $this->artisan('billing:reconcile-payments')->assertSuccessful();

        expect($payment->refresh()->status)->toBe(PaymentStatus::Expired)
            ->and($payment->failure_code)->toBe('expired');
    })->with([
        'no payment result' => [['tran_ref' => 'TST2411300000001', 'tran_type' => 'Sale'], 200],
        'not found (400)' => [['code' => 4, 'message' => 'Transaction not found', 'trace' => 'PMNT0402'], 400],
        'not found (404)' => ['', 404],
    ]);

    it('settles with the amount PayTabs took, the cart amount when it leaves the total out', function (array $overrides, ?array $remove) {
        $payment = billingPayTabsPayment();
        $transaction = billingPayTabsTransaction($payment, $overrides);
        foreach ($remove ?? [] as $key) {
            unset($transaction[$key]);
        }
        Http::fake(['paytabs.test/payment/query' => Http::response($transaction)]);

        billingPayTabsJson(app(PayTabsPaymentGateway::class)->callbackUrl($payment))->assertOk();

        expect($payment->refresh()->status)->toBe(PaymentStatus::Succeeded);
    })->with([
        'total with two decimals' => [[], null],
        'no total' => [[], ['tran_total', 'tran_currency']],
    ]);

    it('rejects an authorised amount or currency that does not match and flags the payment for review', function (array $overrides) {
        Event::fake([PaymentSucceeded::class]);
        $payment = billingPayTabsPayment();
        Http::fake(['paytabs.test/payment/query' => Http::response(billingPayTabsTransaction($payment, $overrides))]);

        billingPayTabsJson(app(PayTabsPaymentGateway::class)->callbackUrl($payment))->assertOk();

        $payment->refresh();
        expect($payment->status)->toBe(PaymentStatus::Failed)
            ->and($payment->failure_code)->toBe('amount_mismatch')
            ->and($payment->metadata['needs_manual_review'] ?? null)->toBeTrue()
            ->and($payment->subscription?->status)->not->toBe(SubscriptionStatus::Active);
        Event::assertNotDispatched(PaymentSucceeded::class);
    })->with([
        'less' => [['tran_total' => '1724.99']],
        'more' => [['tran_total' => '1726.00']],
        'currency' => [['tran_currency' => 'USD']],
    ]);

    it('refuses a transaction that is not the payment\'s, or not a sale', function (array $overrides, string $reason) {
        $payment = billingPayTabsPayment();
        Http::fake(['paytabs.test/payment/query' => Http::response(billingPayTabsTransaction($payment, $overrides))]);
        Billing::actingAs(Billing::member($payment->organization));

        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')
            ->assertStatus(502)
            ->assertJsonPath('code', 'gateway_error')
            ->assertJsonPath('details.reason', $reason);

        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
    })->with([
        'another transaction' => [['tran_ref' => 'TST2411300009999'], 'reference_mismatch'],
        'another cart' => [['cart_id' => '01hzzzzzzzzzzzzzzzzzzzzzzz'], 'reference_mismatch'],
        'an authorisation' => [['tran_type' => 'Auth'], 'unexpected_transaction_type'],
        'no amount' => [['tran_total' => 'n/a'], 'invalid_response'],
    ]);

    it('settles a declined payment whose cart holds another authorised sale', function () {
        Event::fake([PaymentSucceeded::class]);
        Log::spy();
        $payment = billingPayTabsPayment();
        Http::fake([
            'paytabs.test/payment/query' => fn (HttpRequest $request) => isset($request['cart_id'])
                ? Http::response([
                    billingPayTabsTransaction($payment, status: 'D'),
                    billingPayTabsTransaction($payment, ['tran_ref' => 'TST2411300000003', 'tran_type' => 'Auth']),
                    billingPayTabsTransaction($payment, ['tran_ref' => 'TST2411300000004', 'cart_id' => 'another-cart']),
                    billingPayTabsTransaction($payment, ['tran_ref' => 'TST2411300000002']),
                ])
                : Http::response(billingPayTabsTransaction($payment, status: 'D')),
        ]);

        billingPayTabsJson(app(PayTabsPaymentGateway::class)->callbackUrl($payment))->assertOk();

        expect($payment->refresh()->status)->toBe(PaymentStatus::Succeeded);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        Http::assertSent(fn (HttpRequest $request): bool => ($request->data()['cart_id'] ?? null) === $payment->public_id && ! isset($request['tran_ref']));
        Log::shouldHaveReceived('notice')->withArgs(fn (string $message, array $context): bool => $context['authorised_reference'] === 'TST2411300000002')->once();
    });

    it('fails a declined payment when the cart query has nothing better or cannot answer', function (mixed $cartAnswer, int $cartStatus) {
        $payment = billingPayTabsPayment();
        $cartAnswer = $cartAnswer === 'the declined one' ? [billingPayTabsTransaction($payment, status: 'D')] : $cartAnswer;
        Http::fake([
            'paytabs.test/payment/query' => fn (HttpRequest $request) => isset($request['cart_id'])
                ? Http::response($cartAnswer, $cartStatus)
                : Http::response(billingPayTabsTransaction($payment, status: 'D')),
        ]);

        billingPayTabsJson(app(PayTabsPaymentGateway::class)->callbackUrl($payment))->assertOk();

        expect($payment->refresh()->status)->toBe(PaymentStatus::Failed);
    })->with([
        'only the declined one' => ['the declined one', 200],
        'empty' => [[], 200],
        'no transactions (400)' => [['code' => 4, 'message' => 'No transactions'], 400],
        'not a list' => [['tran_ref' => 'x'], 200],
    ]);

    it('keeps a declined payment pending when the cart query cannot answer, so it is asked again', function (int $cartStatus) {
        $payment = billingPayTabsPayment();
        Http::fake([
            'paytabs.test/payment/query' => fn (HttpRequest $request) => isset($request['cart_id'])
                ? Http::response(['code' => 5, 'message' => 'Too many requests, try again later.'], $cartStatus)
                : Http::response(billingPayTabsTransaction($payment, status: 'D')),
        ]);

        billingPayTabsJson(app(PayTabsPaymentGateway::class)->callbackUrl($payment))
            ->assertStatus(502)
            ->assertJsonPath('code', 'gateway_error');

        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending)
            ->and($payment->subscription?->status)->not->toBe(SubscriptionStatus::Cancelled);
    })->with(['rate limited' => [429], 'server error' => [503]]);

    it('flags a payment for review when it expires while PayTabs holds the transaction for anti-fraud review', function () {
        Log::spy();
        $payment = billingPayTabsPayment();
        // Held at the hold's end; accepted later in the PayTabs dashboard.
        Http::fake(['paytabs.test/payment/query' => Http::sequence()
            ->push(billingPayTabsTransaction($payment, status: 'H'))
            ->push(billingPayTabsTransaction($payment))]);

        $this->travel(31)->minutes();
        $this->artisan('billing:reconcile-payments')->assertSuccessful();

        $payment->refresh();
        expect($payment->status)->toBe(PaymentStatus::Expired)
            ->and($payment->metadata['needs_manual_review'] ?? null)->toBeTrue()
            ->and($payment->metadata['gateway_on_hold'] ?? null)->toBeTrue();
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'holds an authorised transaction')
            && $context['payment_id'] === $payment->public_id)->once();

        // Then Reconcile now (or the callback) applies the money as a late confirmation.
        billingPayTabsJson(app(PayTabsPaymentGateway::class)->callbackUrl($payment))->assertOk();

        expect($payment->refresh()->status)->toBe(PaymentStatus::Succeeded)
            ->and($payment->metadata['needs_manual_review'] ?? null)->toBeTrue();
    });

    it('expires a payment PayTabs never held without flagging it', function () {
        $payment = billingPayTabsPayment();
        Http::fake(['paytabs.test/payment/query' => Http::response(billingPayTabsTransaction($payment, status: 'P'))]);

        $this->travel(31)->minutes();
        $this->artisan('billing:reconcile-payments')->assertSuccessful();

        $payment->refresh();
        expect($payment->status)->toBe(PaymentStatus::Expired)
            ->and($payment->metadata['needs_manual_review'] ?? null)->toBeNull();
    });

    it('answers 502 gateway_error when PayTabs fails or refuses the keys', function (int $status) {
        Http::fake(['paytabs.test/*' => Http::response(['code' => 1, 'message' => 'Authentication failed.'], $status)]);
        $payment = billingPayTabsPayment();
        Billing::actingAs(Billing::member($payment->organization));

        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')
            ->assertStatus(502)
            ->assertJsonPath('code', 'gateway_error')
            ->assertJsonPath('details.reason', 'http_'.$status);

        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
    })->with([401, 403, 429, 500]);
});

describe('without PayTabs keys', function () {
    it('answers the subscription checkout with 503 payments_unavailable and stores nothing', function (array $config) {
        config($config);
        Billing::actingAs(Billing::member());

        billingPayTabsCheckout()->assertStatus(503)->assertJsonPath('code', 'payments_unavailable');

        Http::assertNothingSent();
        expect(Payment::query()->count())->toBe(0);
    })->with([
        'no server key' => [['bafo.billing.gateway.paytabs.server_key' => '']],
        'no profile id' => [['bafo.billing.gateway.paytabs.profile_id' => '']],
        'a profile id that is not a number' => [['bafo.billing.gateway.paytabs.profile_id' => 'abc']],
        'a plain http endpoint' => [['bafo.billing.gateway.paytabs.base_url' => 'http://paytabs.test']],
    ]);

    it('answers verify and an authentic callback with 503 payments_unavailable', function () {
        config(['bafo.billing.gateway.paytabs.server_key' => '']);
        $payment = billingPayTabsPayment();
        Billing::actingAs(Billing::member($payment->organization));

        $this->postJson('/api/app/v1/billing/payments/'.$payment->public_id.'/verify')->assertStatus(503)->assertJsonPath('code', 'payments_unavailable');
        billingPayTabsJson(app(PayTabsPaymentGateway::class)->callbackUrl($payment))->assertStatus(503)->assertJsonPath('code', 'payments_unavailable');

        Http::assertNothingSent();
        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
    });
});

describe('a PayTabs test profile in production', function () {
    beforeEach(fn () => $this->app['env'] = 'production');

    afterEach(fn () => $this->app['env'] = 'testing');

    it('refuses its checkout with 503 and logs the misconfiguration as critical', function () {
        Log::spy();
        Http::fake(['paytabs.test/payment/request' => Http::response(billingPayTabsHostedPage('TST2411300000123'))]);
        Billing::actingAs(Billing::member());

        billingPayTabsCheckout()->assertStatus(503)->assertJsonPath('code', 'payments_unavailable');

        $payment = Payment::query()->firstOrFail();
        expect($payment->status)->toBe(PaymentStatus::Failed)
            ->and($payment->redirect_url)->toBeNull();
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message): bool => str_contains($message, 'test profile'))->atLeast()->once();
    });

    it('never settles a test transaction, even one PayTabs authorised', function () {
        Log::spy();
        $payment = billingPayTabsPayment();
        Http::fake(['paytabs.test/payment/query' => Http::response(billingPayTabsTransaction($payment))]);

        billingPayTabsJson(app(PayTabsPaymentGateway::class)->callbackUrl($payment))->assertOk();

        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);
        Log::shouldHaveReceived('critical')->atLeast()->once();
    });

    it('takes payments with a live profile, or with a test profile when PAYTABS_ALLOW_TEST_MODE is set', function (string $reference, bool $allowTest) {
        config(['bafo.billing.gateway.paytabs.allow_test_mode' => $allowTest]);
        Http::fake(['paytabs.test/payment/request' => Http::response(billingPayTabsHostedPage($reference))]);
        Billing::actingAs(Billing::member());

        $payment = Payment::query()->where('public_id', billingPayTabsCheckout()->assertCreated()->json('data.id'))->firstOrFail();
        Http::fake(['paytabs.test/payment/query' => Http::response(billingPayTabsTransaction($payment))]);

        billingPayTabsJson(app(PayTabsPaymentGateway::class)->callbackUrl($payment))->assertOk();

        expect($payment->refresh()->status)->toBe(PaymentStatus::Succeeded);
    })->with([
        'live profile' => ['SFT2411300000123', false],
        'test profile allowed for an end-to-end test' => ['TST2411300000123', true],
    ]);
});

describe('amounts', function () {
    it('formats minor units as PayTabs decimals', function (int $minor, string $expected) {
        expect(PayTabsPaymentGateway::majorAmount($minor))->toBe($expected);
    })->with([
        [172_500, '1725.00'],
        [1, '0.01'],
        [10, '0.10'],
        [99_999, '999.99'],
        [0, '0.00'],
    ]);

    it('reads PayTabs decimals as minor units, refusing anything else', function (mixed $amount, ?int $expected) {
        expect(PayTabsPaymentGateway::minorAmount($amount))->toBe($expected);
    })->with([
        ['1725.00', 172_500],
        ['1725', 172_500],
        ['1725.5', 172_550],
        ['1725.000', 172_500],
        [' 0.01 ', 1],
        [1725, 172_500],
        ['1725.001', null],
        ['-1.00', null],
        ['1,725.00', null],
        ['1e3', null],
        ['', null],
        [null, null],
        [17.25, null],
        [-5, null],
    ]);
});
