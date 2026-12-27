<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Notifications module configuration: config('bafo.notifications.*')
|--------------------------------------------------------------------------
|
| ARCHITECTURE §11 (catalogue and mechanics), §15.1/§15.2 (the PushNotifier driver).
|
*/

return [

    'push' => [
        // PushNotifier driver (§15.1): `log` (default, writes to the `push` log channel) or `sns`
        // (Amazon SNS mobile push: FCM HTTP v1 for Android, APNs for iOS).
        'driver' => env('PUSH_DRIVER', 'log'),
        // The log channel both drivers write to (config/logging.php, Platform).
        'log_channel' => 'push',

        // The `sns` driver. Credentials come from the default AWS chain (the ECS task role in
        // production), never from keys in the configuration. A platform whose application ARN is
        // empty is skipped with a log line, so `sns` without any ARN sends nothing.
        'sns' => [
            // SNS mobile push is offered in eu-central-1, where the platform applications live.
            'region' => env('SNS_REGION', 'eu-central-1'),
            // arn:aws:sns:<region>:<account>:app/GCM/<name> (scripts/aws/setup-push.sh).
            'fcm_platform_application_arn' => env('SNS_FCM_PLATFORM_APPLICATION_ARN', ''),
            // arn:aws:sns:<region>:<account>:app/APNS/<name> (or APNS_SANDBOX for development builds).
            'apns_platform_application_arn' => env('SNS_APNS_PLATFORM_APPLICATION_ARN', ''),
            // Each SNS call: HTTP timeouts (seconds) and attempts (SDK standard retry mode). Small,
            // so one device's delivery job (`PublishPush`, up to a few calls) ends well within its
            // timeout even when SNS is slow; sending normally takes one Publish of ~50 ms.
            'connect_timeout' => 2,
            'timeout' => 5,
            'max_attempts' => 2,
        ],
    ],

    // Catalogue throttles in seconds (§11.3 "Throttle / notes").
    'throttle' => [
        'competition_updated' => 600,     // 1 per 10 min per competition per user
        'competition_extended_auto' => 120, // 1 per 2 min per competition per user (auto extensions)
        'offer_received' => 300,          // digest: 1 per 5 min per competition per user
        'standing_lost_lead' => 60,       // 1 per 60 s per competition per user
        'comment_created_push' => 300,    // 1 push per 5 min per competition per user
    ],

    'devices' => [
        // notifications:prune-devices removes tokens not seen for this many days (§12).
        'stale_after_days' => 90,
        // POST /devices keeps this many devices per user (the most recently seen); each device
        // costs SNS calls and one delivery job per push.
        'max_per_user' => 10,
    ],

    'mail' => [
        // Public path of the brand mark used by the mail header (served by this module).
        'logo_path' => 'mail/brand/bafo-mark.png',
    ],

    // FEEDBACK_R1 §12.3: /dev/mail-previews outside `local` (never in production).
    'mail_preview' => (bool) env('DEMO_MAIL_PREVIEW', false),

];
