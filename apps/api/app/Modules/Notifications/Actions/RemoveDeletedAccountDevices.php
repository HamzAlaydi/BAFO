<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Jobs\DeletePushEndpoints;
use App\Modules\Notifications\Models\DeviceToken;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Removes the push registrations of a deleted account (ARCHITECTURE §13.8: "Device tokens are
 * removed by the Notifications listener on `AccountDeleted`").
 *
 * Identity dispatches `AccountDeleted` once per deleted user. As a safety net (a lost event, a
 * user soft-deleted by other means), the tokens of every soft-deleted user are removed too. Their
 * SNS endpoints are deleted after commit (`sns` driver).
 */
final class RemoveDeletedAccountDevices
{
    /**
     * @return int the number of device tokens removed
     */
    public function handle(int $userId): int
    {
        return DB::transaction(static function () use ($userId): int {
            $devices = static fn (): Builder => DeviceToken::query()->where(static fn (Builder $query): Builder => $query
                ->where('user_id', $userId)
                ->orWhereIn('user_id', User::onlyTrashed()->select('id')));

            DeletePushEndpoints::dispatchFor($devices()->whereNotNull('sns_endpoint_arn')->pluck('sns_endpoint_arn'));

            return $devices()->delete();
        });
    }
}
