<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Billing module configuration: config('bafo.billing.*')
|--------------------------------------------------------------------------
|
| Environment keys: ARCHITECTURE §15.2. Runtime settings: ARCHITECTURE §15.3 (registered by
| BillingServiceProvider with Settings::defaults(); read them through BillingSettings).
| No real keys ever go in the repo: every external service runs its fake driver by default.
|
*/

return [

    // VAT is config, not a setting (ARCHITECTURE §15.3): 15% in basis points.
    'vat_rate_bp' => 1500,

    // PaymentGateway drivers (ARCHITECTURE §13.6): fake (default, local hosted page; refused in
    // production), paytabs (the production gateway) or moyasar. Missing keys → payments answer
    // 503 payments_unavailable
    // (infra/aws/ENV_CONTRACT.md); the trial and everything else keep working.
    'gateway' => [
        'driver' => env('PAYMENT_GATEWAY', 'fake'),

        'fake' => [
            // The hosted page auto-submits Approve after 1 s (E2E tests).
            'auto_approve' => (bool) env('PAYMENT_FAKE_AUTO_APPROVE', false),
        ],

        // Hosted invoices. The browser returns to the web app (`return_url`, allow-listed below);
        // Moyasar's server calls the API (APP_URL) at /api/app/v1/billing/gateway-webhooks/moyasar,
        // which is also the URL of the dashboard webhook (secret token = MOYASAR_WEBHOOK_SECRET).
        'moyasar' => [
            'base_url' => env('MOYASAR_BASE_URL') ?: 'https://api.moyasar.com',
            'secret_key' => env('MOYASAR_SECRET_KEY', ''),
            'publishable_key' => env('MOYASAR_PUBLISHABLE_KEY', ''),
            'webhook_secret' => env('MOYASAR_WEBHOOK_SECRET', ''),
            // A test secret key (sk_test_…) is refused in production (payments → 503) unless this
            // is true: only for a production-like staging stack, never on the real one.
            'allow_test_keys' => (bool) env('MOYASAR_ALLOW_TEST_KEYS', false),
            'timeout_seconds' => 15,
        ],

        // Hosted Payment Page (PT2 API). The browser comes back to the API with a form POST
        // (/api/app/v1/billing/gateway-returns/paytabs, then 303 to the web `return_url`, allow-listed
        // below); PayTabs' server calls /api/app/v1/billing/gateway-webhooks/paytabs. Both URLs are
        // sent with each transaction and signed under APP_KEY: nothing to configure in the PayTabs
        // dashboard. PAYTABS_BASE_URL is the profile's region endpoint (Saudi Arabia by default).
        'paytabs' => [
            'base_url' => env('PAYTABS_BASE_URL') ?: 'https://secure.paytabs.sa',
            'profile_id' => env('PAYTABS_PROFILE_ID', ''),
            'server_key' => env('PAYTABS_SERVER_KEY', ''),
            // A test profile's transactions (TST… references) are refused in production unless this
            // is true: only for an end-to-end test with PayTabs' test cards, off again before launch.
            'allow_test_mode' => (bool) env('PAYTABS_ALLOW_TEST_MODE', false),
            'timeout_seconds' => 15,
        ],
    ],

    // EInvoicing driver (ARCHITECTURE §13.7, EInvoicingManager): phase1 (ZATCA phase 1:
    // generated locally with the QR, status `generated`; the production default) or fake
    // (development and demo only: refused in production, invoices are then held as pending).
    'einvoicing' => [
        'driver' => env('EINVOICING_DRIVER', env('APP_ENV') === 'production' ? 'phase1' : 'fake'),
    ],

    // Checkout return URLs (the web app's return page) must be on one of these origins, or under
    // one of these URL prefixes (ARCHITECTURE §13.1 check 4). Comma-separated
    // BILLING_ALLOWED_RETURN_ORIGINS (ENV_CONTRACT); BILLING_ALLOWED_RETURN_URLS is the older name;
    // without either, the web app itself (WEB_URL).
    'allowed_return_urls' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) (env('BILLING_ALLOWED_RETURN_ORIGINS') ?: env('BILLING_ALLOWED_RETURN_URLS') ?: env('WEB_URL') ?: 'http://localhost:3000')),
    ))),

    // The seller printed on tax invoices and encoded in the ZATCA QR (placeholders only). The
    // phase1 driver holds invoices as pending while the name, address or VAT number is empty (or
    // the VAT number invalid), and in production also while any value is still the placeholder
    // (SellerProfile). The optional English name and CR number default to empty in production
    // (the PDF then prints the Arabic name and no CR number); the required SELLER_NAME_AR,
    // SELLER_VAT_NUMBER and SELLER_ADDRESS have no production default that would pass.
    // `billing:check-einvoicing` says whether invoices can be issued with this configuration.
    'seller' => [
        'name_ar' => env('SELLER_NAME_AR', 'BAFO (placeholder)'),
        'name_en' => env('SELLER_NAME_EN', env('APP_ENV') === 'production' ? '' : 'BAFO (placeholder)'),
        'vat_number' => env('SELLER_VAT_NUMBER', '300000000000003'),
        'cr_number' => env('SELLER_CR_NUMBER', env('APP_ENV') === 'production' ? '' : '0000000000'),
        'address' => env('SELLER_ADDRESS', 'Riyadh, Saudi Arabia (placeholder)'),
    ],

    // Defaults of the Billing runtime settings (ARCHITECTURE §15.3). Admin-editable values in
    // app_settings, not environment keys.
    'settings' => [
        'billing.trial_days' => 30,
        'billing.trial_plan_code' => 'plus',
        'billing.custom_min_seats' => 4,
        'billing.custom_max_seats' => 50,
        'billing.custom_seat_monthly_price_minor' => 50_000,
        'billing.custom_seat_annual_price_minor' => 500_000,
        'billing.checkout_hold_minutes' => 30,
        'billing.renewal_window_days' => 30,
        'sponsorship.enabled' => true,
        'sponsorship.pass_price_tender_minor' => 20_000,
        'sponsorship.pass_price_auction_minor' => 20_000,
        // FEEDBACK_R1 §11.2: where new enterprise leads are announced (empty: nowhere).
        'sales.leads_notify_email' => '',
    ],

];
