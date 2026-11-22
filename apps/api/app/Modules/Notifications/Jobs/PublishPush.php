<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Jobs;

use App\Modules\Notifications\Contracts\PushNotifier;
use App\Modules\Notifications\Services\SnsPushNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Publishes one push notification to one device through Amazon SNS (`sns` driver), on queue
 * `notifications`. `SnsPushNotifier::send()` queues one per device, so a slow SNS or a user with
 * several devices never holds the recipient's notification job, and each device's delivery is
 * bounded on its own.
 *
 * Run once at most (`$tries = 1`, also after a timeout): a retry could show the notification twice
 * on the device. The payload (title and body) is encrypted in the queue. The device must still
 * belong to the recipient, with a live session, when the job runs (`SnsPushNotifier::deliver()`).
 */
final class PublishPush implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /**
     * Seconds: a delivery is one Publish (two to five SNS calls when the endpoint is created or
     * refreshed first), each call bounded by `bafo.notifications.push.sns` (timeouts, attempts).
     */
    public int $timeout = 50;

    public bool $failOnTimeout = true;

    /**
     * @param  string  $payload  the SNS message (`SnsPushPayload::message()`)
     */
    public function __construct(
        public readonly int $deviceId,
        public readonly int $userId,
        public readonly string $payload,
        public readonly string $type,
        public readonly string $notificationId,
    ) {
        $this->onQueue('notifications');
    }

    public function handle(PushNotifier $notifier): void
    {
        // The driver was switched back to `log` since the push was queued: nothing to publish.
        if ($notifier instanceof SnsPushNotifier) {
            $notifier->deliver($this->deviceId, $this->userId, $this->payload, $this->type, $this->notificationId);
        }
    }
}
