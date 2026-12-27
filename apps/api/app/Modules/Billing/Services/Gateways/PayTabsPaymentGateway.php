<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Gateways;

use App\Modules\Billing\Contracts\PaymentGateway;
use App\Modules\Billing\Contracts\RedirectsBrowserReturn;
use App\Modules\Billing\Data\CheckoutSession;
use App\Modules\Billing\Data\GatewayPaymentState;
use App\Modules\Billing\Data\GatewayWebhook;
use App\Modules\Billing\Models\Payment;
use App\Support\Exceptions\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The `paytabs` gateway (ARCHITECTURE §13.6): PayTabs Hosted Payment Page through the PT2 REST
 * API. It is configured by `bafo.billing.gateway.paytabs.*`, from env PAYTABS_PROFILE_ID,
 * PAYTABS_SERVER_KEY and PAYTABS_BASE_URL (the region endpoint, https://secure.paytabs.sa for
 * Saudi Arabia). The repo carries no keys. Without the profile id and server key the driver is
 * not `available()`, and every call answers 503 `payments_unavailable`.
 *
 *   createCheckout  POST {base_url}/payment/request
 *                   Auth: `authorization: {server key}`.
 *                   Sends a sale/ecom transaction: cart_id = the payment's public id,
 *                   cart_amount in SAR with 2 decimals, the payer's name and e-mail prefilled.
 *                   It returns {tran_ref, redirect_url}.
 *                   `callback` is this API's webhook route, signed for the payment.
 *                   `return` is this API's return route, signed for the payment: PayTabs sends
 *                   the browser back with a form POST, which a web page cannot take, so that
 *                   route answers 303 to the web return page (`return_url` + `payment=`, then
 *                   `gateway=paytabs`).
 *                   `paypage_ttl` keeps the hosted page inside the checkout hold (at most PayTabs'
 *                   20-minute default).
 *   fetch           POST {base_url}/payment/query {profile_id, tran_ref}
 *                   The transaction must be ours (same tran_ref, same cart_id) and a sale.
 *                   `payment_result.response_status`: A (authorised) → paid, with tran_total and
 *                   tran_currency (cart_amount and cart_currency when absent);
 *                   D, E, X, V (declined, error, expired, voided) → failed, unless the cart
 *                   (query by cart_id) holds another authorised sale, which is then paid;
 *                   H (held by PayTabs' anti-fraud review) → pending on hold: when the checkout
 *                   hold ends first, the payment expires flagged `needs_manual_review`;
 *                   anything else → pending.
 *                   An answer with no result, or a 400/404 for a transaction PayTabs has not
 *                   created yet (the payer never opened or submitted the page), is pending, so
 *                   the checkout hold expires it. Other HTTP errors are 502 gateway_error.
 *   parseWebhook    The transaction's `callback` (server to server):
 *                   `?payment={public_id}&signature={hmac}`. The body is ignored, and the payment
 *                   is then re-read with fetch(), never trusted from the request
 *                   (GatewayWebhookController → ReconcilePayment).
 *                   No dashboard IPN URL needs configuring: every transaction carries its own
 *                   callback.
 *
 * PayTabs has no test key prefix: a test profile's transactions have `TST…` references and are
 * paid with PayTabs' published test cards. In production such a transaction is refused (checkout
 * 503, never settled) and logged as critical, unless PAYTABS_ALLOW_TEST_MODE=true (an end-to-end
 * test on the real stack, switched off again before launch).
 */
final class PayTabsPaymentGateway implements PaymentGateway, RedirectsBrowserReturn
{
    public const string NAME = 'paytabs';

    /**
     * `payment_result.response_status` values that end the transaction without money we can keep:
     * declined, error, expired, voided.
     */
    private const array FAILED_STATUSES = ['D' => 'declined', 'E' => 'error', 'X' => 'expired', 'V' => 'voided'];

    private const string TEST_REFERENCE_PREFIX = 'TST';

    /** PayTabs' default hosted-page lifetime, also the longest we ask for (minutes). */
    private const int MAX_PAYPAGE_TTL_MINUTES = 20;

    /** PayTabs refuses `return` and `callback` URLs longer than this. */
    private const int MAX_URL_LENGTH = 255;

    public function available(): bool
    {
        return $this->profileId() !== null
            && $this->config('server_key') !== ''
            && str_starts_with($this->config('base_url'), 'https://');
    }

    public function createCheckout(Payment $payment, string $returnUrl): CheckoutSession
    {
        $callback = $this->callbackUrl($payment);
        $return = $this->returnUrl($payment);

        if (strlen($callback) > self::MAX_URL_LENGTH || strlen($return) > self::MAX_URL_LENGTH) {
            Log::error('PayTabs return or callback URL is longer than PayTabs accepts; check APP_URL.', [
                'payment_id' => $payment->public_id,
            ]);

            throw $this->gatewayError('url_too_long');
        }

        $response = $this->send('/payment/request', [
            'profile_id' => $this->profileId(),
            'tran_type' => 'sale',
            'tran_class' => 'ecom',
            'cart_id' => $payment->public_id,
            'cart_description' => $this->description($payment),
            'cart_currency' => $payment->currency,
            'cart_amount' => self::majorAmount($payment->total_minor),
            'callback' => $callback,
            'return' => $return,
            'paypage_lang' => app()->getLocale() === 'en' ? 'en' : 'ar',
            'paypage_ttl' => $this->paypageTtl($payment),
            'hide_shipping' => true,
            ...$this->customerDetails($payment),
        ]);

        $reference = $response->json('tran_ref');
        $url = $response->json('redirect_url');

        if (! is_string($reference) || $reference === '' || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            Log::warning('PayTabs returned an invalid payment page.', [
                'payment_id' => $payment->public_id,
                'code' => $response->json('code'),
                'message' => $response->json('message'),
            ]);

            throw $this->gatewayError('invalid_response');
        }

        if ($this->refusedTestReference($reference)) {
            throw PaymentGatewayManager::unavailable();
        }

        return new CheckoutSession($reference, $url);
    }

    public function fetch(Payment $payment): GatewayPaymentState
    {
        $reference = (string) $payment->gateway_reference;

        if ($reference === '') {
            return GatewayPaymentState::pending();
        }

        $response = $this->send('/payment/query', [
            'profile_id' => $this->profileId(),
            'tran_ref' => $reference,
        ], notYetCreatedIsPending: true);

        if ($response === null) {
            return GatewayPaymentState::pending();
        }

        $this->ensureSameTransaction($payment, $reference, $response);

        $status = $response->json('payment_result.response_status');
        $status = is_string($status) ? strtoupper(trim($status)) : '';

        if ($status === 'A') {
            return $this->paidState($payment, $reference, $response->json());
        }

        if (array_key_exists($status, self::FAILED_STATUSES)) {
            $authorised = $this->authorisedTransactionOfCart($payment, $reference);

            return $authorised !== null
                ? $this->paidState($payment, (string) $authorised['tran_ref'], $authorised)
                : GatewayPaymentState::failed(self::FAILED_STATUSES[$status]);
        }

        if ($status === 'H') {
            // Authorised, held by PayTabs' anti-fraud review: accepted or rejected in the PayTabs
            // dashboard. If the checkout hold ends first, the payment expires flagged for review.
            Log::warning('PayTabs holds the transaction for anti-fraud review; accept or reject it in the PayTabs dashboard.', [
                'payment_id' => $payment->public_id,
                'gateway_reference' => $reference,
            ]);

            return GatewayPaymentState::pending(onHold: true);
        }

        return GatewayPaymentState::pending();
    }

    /**
     * Before a payment is failed: another authorised sale for the same cart (the payment's public
     * id), e.g. a second attempt PayTabs made under a new reference. Money taken for the payment is
     * then settled rather than ignored. Null when PayTabs reports none. When PayTabs cannot be asked
     * (429, 5xx, connection) the error propagates (502): the payment is not failed unchecked, and
     * the reconciler or the gateway's retry asks again.
     *
     * @return array<string, mixed>|null
     */
    private function authorisedTransactionOfCart(Payment $payment, string $reference): ?array
    {
        $response = $this->send('/payment/query', [
            'profile_id' => $this->profileId(),
            'cart_id' => $payment->public_id,
        ], notYetCreatedIsPending: true);

        $transactions = $response?->json();

        if (! is_array($transactions) || ! array_is_list($transactions)) {
            return null;
        }

        foreach ($transactions as $transaction) {
            if (! is_array($transaction)
                || ($transaction['cart_id'] ?? null) !== $payment->public_id
                || ! is_string($transaction['tran_ref'] ?? null) || $transaction['tran_ref'] === '' || $transaction['tran_ref'] === $reference
                || strtoupper((string) data_get($transaction, 'payment_result.response_status')) !== 'A'
                || strtolower((string) ($transaction['tran_type'] ?? 'sale')) !== 'sale') {
                continue;
            }

            Log::notice('PayTabs authorised another transaction of the payment\'s cart; it is settled with that one.', [
                'payment_id' => $payment->public_id,
                'gateway_reference' => $reference,
                'authorised_reference' => $transaction['tran_ref'],
            ]);

            return $transaction;
        }

        return null;
    }

    /**
     * Only the transaction's own `callback` is accepted: authenticity comes first, so a call that
     * cannot be authenticated is always null (400) and learns nothing, even without keys. An
     * authentic call while the keys are missing then fails in fetch() with 503
     * payments_unavailable, and PayTabs retries it later.
     */
    public function parseWebhook(Request $request): ?GatewayWebhook
    {
        $payment = $this->signedPayment($request, 'callback');

        if ($payment === false) {
            return null;
        }

        $reference = $payment?->gateway_reference;

        return is_string($reference) && $reference !== '' ? new GatewayWebhook($reference) : GatewayWebhook::none();
    }

    /**
     * The payer's browser, back from the hosted page with PayTabs' form POST: the web return page
     * of the payment it was signed for. The posted fields are ignored (the return page polls the
     * payment and calls `verify`, which re-reads it from PayTabs).
     */
    public function browserReturnTarget(Request $request): ?string
    {
        $payment = $this->signedPayment($request, 'return');

        if (! $payment instanceof Payment) {
            return null;
        }

        return PaymentReturnUrl::for($payment, trailing: ['gateway' => self::NAME]);
    }

    /**
     * The transaction's `callback`: this API's webhook route (always APP_URL) with the payment's
     * public id and an HMAC of it under APP_KEY, so the URL carries the proof.
     */
    public function callbackUrl(Payment $payment): string
    {
        return $this->signedUrl('app.v1.billing.gateway-webhooks', $payment, 'callback');
    }

    /**
     * The transaction's `return`: this API's return route, signed like the callback (another
     * purpose, so one cannot stand in for the other).
     */
    public function returnUrl(Payment $payment): string
    {
        return $this->signedUrl('app.v1.billing.gateway-returns', $payment, 'return');
    }

    /**
     * Minor units (halalas) as the decimal string PayTabs expects: 172500 → "1725.00".
     */
    public static function majorAmount(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * A PayTabs decimal amount in minor units, or null when it is not a plain non-negative
     * decimal with at most two significant decimals ("1725", "1725.5", "1725.00", "1725.000").
     */
    public static function minorAmount(mixed $amount): ?int
    {
        if (is_int($amount)) {
            return $amount >= 0 ? $amount * 100 : null;
        }

        if (! is_string($amount) || preg_match('/^(\d{1,12})(?:\.(\d{1,6}))?$/', trim($amount), $parts) !== 1) {
            return null;
        }

        $decimals = rtrim($parts[2] ?? '', '0');

        if (strlen($decimals) > 2) {
            return null;
        }

        return (int) $parts[1] * 100 + (int) str_pad($decimals, 2, '0');
    }

    /**
     * @param  mixed  $transaction  the authorised transaction as PayTabs returned it
     */
    private function paidState(Payment $payment, string $reference, mixed $transaction): GatewayPaymentState
    {
        if ($this->refusedTestReference($reference)) {
            // Never settle a test-profile transaction in production; the payment stays pending
            // and expires with its hold.
            return GatewayPaymentState::pending();
        }

        $transaction = is_array($transaction) ? $transaction : [];
        $type = $transaction['tran_type'] ?? null;

        if (is_string($type) && strtolower($type) !== 'sale') {
            Log::error('PayTabs transaction is not a sale.', ['payment_id' => $payment->public_id, 'tran_type' => $type]);

            throw $this->gatewayError('unexpected_transaction_type');
        }

        // What was taken from the payer; the cart's own amount when PayTabs leaves it out.
        [$amount, $currency] = isset($transaction['tran_total'], $transaction['tran_currency'])
            ? [$transaction['tran_total'], $transaction['tran_currency']]
            : [$transaction['cart_amount'] ?? null, $transaction['cart_currency'] ?? null];
        $minor = self::minorAmount($amount);

        if ($minor === null || ! is_string($currency) || $currency === '') {
            Log::warning('PayTabs returned an authorised transaction without an amount or currency.', ['payment_id' => $payment->public_id]);

            throw $this->gatewayError('invalid_response');
        }

        // HandleGatewayResult compares both with the payment before anything is fulfilled.
        return GatewayPaymentState::paid($minor, strtoupper($currency));
    }

    private function ensureSameTransaction(Payment $payment, string $reference, Response $response): void
    {
        $tranRef = $response->json('tran_ref');
        $cartId = $response->json('cart_id');

        if ((is_string($tranRef) && $tranRef !== $reference) || (is_string($cartId) && $cartId !== $payment->public_id)) {
            Log::error('PayTabs transaction does not belong to the payment.', [
                'payment_id' => $payment->public_id,
                'gateway_reference' => $reference,
            ]);

            throw $this->gatewayError('reference_mismatch');
        }
    }

    /**
     * The payment the request is signed for: the Payment, null when the signature is valid but
     * the payment is not a PayTabs payment of ours, false when it cannot be authenticated.
     */
    private function signedPayment(Request $request, string $purpose): Payment|false|null
    {
        $paymentId = $request->query('payment');
        $signature = $request->query('signature');

        if (! is_string($paymentId) || $paymentId === '' || ! is_string($signature)
            || ! hash_equals($this->signature($purpose, $paymentId), $signature)) {
            return false;
        }

        return Payment::query()
            ->wherePublicId(strtolower($paymentId))
            ->where('gateway', self::NAME)
            ->first();
    }

    private function signedUrl(string $route, Payment $payment, string $purpose): string
    {
        $path = route($route, ['gateway' => self::NAME], false);

        return rtrim((string) config('app.url'), '/').$path.'?'.http_build_query([
            'payment' => $payment->public_id,
            'signature' => $this->signature($purpose, $payment->public_id),
        ]);
    }

    private function signature(string $purpose, string $paymentId): string
    {
        $key = (string) config('app.key');

        if ($key === '') {
            throw PaymentGatewayManager::unavailable();
        }

        return hash_hmac('sha256', self::NAME.'-'.$purpose.'|'.strtolower($paymentId), $key);
    }

    /**
     * Whether this is a test-profile transaction that production refuses (see the class comment).
     */
    private function refusedTestReference(string $reference): bool
    {
        if (! str_starts_with(strtoupper($reference), self::TEST_REFERENCE_PREFIX) || ! app()->isProduction()
            || (bool) config('bafo.billing.gateway.paytabs.allow_test_mode', false)) {
            return false;
        }

        // Test transactions accept PayTabs' published test cards: anyone could "pay" with one.
        Log::critical('PayTabs test profile in production; its payments are refused. Set the live profile and server key, or PAYTABS_ALLOW_TEST_MODE=true for an end-to-end test.', [
            'gateway_reference' => $reference,
        ]);

        return true;
    }

    /**
     * The hosted page's lifetime in minutes: what is left of the checkout hold, at least 1 and at
     * most PayTabs' 20-minute default.
     */
    private function paypageTtl(Payment $payment): int
    {
        $seconds = CarbonImmutable::now()->diffInSeconds($payment->expires_at, false);

        return max(1, min(self::MAX_PAYPAGE_TTL_MINUTES, (int) ceil($seconds / 60)));
    }

    /**
     * The payer's name and e-mail prefilled on the hosted page. PayTabs asks the payer for any
     * billing detail missing here, unless the profile's Digital Product Mode is on (then name and
     * e-mail are all it needs: AWS_DEPLOY.md, PayTabs).
     *
     * @return array{customer_details?: array<string, string>}
     */
    private function customerDetails(Payment $payment): array
    {
        $payer = $payment->createdBy;

        if ($payer === null) {
            return [];
        }

        $details = array_filter([
            'name' => trim($payer->name),
            'email' => trim($payer->email),
            'country' => 'SA',
        ], static fn (string $value): bool => $value !== '');

        return ['customer_details' => $details];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  bool  $notYetCreatedIsPending  a 400 or 404 (a transaction PayTabs has not created
     *                                        yet) answers null instead of throwing
     */
    private function send(string $path, array $body, bool $notYetCreatedIsPending = false): ?Response
    {
        if (! $this->available()) {
            throw PaymentGatewayManager::unavailable();
        }

        $timeout = config('bafo.billing.gateway.paytabs.timeout_seconds', 15);

        try {
            $response = Http::baseUrl(rtrim($this->config('base_url'), '/'))
                ->withHeaders(['authorization' => $this->config('server_key')])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(is_numeric($timeout) ? (int) $timeout : 15)
                ->post($path, $body);
        } catch (ConnectionException $e) {
            Log::warning('PayTabs connection failed.', ['error' => $e->getMessage()]);

            throw $this->gatewayError('connection_failed', $e);
        }

        if ($response->successful()) {
            return $response;
        }

        $context = [
            'path' => $path,
            'status' => $response->status(),
            'code' => $response->json('code'),
            'message' => $response->json('message'),
        ];

        if ($notYetCreatedIsPending && in_array($response->status(), [400, 404], true)) {
            Log::info('PayTabs has no result for the transaction yet; the payment stays pending.', $context);

            return null;
        }

        Log::warning('PayTabs request failed.', $context);

        throw $this->gatewayError('http_'.$response->status());
    }

    private function description(Payment $payment): string
    {
        $label = __('billing.gateway.description', ['id' => $payment->public_id]);

        return mb_substr(is_string($label) ? $label : 'BAFO '.$payment->public_id, 0, 128);
    }

    private function profileId(): ?int
    {
        $value = $this->config('profile_id');

        return ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function config(string $key): string
    {
        $value = config('bafo.billing.gateway.paytabs.'.$key, '');

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function gatewayError(string $reason, ?Throwable $previous = null): ApiException
    {
        return new ApiException('gateway_error', 'billing.errors.gateway_error', 502, previous: $previous, details: ['reason' => $reason]);
    }
}
