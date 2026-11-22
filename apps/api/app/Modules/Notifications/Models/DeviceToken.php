<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Database\Factories\DeviceTokenFactory;
use App\Modules\Notifications\Enums\DevicePlatform;
use App\Support\Database\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Laravel\Sanctum\Sanctum;

/**
 * A push registration of one device (ARCHITECTURE §5.8 `device_tokens`): the FCM registration
 * token on Android, the APNs device token on iOS.
 *
 * `sns_endpoint_arn` is the Amazon SNS platform endpoint of the token, kept by the `sns` push
 * driver (`SnsPlatformEndpoints`); null with the `log` driver.
 *
 * `personal_access_token_id` is the Sanctum token (app session) that registered the device: the
 * row is deleted with that token (sign-out, password reset or change, account deletion), and a
 * device whose session has expired is not pushed to (`scopeDeliverable`). Null for rows
 * registered before the link existed or without a Sanctum token.
 *
 * In-app notifications use Laravel's `DatabaseNotification` model on the `notifications` table
 * (§5.8); no custom model is needed.
 *
 * @property int $id
 * @property string $public_id
 * @property int $user_id
 * @property int|null $personal_access_token_id
 * @property string $token
 * @property DevicePlatform $platform
 * @property string|null $device_name
 * @property string|null $app_version
 * @property string $locale
 * @property string|null $sns_endpoint_arn
 * @property CarbonImmutable $last_seen_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class DeviceToken extends Model
{
    /** @use HasFactory<DeviceTokenFactory> */
    use HasFactory, HasPublicId;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'token',
        'platform',
        'device_name',
        'app_version',
        'locale',
        'last_seen_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'token',
        'sns_endpoint_arn',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Devices that may still be pushed to: not linked to a session (registered before the link
     * existed), or linked to a Sanctum token that Sanctum still accepts (the same expiry rules as
     * `Laravel\Sanctum\Guard`: `sanctum.expiration` minutes after creation, and `expires_at`).
     * A revoked session needs no check here: its rows were deleted with the token.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeDeliverable(Builder $query, CarbonImmutable $now): Builder
    {
        $expiration = config('sanctum.expiration');
        $model = Sanctum::personalAccessTokenModel();
        $tokens = (new $model)->getTable();

        return $query->where(static fn (Builder $query): Builder => $query
            ->whereNull('personal_access_token_id')
            ->orWhereIn('personal_access_token_id', static fn (QueryBuilder $live): QueryBuilder => $live
                ->select('id')
                ->from($tokens)
                ->where(static fn (QueryBuilder $unexpired): QueryBuilder => $unexpired->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                ->when(is_numeric($expiration) && (int) $expiration > 0, static fn (QueryBuilder $recent): QueryBuilder => $recent
                    ->where('created_at', '>', $now->subMinutes((int) $expiration)))));
    }

    protected static function newFactory(): DeviceTokenFactory
    {
        return DeviceTokenFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => DevicePlatform::class,
            'last_seen_at' => 'immutable_datetime',
        ];
    }
}
