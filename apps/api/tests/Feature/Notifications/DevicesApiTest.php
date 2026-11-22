<?php

declare(strict_types=1);

use App\Modules\Identity\Contracts\OtpCodes;
use App\Modules\Identity\Enums\OrgRole;
use App\Modules\Identity\Enums\OtpPurpose;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Enums\NotificationType;
use App\Modules\Notifications\Jobs\DeletePushEndpoints;
use App\Modules\Notifications\Models\DeviceToken;
use App\Modules\Notifications\Notifications\CompetitionInvitedNotification;
use App\Modules\Notifications\Support\SampleNotifications;
use App\Support\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Identity\Accounts;
use Tests\Support\Notifications\FakeSns;
use Tests\Support\Notifications\RecordingPushNotifier;

use function Pest\Laravel\travel;

/*
 * Push device registration (API.md §1.8, resource §2.11).
 */

beforeEach(function () {
    $this->user = User::factory()->withMembership(null, OrgRole::Owner)->create();
    $this->other = User::factory()->withMembership(null, OrgRole::Owner)->create();
    $this->payload = [
        'token' => 'fcm-token-'.str_repeat('a', 140),
        'platform' => 'android',
        'device_name' => 'Pixel 8 · android',
        'app_version' => '1.0.0',
    ];
});

describe('POST /devices', function () {
    it('registers the device and never returns the token', function () {
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/app/v1/devices', $this->payload, ['Accept-Language' => 'en'])
            ->assertCreated()
            ->assertJsonStructure(['data' => ['id', 'platform', 'device_name', 'app_version', 'last_seen_at'], 'meta'])
            ->assertJsonPath('data.platform', 'android')
            ->assertJsonPath('data.device_name', 'Pixel 8 · android')
            ->assertJsonPath('data.app_version', '1.0.0')
            ->assertJsonMissingPath('data.token');

        $device = DeviceToken::query()->sole();
        expect($response->json('data.id'))->toBe($device->public_id)
            ->and($response->json('data.last_seen_at'))->toBeIso8601Utc()
            ->and($device->user_id)->toBe($this->user->id)
            ->and($device->locale)->toBe('en')
            ->and(AuditLog::query()->where('action', 'device.registered')->count())->toBe(1)
            ->and(json_encode(AuditLog::query()->sole()->toArray()))->not->toContain($this->payload['token']);
    });

    it('upserts by token: a refresh keeps one row and moves last_seen_at, without a new audit entry', function () {
        Sanctum::actingAs($this->user);
        $this->postJson('/api/app/v1/devices', $this->payload)->assertCreated();
        $firstSeen = DeviceToken::query()->sole()->last_seen_at;
        travel(2)->hours();

        $this->postJson('/api/app/v1/devices', [...$this->payload, 'app_version' => '1.1.0'])->assertCreated();

        $device = DeviceToken::query()->sole();
        expect($device->app_version)->toBe('1.1.0')
            ->and($device->last_seen_at->greaterThan($firstSeen))->toBeTrue()
            ->and(AuditLog::query()->where('action', 'device.registered')->count())->toBe(1);
    });

    it('re-assigns a known token to the user who registers it', function () {
        $device = DeviceToken::factory()->create(['user_id' => $this->other->id, 'token' => $this->payload['token']]);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/app/v1/devices', $this->payload)->assertCreated()->assertJsonPath('data.id', $device->public_id);

        expect($device->fresh()?->user_id)->toBe($this->user->id)
            ->and(AuditLog::query()->where('action', 'device.registered')->sole()->meta)->toMatchArray(['reassigned' => true]);
    });

    it('validates the input', function (array $override, string $field) {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/app/v1/devices', [...$this->payload, ...$override])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors([$field]);

        expect(DeviceToken::query()->count())->toBe(0);
    })->with([
        'missing token' => [['token' => null], 'token'],
        'token too long' => [['token' => str_repeat('t', 513)], 'token'],
        'unknown platform' => [['platform' => 'windows'], 'platform'],
        'missing platform' => [['platform' => null], 'platform'],
        'device name too long' => [['device_name' => str_repeat('n', 121)], 'device_name'],
        'not semver' => [['app_version' => 'v1'], 'app_version'],
    ]);

    it('explains a bad version in the request language', function () {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/app/v1/devices', [...$this->payload, 'app_version' => '1.0'], ['Accept-Language' => 'en'])
            ->assertJsonPath('errors.app_version.0', 'The app version must be a version number such as 1.0.0.');
    });

    it('requires authentication', function () {
        $this->postJson('/api/app/v1/devices', $this->payload)->assertUnauthorized();
    });
});

describe('DELETE /devices/{device}', function () {
    it('removes the user\'s device', function () {
        $device = DeviceToken::factory()->create(['user_id' => $this->user->id]);
        Sanctum::actingAs($this->user);

        $this->deleteJson('/api/app/v1/devices/'.strtoupper($device->public_id))->assertNoContent();

        expect(DeviceToken::query()->find($device->id))->toBeNull()
            ->and(AuditLog::query()->where('action', 'device.removed')->count())->toBe(1);
    });

    it('answers 404 for another user\'s device or an unknown id', function () {
        $theirs = DeviceToken::factory()->create(['user_id' => $this->other->id]);
        Sanctum::actingAs($this->user);

        $this->deleteJson('/api/app/v1/devices/'.$theirs->public_id)->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->deleteJson('/api/app/v1/devices/01j9zq4m1x2a3b4c5d6e7f8g9h')->assertNotFound();

        expect(DeviceToken::query()->find($theirs->id))->not->toBeNull();
    });

    it('requires authentication', function () {
        $device = DeviceToken::factory()->create(['user_id' => $this->user->id]);
        Auth::forgetGuards();

        $this->deleteJson('/api/app/v1/devices/'.$device->public_id)->assertUnauthorized();
    });
});

describe('the app session of a device', function () {
    beforeEach(function () {
        Mail::fake();
        $this->owner = Accounts::owner();
        // Registers [token] from a new app session; returns that session's headers.
        $this->registerFrom = function (string $token, string $session): array {
            $headers = Accounts::headers($this->owner, $session);
            $this->postJson('/api/app/v1/devices', [...$this->payload, 'token' => $token], $headers)->assertCreated();

            return $headers;
        };
    });

    it('links the device to the Sanctum token that registers it, and drops it with that token', function () {
        $headers = ($this->registerFrom)('phone-token', 'phone');

        expect(DeviceToken::query()->sole()->personal_access_token_id)->toBe(PersonalAccessToken::query()->sole()->id)
            ->and(collect(DB::select(
                "select rc.delete_rule from information_schema.referential_constraints rc
                 join information_schema.key_column_usage kcu on kcu.constraint_name = rc.constraint_name
                 where kcu.table_name = 'device_tokens' and kcu.column_name = 'personal_access_token_id'"
            ))->pluck('delete_rule')->all())->toBe(['CASCADE']);

        // Sign-out without DELETE /devices (it failed offline, say): the session takes its device.
        $this->postJson('/api/app/v1/auth/logout', [], $headers)->assertNoContent();

        expect(DeviceToken::query()->count())->toBe(0);
    });

    it('drops the devices of the other sessions on a password change and keeps this one', function () {
        ($this->registerFrom)('lost-phone-token', 'lost phone');
        $tablet = ($this->registerFrom)('tablet-token', 'tablet');

        $this->putJson('/api/app/v1/me/password', [
            'current_password' => Accounts::PASSWORD,
            'password' => Accounts::NEW_PASSWORD,
            'password_confirmation' => Accounts::NEW_PASSWORD,
        ], $tablet)->assertNoContent();

        expect(DeviceToken::query()->pluck('token')->all())->toBe(['tablet-token']);
    });

    it('drops every device of the user on a password reset', function () {
        ($this->registerFrom)('lost-phone-token', 'lost phone');
        ($this->registerFrom)('tablet-token', 'tablet');
        $stranger = DeviceToken::factory()->create();
        app(OtpCodes::class)->send($this->owner->email, OtpPurpose::PasswordReset, $this->owner);

        $this->postJson('/api/app/v1/auth/password/reset', [
            'email' => $this->owner->email,
            'code' => '123456',
            'password' => Accounts::NEW_PASSWORD,
            'password_confirmation' => Accounts::NEW_PASSWORD,
        ])->assertNoContent();

        expect(DeviceToken::query()->pluck('id')->all())->toBe([$stranger->id]);
    });

    it('re-links a device to the session that registers it again', function () {
        ($this->registerFrom)('phone-token', 'first session');
        ($this->registerFrom)('phone-token', 'second session');

        $second = PersonalAccessToken::query()->where('name', 'second session')->sole();
        PersonalAccessToken::query()->where('name', 'first session')->delete();

        expect(DeviceToken::query()->sole()->personal_access_token_id)->toBe($second->id);
    });

    it('pushes to no device whose session has expired', function () {
        $push = RecordingPushNotifier::swap();
        ($this->registerFrom)('expired-phone-token', 'phone');
        $unlinked = DeviceToken::factory()->create(['user_id' => $this->owner->id]); // registered before the link existed
        travel((int) config('sanctum.expiration') + 1)->minutes();
        ($this->registerFrom)('fresh-tablet-token', 'tablet');

        $this->owner->notifyNow(CompetitionInvitedNotification::fromPayload(SampleNotifications::payload(NotificationType::CompetitionInvited)), ['push']);

        expect($push->sent)->toHaveCount(1)
            ->and($push->sent[0]['tokens'])->toEqualCanonicalizing(['fresh-tablet-token', $unlinked->token]);
    });

    it('also honours a token\'s own expires_at', function () {
        $push = RecordingPushNotifier::swap();
        ($this->registerFrom)('phone-token', 'phone');
        PersonalAccessToken::query()->update(['expires_at' => CarbonImmutable::now()->subMinute()]);

        $this->owner->notifyNow(CompetitionInvitedNotification::fromPayload(SampleNotifications::payload(NotificationType::CompetitionInvited)), ['push']);

        expect($push->sent)->toBe([]);
    });
});

describe('devices per user', function () {
    it('keeps the device registering and the most recently seen others, up to the limit', function () {
        config(['bafo.notifications.devices.max_per_user' => 3]);
        $now = CarbonImmutable::now();
        $oldest = DeviceToken::factory()->create(['user_id' => $this->user->id, 'last_seen_at' => $now->subDays(3)]);
        $older = DeviceToken::factory()->create(['user_id' => $this->user->id, 'last_seen_at' => $now->subDays(2)]);
        $recent = DeviceToken::factory()->create(['user_id' => $this->user->id, 'last_seen_at' => $now->subDay()]);
        $theirs = DeviceToken::factory()->create(['user_id' => $this->other->id, 'last_seen_at' => $now->subDays(9)]);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/app/v1/devices', $this->payload)->assertCreated();

        expect(DeviceToken::query()->where('user_id', $this->user->id)->pluck('id')->all())
            ->toEqualCanonicalizing([$older->id, $recent->id, DeviceToken::query()->where('token', $this->payload['token'])->value('id')])
            ->and(DeviceToken::query()->whereKey([$oldest->id, $theirs->id])->pluck('id')->all())->toBe([$theirs->id]);

        // A refresh of a kept device removes nothing.
        $this->postJson('/api/app/v1/devices', [...$this->payload, 'token' => $older->token])->assertCreated();

        expect(DeviceToken::query()->where('user_id', $this->user->id)->count())->toBe(3);
    });

    it('deletes the SNS endpoints of the devices over the limit (sns driver)', function () {
        FakeSns::swap();
        Queue::fake();
        config(['bafo.notifications.devices.max_per_user' => 1]);
        DeviceToken::factory()->create(['user_id' => $this->user->id, 'sns_endpoint_arn' => FakeSns::endpoint('old')]);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/app/v1/devices', $this->payload)->assertCreated();

        expect(DeviceToken::query()->where('user_id', $this->user->id)->pluck('token')->all())->toBe([$this->payload['token']]);
        Queue::assertPushed(DeletePushEndpoints::class, fn (DeletePushEndpoints $job): bool => $job->endpointArns === [FakeSns::endpoint('old')]);
    });
});
