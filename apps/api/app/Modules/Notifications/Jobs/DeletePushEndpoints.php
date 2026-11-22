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
 * Deletes the SNS endpoints of removed device rows (sign-out, stale devices, deleted accounts),
 * on queue `notifications`, best effort. An endpoint that a row uses again by the time the job
 * runs (the same token registered again) is kept.
 */
final class DeletePushEndpoints implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * @param  list<string>  $endpointArns
     */
    public function __construct(public readonly array $endpointArns)
    {
        $this->onQueue('notifications');
    }

    /**
     * Queues the deletion after the removing transaction commits; nothing with the `log` driver
     * or without endpoints.
     *
     * @param  iterable<mixed>  $endpointArns
     */
    public static function dispatchFor(iterable $endpointArns): void
    {
        $arns = [];

        foreach ($endpointArns as $arn) {
            if (is_string($arn) && $arn !== '') {
                $arns[] = $arn;
            }
        }

        if ($arns !== [] && PushDriver::usesSns()) {
            self::dispatch(array_values(array_unique($arns)))->afterCommit();
        }
    }

    public function handle(SnsPlatformEndpoints $endpoints): void
    {
        $inUse = DeviceToken::query()
            ->whereIn('sns_endpoint_arn', $this->endpointArns)
            ->pluck('sns_endpoint_arn')
            ->all();

        $endpoints->delete(array_values(array_diff($this->endpointArns, $inUse)));
    }
}
