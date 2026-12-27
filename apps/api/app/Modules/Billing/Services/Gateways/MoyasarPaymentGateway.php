<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Gateways;

use App\Modules\Billing\Contracts\PaymentGateway;
use App\Modules\Billing\Data\CheckoutSession;
use App\Modules\Billing\Data\GatewayPaymentState;
use App\Modules\Billing\Data\GatewayWebhook;
use App\Modules\Billing\Models\Payment;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The `moyasar` gateway (ARCHITECTURE §13.6): hosted invoices through the Moyasar REST API.
 * Configured by `bafo.billing.gateway.moyasar.*` (env MOYASAR_SECRET_KEY, MOYASAR_WEBHOOK_SECRET,
 * MOYASAR_BASE_URL); the repo carries no keys, so without the secret key the driver is not
 * `available()` and every call is 503 `payments_unavailable`. In production a test secret key
 * (`sk_test_…`, whose hosted pages accept Moyasar's published test cards) is refused the same way
 * and logged as critical, unless MOYASAR_ALLOW_TEST_KEYS=true (a production-like staging stack).
 *
 *   createCheckout  POST {base_url}/v1/invoices (Basic auth: secret key) → {id, url}
 *                   amount/currency/description, metadata {payment_id, purpose},
 *                   success_url and back_url = the web return page (`return_url` + `payment=`,
 *                   then `gateway=moyasar` last, so a query Moyasar appends with a second `?`
 *                   lands in that parameter and never in `payment`),
 *                   callback_url = this API's webhook route, signed for the payment (APP_URL),
 *                   expired_at = the payment's checkout hold (`expires_at`).
 *   fetch           GET  {base_url}/v1/invoices/{id}. The invoice must be ours (same id, same
 *                   `metadata.payment_id`). paid → paid with the invoice amount and currency
 *                   (HandleGatewayResult checks both); expired|canceled|voided|refunded → failed;
 *                   anything else → pending: initiated, on_hold (an attempt in progress) and
 *                   failed (a declined attempt: the hosted invoice stays payable until
 *                   `expired_at`, so the payer may still pay it; the checkout hold or Moyasar's
 *                   `expired` ends it, and ReconcilePayment then expires the payment).
 *   parseWebhook    Two authenticated calls reach `POST /billing/gateway-webhooks/moyasar`:
 *                   - the invoice's callback_url: `?payment={public_id}&signature={hmac}`, the
 *                     body is ignored;
 *                   - a dashboard webhook: `secret_token` in the JSON body must equal
 *                     MOYASAR_WEBHOOK_SECRET; the invoice is `data.invoice_id`. The
 *                     `webhook_verification` event is acknowledged and its code logged for ops.
 *                   Either way the payment is then re-read with fetch(), never trusted from the
 *                   request (GatewayWebhookController → ReconcilePayment).
 */
final class MoyasarPaymentGateway implements PaymentGateway
{
    public const string NAME = 'moyasar';

    /**
     * Invoice statuses that end the checkout without a payment we can keep. Not `failed`: that is
     * a declined attempt on an invoice the payer can still pay (see the class comment).
     */
    private const array FAILED_STATUSES = ['expired', 'canceled', 'cancelled', 'voided', 'refunded'];

    private const string TEST_KEY_PREFIX = 'sk_test_';

    public function available(): bool
    {
        $secretKey = $this->config('secret_key');

        if ($secretKey === '' || $this->config('base_url') === '') {
            return false;
        }

        if (str_starts_with($secretKey, self::TEST_KEY_PREFIX) && app()->isProduction()
            && ! (bool) config('bafo.billing.gateway.moyasar.allow_test_keys', false)) {
            // Test invoices accept Moyasar's published test cards: anyone could "pay" with one.
            Log::critical('Moyasar test secret key configured in production; payments are refused. Set the live key (sk_live_…), or MOYASAR_ALLOW_TEST_KEYS=true on a staging stack.');

            return false;
        }

        return true;
    }

    public function createCheckout(Payment $payment, string $returnUrl): CheckoutSession
    {
        $browserReturn = PaymentReturnUrl::for($payment, $returnUrl, ['gateway' => self::NAME]);

        $response = $this->send(fn (PendingRequest $http): Response => $http->post('/v1/invoices', [
            'amount' => $payment->total_minor,
            'currency' => $payment->currency,
            'description' => $this->description($payment),
            'success_url' => $browserReturn,
            'back_url' => $browserReturn,
            'callback_url' => $this->callbackUrl($payment),
            'expired_at' => $payment->expires_at->utc()->toIso8601ZuluString(),
            'metadata' => [
                'payment_id' => $payment->public_id,
                'purpose' => $payment->purpose->value,
            ],
        ]));

        $id = $response->json('id');
        $url = $response->json('url');

        if (! is_string($id) || $id === '' || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            Log::warning('Moyasar returned an invalid invoice.', ['payment_id' => $payment->public_id]);

            throw $this->gatewayError('invalid_response');
        }

        return new CheckoutSession($id, $url);
    }

    public function fetch(Payment $payment): GatewayPaymentState
    {
        $reference = (string) $payment->gateway_reference;

        if ($reference === '') {
            return GatewayPaymentState::pending();
        }

        $response = $this->send(fn (PendingRequest $http): Response => $http->get('/v1/invoices/'.rawurlencode($reference)));
        $this->ensureSameInvoice($payment, $reference, $response);

        $status = $response->json('status');

        if ($status === 'paid') {
            $amount = $response->json('amount');
            $currency = $response->json('currency');

            if (! (is_int($amount) || (is_string($amount) && ctype_digit($amount))) || ! is_string($currency) || $currency === '') {
                Log::warning('Moyasar returned a paid invoice without an amount or currency.', ['payment_id' => $payment->public_id]);

                throw $this->gatewayError('invalid_response');
            }

            return GatewayPaymentState::paid((int) $amount, strtoupper($currency));
        }

        if (is_string($status) && in_array($status, self::FAILED_STATUSES, true)) {
            return GatewayPaymentState::failed($status);
        }

        return GatewayPaymentState::pending();
    }

    /**
     * Authenticity comes first: a call that cannot be authenticated is always null (400), even
     * without keys, so it learns nothing. An authentic call while the secret key is missing then
     * fails in fetch() with 503 payments_unavailable, and Moyasar retries it later.
     */
    public function parseWebhook(Request $request): ?GatewayWebhook
    {
        if ($request->query->has('signature')) {
            return $this->parseCallback($request);
        }

        return $this->parseEvent($request);
    }

    /**
     * The invoice's `callback_url`: this API's webhook route (always APP_URL, never the web app)
     * with the payment's public id and an HMAC of it under APP_KEY. Moyasar does not sign the
     * callback itself, so the URL carries the proof.
     */
    public function callbackUrl(Payment $payment): string
    {
        $path = route('app.v1.billing.gateway-webhooks', ['gateway' => self::NAME], false);

        return rtrim((string) config('app.url'), '/').$path.'?'.http_build_query([
            'payment' => $payment->public_id,
            'signature' => $this->callbackSignature($payment->public_id),
        ]);
    }

    private function parseCallback(Request $request): ?GatewayWebhook
    {
        $paymentId = $request->query('payment');
        $signature = $request->query('signature');

        if (! is_string($paymentId) || $paymentId === '' || ! is_string($signature)
            || ! hash_equals($this->callbackSignature($paymentId), $signature)) {
            return null;
        }

        $reference = Payment::query()
            ->wherePublicId(strtolower($paymentId))
            ->where('gateway', self::NAME)
            ->value('gateway_reference');

        return is_string($reference) && $reference !== '' ? new GatewayWebhook($reference) : GatewayWebhook::none();
    }

    private function parseEvent(Request $request): ?GatewayWebhook
    {
        $secret = $this->config('webhook_secret');
        $token = $request->input('secret_token');

        if ($secret === '' || ! is_string($token) || ! hash_equals($secret, $token)) {
            return null;
        }

        if ($request->input('type') === 'webhook_verification') {
            // Moyasar delivers nothing to an unverified webhook; ops enter this one-time code
            // (valid 30 minutes) in the Moyasar dashboard.
            Log::notice('Moyasar webhook verification code received; enter it in the Moyasar dashboard.', [
                'webhook_id' => $request->input('data.webhook_id'),
                'verification_code' => $request->input('data.verification_code'),
            ]);

            return GatewayWebhook::none();
        }

        // payment_* events carry the Moyasar payment; ours are invoices, so only invoice payments
        // concern a BAFO payment.
        $reference = $request->input('data.invoice_id');

        return is_string($reference) && $reference !== '' ? new GatewayWebhook($reference) : GatewayWebhook::none();
    }

    private function ensureSameInvoice(Payment $payment, string $reference, Response $response): void
    {
        $id = $response->json('id');
        $paymentId = $response->json('metadata.payment_id');

        if ((is_string($id) && $id !== $reference) || (is_string($paymentId) && $paymentId !== $payment->public_id)) {
            Log::error('Moyasar invoice does not belong to the payment.', [
                'payment_id' => $payment->public_id,
                'gateway_reference' => $reference,
            ]);

            throw $this->gatewayError('reference_mismatch');
        }
    }

    private function callbackSignature(string $paymentId): string
    {
        $key = (string) config('app.key');

        if ($key === '') {
            throw PaymentGatewayManager::unavailable();
        }

        return hash_hmac('sha256', self::NAME.'-callback|'.strtolower($paymentId), $key);
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        if (! $this->available()) {
            throw PaymentGatewayManager::unavailable();
        }

        $timeout = config('bafo.billing.gateway.moyasar.timeout_seconds', 15);

        try {
            $response = $call(Http::baseUrl(rtrim($this->config('base_url'), '/'))
                ->withBasicAuth($this->config('secret_key'), '')
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(is_numeric($timeout) ? (int) $timeout : 15));
        } catch (ConnectionException $e) {
            Log::warning('Moyasar connection failed.', ['error' => $e->getMessage()]);

            throw $this->gatewayError('connection_failed', $e);
        }

        if (! $response->successful()) {
            Log::warning('Moyasar request failed.', [
                'status' => $response->status(),
                'type' => $response->json('type'),
                'message' => $response->json('message'),
            ]);

            throw $this->gatewayError('http_'.$response->status());
        }

        return $response;
    }

    private function description(Payment $payment): string
    {
        $label = __('billing.gateway.description', ['id' => $payment->public_id]);

        return is_string($label) ? $label : 'BAFO '.$payment->public_id;
    }

    private function config(string $key): string
    {
        $value = config('bafo.billing.gateway.moyasar.'.$key, '');

        return is_string($value) ? trim($value) : '';
    }

    private function gatewayError(string $reason, ?Throwable $previous = null): ApiException
    {
        return new ApiException('gateway_error', 'billing.errors.gateway_error', 502, previous: $previous, details: ['reason' => $reason]);
    }
}
