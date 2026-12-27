<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Modules\Notifications\Contracts\PushNotifier;
use App\Modules\Notifications\Data\PushMessage;
use App\Modules\Notifications\Jobs\PublishPush;
use App\Modules\Notifications\Models\DeviceToken;
use Aws\Exception\AwsException;
use Aws\Exception\CredentialsException;
use Aws\Sns\Exception\SnsException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Psr\Log\LoggerInterface;

/**
 * The `sns` push driver (ARCHITECTURE §15.1): Amazon SNS mobile push, FCM HTTP v1 for Android and
 * APNs for iOS, through the platform applications of `bafo.notifications.push.sns`.
 *
 * `send()` renders the SNS message once and queues one `PublishPush` job per device (queue
 * `notifications`), so the recipient's notification job only reads and queues. A device whose
 * platform has no application ARN is skipped with one log line per send (push stays off until the
 * ARN exists).
 *
 * `deliver()` (the job) serves one device: the endpoint is created on first use when the
 * registration did not create it yet (`SyncPushEndpoint`), then the message is published
 * (`SnsPushPayload`). Clean-up: a disabled endpoint (FCM or APNs reported the token invalid) or a
 * token SNS rejects removes the device row and its endpoint; an endpoint deleted in SNS is created
 * again and the message sent once more. Any other error (throttling, permissions, network, no
 * credentials) is logged and that device misses this notification. Each SNS call is bounded
 * (`push.sns` timeouts and attempts) and the job runs at most once, even after a timeout, so no
 * device is sent the same notification twice by a retry.
 *
 * Logs (channel `push`) carry the notification type and id, counts, device public ids and error
 * codes; never tokens, titles or bodies.
 */
final readonly class SnsPushNotifier implements PushNotifier
{
    public function __construct(
        private SnsPlatformEndpoints $endpoints,
        private LoggerInterface $log,
    ) {}

    public function send(Collection $tokens, PushMessage $message): void
    {
        $payload = SnsPushPayload::message($message);
        $type = $message->data['type'];
        $notificationId = $message->data['notification_id'];
        $queued = 0;
        $skipped = [];

        foreach ($tokens as $device) {
            if ($this->endpoints->applicationArn($device->platform) === null) {
                $skipped[$device->platform->value] = ($skipped[$device->platform->value] ?? 0) + 1;

                continue;
            }

            PublishPush::dispatch((int) $device->getKey(), $device->user_id, $payload, $type, $notificationId);
            $queued++;
        }

        if ($skipped !== []) {
            $this->log->info('push.skipped', [
                'type' => $type,
                'notification_id' => $notificationId,
                'reason' => 'platform_not_configured',
                'platforms' => $skipped,
            ]);
        }

        if ($queued > 0) {
            $this->log->info('push.queued', [
                'type' => $type,
                'notification_id' => $notificationId,
                'devices' => $queued,
            ]);
        }
    }

    /**
     * Publishes [payload] (an `SnsPushPayload`) to one device of user [userId]. Nothing when the
     * device was removed, given to another user or its session expired since the push was queued.
     */
    public function deliver(int $deviceId, int $userId, string $payload, string $type, string $notificationId): void
    {
        $device = DeviceToken::query()
            ->whereKey($deviceId)
            ->where('user_id', $userId)
            ->deliverable(CarbonImmutable::now())
            ->first();

        if (! $device instanceof DeviceToken) {
            $this->log->info('push.device_gone', ['type' => $type, 'notification_id' => $notificationId]);

            return;
        }

        if ($this->endpoints->applicationArn($device->platform) === null) {
            return; // its platform application was removed since the push was queued
        }

        if ($this->sendTo($device, $payload, $type, $notificationId)) {
            $this->log->info('push.sent', [
                'type' => $type,
                'notification_id' => $notificationId,
                'device_id' => $device->public_id,
                'platform' => $device->platform->value,
            ]);
        }
    }

    private function sendTo(DeviceToken $device, string $payload, string $type, string $notificationId): bool
    {
        try {
            $endpoint = $this->endpoints->endpointFor($device);

            if ($endpoint === null) {
                return false; // the token was rejected and the device removed
            }

            try {
                $this->endpoints->publish($device->platform, $endpoint, $payload);
            } catch (SnsException $exception) {
                if ($exception->getAwsErrorCode() !== 'NotFound') {
                    throw $exception;
                }

                // The endpoint was deleted in SNS: create it again and send once more.
                $endpoint = $this->endpoints->sync($device);

                if ($endpoint === null) {
                    return false;
                }

                $this->endpoints->publish($device->platform, $endpoint, $payload);
            }

            return true;
        } catch (AwsException $exception) {
            $code = $exception->getAwsErrorCode();

            if ($code === 'EndpointDisabled') {
                $this->endpoints->forget($device, 'endpoint_disabled');
            } elseif (SnsPlatformEndpoints::rejectsToken($exception)) {
                $this->endpoints->forget($device, 'invalid_token');
            } else {
                $this->failed($device, $type, $notificationId, $code ?? ($exception->isConnectionError() ? 'connection_error' : 'unknown'));
            }

            return false;
        } catch (CredentialsException) {
            // No task role (or no local credentials): nothing can be sent.
            $this->failed($device, $type, $notificationId, 'no_credentials');

            return false;
        }
    }

    private function failed(DeviceToken $device, string $type, string $notificationId, string $error): void
    {
        $this->log->warning('push.failed', [
            'type' => $type,
            'notification_id' => $notificationId,
            'device_id' => $device->public_id,
            'platform' => $device->platform->value,
            'error' => $error,
        ]);
    }
}
