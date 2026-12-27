<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Platform module configuration: config('bafo.platform.*')
|--------------------------------------------------------------------------
|
| Environment keys: ARCHITECTURE §15.2. Runtime settings: ARCHITECTURE §15.3.
|
*/

return [

    // Web origin used for links in e-mails.
    'web_url' => env('WEB_URL', 'http://localhost:3000'),

    'pdf' => [
        // PdfRenderer driver (ARCHITECTURE §4.11): mpdf.
        'driver' => env('PDF_DRIVER', 'mpdf'),
        // mPDF's scratch files (font metrics, images) stay on the container's local disk, never on
        // the S3 disks.
        'temp_dir' => sys_get_temp_dir().'/bafo-mpdf',
    ],

    // Realtime connection handed to clients by GET /app-config (ARCHITECTURE §9.1). REVERB_HOST,
    // REVERB_PORT and REVERB_SCHEME are where the API and Horizon publish (inside the VPC in AWS:
    // http://reverb.bafo.internal:8080); clients get the public endpoint REVERB_PUBLIC_*, each
    // falling back to its server-to-server twin (local development, the hosted demo).
    // The Android dev flavour overrides the host with 10.0.2.2.
    'realtime' => [
        'key' => env('REVERB_APP_KEY', ''),
        'host' => env('REVERB_PUBLIC_HOST', env('REVERB_HOST', 'localhost')),
        'port' => (int) env('REVERB_PUBLIC_PORT', env('REVERB_PORT', 8085)),
        'scheme' => env('REVERB_PUBLIC_SCHEME', env('REVERB_SCHEME', 'http')),
    ],

    // Reverse proxies in front of the app (App\Modules\Platform\Http\Middleware\TrustProxies).
    'proxy' => [
        // How many proxies append to X-Forwarded-For before a request reaches PHP: 2 behind
        // CloudFront then the ALB. The client address is then the entry the outermost proxy
        // appended, so a client cannot choose its own address (rate limits, audit log). Unset:
        // every hop is trusted (the first address of the header), as on the hosted demo.
        'hops' => env('TRUSTED_PROXY_HOPS'),
    ],

    // Defaults of the Platform runtime settings (ARCHITECTURE §15.3). They are admin-editable
    // values in app_settings, not environment keys: PlatformServiceProvider registers them with
    // Settings::defaults(); read them with app(Settings::class)->get($key).
    'settings' => [
        'app.min_version.ios' => '1.0.0',
        'app.min_version.android' => '1.0.0',
        'app.latest_version.ios' => '1.0.0',
        'app.latest_version.android' => '1.0.0',
        'app.store_links' => ['ios' => '', 'android' => ''],
        'app.maintenance.enabled' => false,
        'app.maintenance.message' => ['ar' => '', 'en' => ''],
        'app.support' => ['email' => '', 'phone' => '', 'whatsapp' => ''],
        // Release scope (docs/build/RELEASE_SCOPE.md §1.1): `core` hides the advanced features
        // behind App\Support\Features\FeatureFlags; `full` brings everything back. Default `core`
        // in every environment; tests/TestCase.php runs the suite as `full`.
        // Flip it from the admin settings page or `php artisan platform:release-scope full`.
        'platform.release_scope' => 'core',
    ],

];
