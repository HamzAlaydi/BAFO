<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Modules\Notifications\Data\PushMessage;

/**
 * The SNS `Publish` message of a push (`MessageStructure: json`): one JSON object with a payload
 * per platform, each itself a JSON string (SNS mobile push).
 *
 * - `GCM`: the FCM HTTP v1 message, `{"fcmV1Message": {"message": {...}}}` (SNS adds the token):
 *   a notification (title, body, shown by the system while the app is in the background), the
 *   deep-link `data` (all strings, read by the app on tap), high Android priority.
 * - `APNS` and `APNS_SANDBOX`: `aps.alert` with the title and body, the same `data` keys at the
 *   top level, and `gcm.message_id` (the notification id): firebase_messaging on iOS only hands
 *   notifications that carry that key to the app (foreground display, tap, initial message).
 * - `default`: the body, required by SNS for any other protocol.
 *
 * Title and body are already in the recipient's language (`BafoNotification::toPush()`), and never
 * carry amounts, ranks or other participants' identities (ARCHITECTURE §11.1).
 */
final class SnsPushPayload
{
    public static function message(PushMessage $message): string
    {
        $data = $message->data;

        $fcm = [
            'fcmV1Message' => [
                'message' => [
                    'notification' => [
                        'title' => $message->title,
                        'body' => $message->body,
                    ],
                    'data' => $data,
                    'android' => [
                        'priority' => 'high',
                        'notification' => ['sound' => 'default'],
                    ],
                ],
            ],
        ];

        $apns = [
            'aps' => [
                'alert' => ['title' => $message->title, 'body' => $message->body],
                'sound' => 'default',
            ],
            'gcm.message_id' => $data['notification_id'],
            ...$data,
        ];

        return self::json([
            'default' => $message->body,
            'GCM' => self::json($fcm),
            'APNS' => self::json($apns),
            'APNS_SANDBOX' => self::json($apns),
        ]);
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
