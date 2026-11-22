<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Jobs;

use App\Modules\Notifications\Models\DeviceToken;
use App\Modules\Notifications\Services\SnsPlatformEndpoints;
use App\Modules\Notifications\Support\PushDriver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Creates or refreshes the SNS platform endpoint of a device right after `POST /devices`
 * (`sns` driver only), on queue `notifications`, so the HTTP request never waits on SNS. The send
 * path creates a missing endpoint too, so a failed run only delays the endpoint until then.
 */
final class SyncPushEndpoint implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly int $deviceId)
    {
        $this->onQueue('notifications');
    }

    /**
     * Queues the sync after the registering transaction commits; nothing with the `log` driver.
     */
    public static function dispatchFor(DeviceToken $device): void
    {
        if (PushDriver::usesSns()) {
            self::dispatch((int) $device->getKey())->afterCommit();
        }
    }

    public function handle(SnsPlatformEndpoints $endpoints): void
    {
        $device = DeviceToken::query()->find($this->deviceId);

        if ($device instanceof DeviceToken) {
            $endpoints->sync($device);
        }
    }
}
