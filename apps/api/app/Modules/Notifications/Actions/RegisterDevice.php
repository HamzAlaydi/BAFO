<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Data\DeviceRegistration;
use App\Modules\Notifications\Jobs\DeletePushEndpoints;
use App\Modules\Notifications\Jobs\SyncPushEndpoint;
use App\Modules\Notifications\Models\DeviceToken;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * `POST /devices` (API.md §1.8): upsert by token. A known token is re-assigned to the caller
 * (a device changes hands on sign-in) and `last_seen_at` is refreshed; the insert is an
 * `INSERT … ON CONFLICT (token)`, so concurrent registrations of one token cannot collide.
 *
 * The row is linked to the Sanctum token of the request (`personal_access_token_id`), so revoking
 * that session (sign-out, password reset or change, account deletion) deletes the device with it.
 *
 * A user keeps at most `bafo.notifications.devices.max_per_user` devices: the one registering
 * and the most recently seen others; the rest are removed (their SNS endpoints after commit).
 *
 * A new registration, or one taken over from another user, is audited as `device.registered`
 * (§4.5); a refresh by the same user is not. The token never reaches the audit log.
 *
 * With the `sns` push driver, every registration (new or refreshed) queues `SyncPushEndpoint`, which
 * creates the token's SNS endpoint or re-enables it (the AWS registration flow).
 */
final class RegisterDevice
{
    public function handle(User $user, DeviceRegistration $registration, ?int $accessTokenId = null): DeviceToken
    {
        return DB::transaction(static function () use ($user, $registration, $accessTokenId): DeviceToken {
            $previousOwner = DeviceToken::query()
                ->where('token', $registration->token)
                ->lockForUpdate()
                ->value('user_id');

            DeviceToken::query()->upsert(
                [[
                    'public_id' => DeviceToken::newPublicId(),
                    'user_id' => $user->getKey(),
                    'personal_access_token_id' => $accessTokenId,
                    'token' => $registration->token,
                    'platform' => $registration->platform->value,
                    'device_name' => $registration->deviceName,
                    'app_version' => $registration->appVersion,
                    'locale' => $registration->locale,
                    'last_seen_at' => Date::now(),
                ]],
                uniqueBy: ['token'],
                update: ['user_id', 'personal_access_token_id', 'platform', 'device_name', 'app_version', 'locale', 'last_seen_at'],
            );

            $device = DeviceToken::query()->where('token', $registration->token)->firstOrFail();

            self::removeSurplus($user, $device);

            // `sns` driver: create or refresh its SNS endpoint after commit, off the request.
            SyncPushEndpoint::dispatchFor($device);

            if ($previousOwner === null || (int) $previousOwner !== (int) $user->getKey()) {
                AuditLogger::log('device.registered', $user, meta: [
                    'device_id' => $device->public_id,
                    'platform' => $device->platform->value,
                    'reassigned' => $previousOwner !== null,
                ]);
            }

            return $device;
        });
    }

    /**
     * Keeps [kept] and the most recently seen other devices of the user, up to the limit. One
     * account cannot pile up registrations: each costs SNS calls and a push job per notification.
     */
    private static function removeSurplus(User $user, DeviceToken $kept): void
    {
        $limit = config('bafo.notifications.devices.max_per_user', 10);
        $limit = is_numeric($limit) ? max(1, (int) $limit) : 10;

        $surplus = DeviceToken::query()
            ->where('user_id', $user->getKey())
            ->whereKeyNot($kept->getKey())
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->offset($limit - 1)
            ->get(['id', 'sns_endpoint_arn']);

        if ($surplus->isEmpty()) {
            return;
        }

        DeviceToken::query()->whereKey($surplus->modelKeys())->delete();

        DeletePushEndpoints::dispatchFor($surplus->pluck('sns_endpoint_arn'));
    }
}
