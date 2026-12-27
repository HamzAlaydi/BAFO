<?php

declare(strict_types=1);

use App\Modules\Identity\Enums\OrgRole;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Actions\PruneStaleDevices;
use App\Modules\Notifications\Contracts\PushNotifier;
use App\Modules\Notifications\Data\PushMessage;
use App\Modules\Notifications\Enums\DevicePlatform;
use App\Modules\Notifications\Enums\NotificationType;
use App\Modules\Notifications\Jobs\DeletePushEndpoints;
use App\Modules\Notifications\Jobs\PublishPush;
use App\Modules\Notifications\Jobs\SyncPushEndpoint;
use App\Modules\Notifications\Models\DeviceToken;
use App\Modules\Notifications\Notifications\CompetitionInvitedNotification;
use App\Modules\Notifications\Services\NotificationRenderer;
use App\Modules\Notifications\Services\SnsPlatformEndpoints;
use App\Modules\Notifications\Services\SnsPushNotifier;
use App\Modules\Notifications\Support\SampleNotifications;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Sns\Exception\SnsException;
use Aws\Sns\SnsClient;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Tests\Support\Notifications\FakeSns;

/*
 * The `sns` push driver (Amazon SNS mobile push, FCM HTTP v1 and APNs), against the AWS SDK
 * MockHandler: endpoint registration and refresh, the published payload, clean-up of dead
 * tokens, and the platforms without an application ARN.
 */

beforeEach(function () {
    config(['logging.channels.push' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
});

/**
 * @return list<LogRecord>
 */
function snsPushLog(): array
{
    /** @var TestHandler $handler */
    $handler = Log::channel('push')->getLogger()->getHandlers()[0];

    return $handler->getRecords();
}

/**
 * @return array{type: string, notification_id: string, subject_type: string, subject_id: string, route: string}
 */
function snsPushData(): array
{
    return [
        'type' => 'competition.invited',
        'notification_id' => '01jbzq4m1x2a3b4c5d6e7f8g9h',
        'subject_type' => 'competition',
        'subject_id' => '01j9zq4m1x2a3b4c5d6e7f8g9h',
        'route' => '/competitions/01j9zq4m1x2a3b4c5d6e7f8g9h',
    ];
}

function snsPushMessage(): PushMessage
{
    return new PushMessage('دعوة إلى منافسة', 'دعتكم «شركة المصدر» إلى منافسة', snsPushData());
}

/**
 * @return array<string, mixed> the decoded `Message` of a Publish call, platform payloads decoded too
 */
function decodedSnsMessage(FakeSns $sns, int $index = 0): array
{
    $args = $sns->argumentsOf('Publish', $index);
    $message = json_decode($args['Message'], true, flags: JSON_THROW_ON_ERROR);

    foreach (['GCM', 'APNS', 'APNS_SANDBOX'] as $platform) {
        $message[$platform] = json_decode($message[$platform], true, flags: JSON_THROW_ON_ERROR);
    }

    return $message;
}

describe('registration', function () {
    it('creates the SNS endpoint after POST /devices and stores its ARN, never returning it', function () {
        $sns = FakeSns::swap();
        $user = User::factory()->withMembership(null, OrgRole::Owner)->create();
        $token = 'fcm-token-'.str_repeat('a', 140);
        $sns->expect('CreatePlatformEndpoint', ['EndpointArn' => FakeSns::endpoint('e1')])
            ->expect('GetEndpointAttributes', ['Attributes' => ['Token' => $token, 'Enabled' => 'true']]);

        Sanctum::actingAs($user);
        $this->postJson('/api/app/v1/devices', ['token' => $token, 'platform' => 'android'])
            ->assertCreated()
            ->assertJsonMissingPath('data.sns_endpoint_arn');

        expect($sns->operations())->toBe(['CreatePlatformEndpoint', 'GetEndpointAttributes'])
            ->and($sns->argumentsOf('CreatePlatformEndpoint'))->toBe(['PlatformApplicationArn' => FakeSns::FCM_APPLICATION, 'Token' => $token])
            ->and(DeviceToken::query()->sole()->sns_endpoint_arn)->toBe(FakeSns::endpoint('e1'))
            ->and($sns->pending())->toBe(0);
    });

    it('uses the APNs application for iOS tokens', function () {
        $sns = FakeSns::swap();
        $device = DeviceToken::factory()->ios()->create(['token' => str_repeat('ab', 32)]);
        $sns->expect('CreatePlatformEndpoint', ['EndpointArn' => FakeSns::endpoint('i1', FakeSns::APNS_APPLICATION)])
            ->expect('GetEndpointAttributes', ['Attributes' => ['Token' => $device->token, 'Enabled' => 'true']]);

        (new SyncPushEndpoint($device->id))->handle(app(SnsPlatformEndpoints::class));

        expect($sns->argumentsOf('CreatePlatformEndpoint')['PlatformApplicationArn'])->toBe(FakeSns::APNS_APPLICATION)
            ->and($device->refresh()->sns_endpoint_arn)->toBe(FakeSns::endpoint('i1', FakeSns::APNS_APPLICATION));
    });

    it('re-enables a disabled endpoint with the current token when the device registers again', function () {
        $sns = FakeSns::swap();
        $user = User::factory()->withMembership(null, OrgRole::Owner)->create();
        $device = DeviceToken::factory()->create(['user_id' => $user->id, 'sns_endpoint_arn' => FakeSns::endpoint('e1')]);
        $sns->expect('GetEndpointAttributes', ['Attributes' => ['Token' => $device->token, 'Enabled' => 'false']])
            ->expect('SetEndpointAttributes');

        Sanctum::actingAs($user);
        $this->postJson('/api/app/v1/devices', ['token' => $device->token, 'platform' => 'android'])->assertCreated();

        expect($sns->operations())->toBe(['GetEndpointAttributes', 'SetEndpointAttributes'])
            ->and($sns->argumentsOf('SetEndpointAttributes'))->toBe([
                'EndpointArn' => FakeSns::endpoint('e1'),
                'Attributes' => ['Token' => $device->token, 'Enabled' => 'true'],
            ]);
    });

    it('takes over the endpoint SNS already has for the token', function () {
        $sns = FakeSns::swap();
        $device = DeviceToken::factory()->create();
        $existing = FakeSns::endpoint('existing');
        $sns->fail('CreatePlatformEndpoint', 'InvalidParameter', "Invalid parameter: Token Reason: Endpoint {$existing} already exists with the same Token, but different attributes.")
            ->expect('GetEndpointAttributes', ['Attributes' => ['Token' => $device->token, 'Enabled' => 'false', 'CustomUserData' => 'x']])
            ->expect('SetEndpointAttributes');

        expect(app(SnsPlatformEndpoints::class)->sync($device))->toBe($existing)
            ->and($sns->argumentsOf('GetEndpointAttributes'))->toBe(['EndpointArn' => $existing])
            ->and($device->refresh()->sns_endpoint_arn)->toBe($existing);
    });

    it('recreates an endpoint that belongs to a replaced platform application', function () {
        $sns = FakeSns::swap();
        $device = DeviceToken::factory()->create([
            'sns_endpoint_arn' => 'arn:aws:sns:eu-central-1:123456789012:endpoint/GCM/old-app/e0',
        ]);
        $sns->expect('CreatePlatformEndpoint', ['EndpointArn' => FakeSns::endpoint('e1')])
            ->expect('GetEndpointAttributes', ['Attributes' => ['Token' => $device->token, 'Enabled' => 'true']]);

        app(SnsPlatformEndpoints::class)->sync($device);

        expect($device->refresh()->sns_endpoint_arn)->toBe(FakeSns::endpoint('e1'));
    });

    it('removes a device whose token SNS rejects', function () {
        $sns = FakeSns::swap();
        $device = DeviceToken::factory()->ios()->create(['token' => 'not-an-apns-token']);
        $sns->fail('CreatePlatformEndpoint', 'InvalidParameter', 'Invalid parameter: Token Reason: iOS device tokens must be no more than 400 hexadecimal characters');

        expect(app(SnsPlatformEndpoints::class)->sync($device))->toBeNull()
            ->and(DeviceToken::query()->whereKey($device->id)->exists())->toBeFalse()
            ->and(collect(snsPushLog())->firstWhere('message', 'push.device_removed')?->context)
            ->toBe(['device_id' => $device->public_id, 'platform' => 'ios', 'reason' => 'invalid_token']);
    });

    it('does not queue endpoint work with the log driver', function () {
        Queue::fake();
        $user = User::factory()->withMembership(null, OrgRole::Owner)->create();

        Sanctum::actingAs($user);
        $this->postJson('/api/app/v1/devices', ['token' => 'fcm-token-'.str_repeat('b', 140), 'platform' => 'android'])->assertCreated();
        $device = DeviceToken::query()->sole();
        $device->forceFill(['sns_endpoint_arn' => FakeSns::endpoint('left-over')])->save();
        $this->deleteJson('/api/app/v1/devices/'.$device->public_id)->assertNoContent();

        Queue::assertNotPushed(SyncPushEndpoint::class);
        Queue::assertNotPushed(DeletePushEndpoints::class);
    });

    it('queues the endpoint sync on the notifications queue after commit with the sns driver', function () {
        FakeSns::swap();
        Queue::fake();
        $user = User::factory()->withMembership(null, OrgRole::Owner)->create();

        Sanctum::actingAs($user);
        $this->postJson('/api/app/v1/devices', ['token' => 'fcm-token-'.str_repeat('c', 140), 'platform' => 'android'])->assertCreated();

        Queue::assertPushedOn('notifications', SyncPushEndpoint::class, fn (SyncPushEndpoint $job): bool => $job->deviceId === DeviceToken::query()->sole()->id);
    });
});

describe('publish', function () {
    it('publishes the FCM v1 and APNs payloads with the title and body in the recipient\'s language and the deep-link data', function () {
        $sns = FakeSns::swap();
        $user = User::factory()->english()->create();
        $phone = DeviceToken::factory()->create(['user_id' => $user->id, 'sns_endpoint_arn' => FakeSns::endpoint('phone')]);
        $sns->expect('Publish', ['MessageId' => 'm1']);

        $payload = SampleNotifications::payload(NotificationType::CompetitionInvited);
        $notification = CompetitionInvitedNotification::fromPayload($payload);
        $user->notifyNow($notification, ['push']);

        $renderer = app(NotificationRenderer::class);
        $title = $renderer->title(NotificationType::CompetitionInvited, $payload->params, 'en');
        $body = $renderer->body(NotificationType::CompetitionInvited, $payload->params, 'en');
        $data = [
            'type' => 'competition.invited',
            'notification_id' => (string) $notification->id,
            'subject_type' => 'competition',
            'subject_id' => $payload->subject->id,
            'route' => $payload->route,
        ];

        $args = $sns->argumentsOf('Publish');
        $message = decodedSnsMessage($sns);

        expect($args['TargetArn'])->toBe($phone->sns_endpoint_arn)
            ->and($args['MessageStructure'])->toBe('json')
            ->and($args)->not->toHaveKey('MessageAttributes')
            ->and($title)->not->toBe($renderer->title(NotificationType::CompetitionInvited, $payload->params, 'ar'))
            ->and($message['default'])->toBe($body)
            ->and($message['GCM'])->toBe(['fcmV1Message' => ['message' => [
                'notification' => ['title' => $title, 'body' => $body],
                'data' => $data,
                'android' => ['priority' => 'high', 'notification' => ['sound' => 'default']],
            ]]])
            ->and($message['APNS'])->toBe([
                'aps' => ['alert' => ['title' => $title, 'body' => $body], 'sound' => 'default'],
                'gcm.message_id' => $data['notification_id'],
                ...$data,
            ])
            ->and($message['APNS_SANDBOX'])->toBe($message['APNS'])
            // Unicode stays readable (payload size limits), the token never travels in the message.
            ->and($args['Message'])->not->toContain('\\u')
            ->and($args['Message'])->not->toContain($phone->token);
    });

    it('sends Arabic titles to an Arabic-speaking recipient', function () {
        $sns = FakeSns::swap();
        $user = User::factory()->create(['locale' => 'ar']);
        DeviceToken::factory()->create(['user_id' => $user->id, 'sns_endpoint_arn' => FakeSns::endpoint('phone')]);
        $sns->expect('Publish', ['MessageId' => 'm1']);

        $payload = SampleNotifications::payload(NotificationType::CompetitionInvited);
        $user->notifyNow(CompetitionInvitedNotification::fromPayload($payload), ['push']);

        expect(decodedSnsMessage($sns)['GCM']['fcmV1Message']['message']['notification']['title'])
            ->toBe(app(NotificationRenderer::class)->title(NotificationType::CompetitionInvited, $payload->params, 'ar'));
    });

    it('adds the APNs push type and priority for iOS endpoints', function () {
        $sns = FakeSns::swap();
        $device = DeviceToken::factory()->ios()->create(['sns_endpoint_arn' => FakeSns::endpoint('i1', FakeSns::APNS_APPLICATION)]);
        $sns->expect('Publish', ['MessageId' => 'm1']);

        app(PushNotifier::class)->send(collect([$device]), snsPushMessage());

        expect($sns->argumentsOf('Publish')['MessageAttributes'])->toBe([
            'AWS.SNS.MOBILE.APNS.PUSH_TYPE' => ['DataType' => 'String', 'StringValue' => 'alert'],
            'AWS.SNS.MOBILE.APNS.PRIORITY' => ['DataType' => 'String', 'StringValue' => '10'],
        ]);
    });

    it('creates a missing endpoint on first send', function () {
        $sns = FakeSns::swap();
        $device = DeviceToken::factory()->create(); // registered while the driver was `log`
        $sns->expect('CreatePlatformEndpoint', ['EndpointArn' => FakeSns::endpoint('e1')])
            ->expect('GetEndpointAttributes', ['Attributes' => ['Token' => $device->token, 'Enabled' => 'true']])
            ->expect('Publish', ['MessageId' => 'm1']);

        app(PushNotifier::class)->send(collect([$device]), snsPushMessage());

        expect($sns->operations())->toBe(['CreatePlatformEndpoint', 'GetEndpointAttributes', 'Publish'])
            ->and($sns->argumentsOf('Publish')['TargetArn'])->toBe(FakeSns::endpoint('e1'))
            ->and($device->refresh()->sns_endpoint_arn)->toBe(FakeSns::endpoint('e1'))
            ->and(collect(snsPushLog())->firstWhere('message', 'push.sent')?->context)->toBe([
                'type' => 'competition.invited',
                'notification_id' => snsPushData()['notification_id'],
                'device_id' => $device->public_id,
                'platform' => 'android',
            ])
            ->and(collect(snsPushLog())->firstWhere('message', 'push.queued')?->context)->toBe([
                'type' => 'competition.invited',
                'notification_id' => snsPushData()['notification_id'],
                'devices' => 1,
            ]);
    });

    it('removes the device and deletes its endpoint when SNS reports the endpoint disabled, and serves the other devices', function () {
        $sns = FakeSns::swap();
        $user = User::factory()->create();
        $dead = DeviceToken::factory()->create(['user_id' => $user->id, 'sns_endpoint_arn' => FakeSns::endpoint('dead')]);
        $alive = DeviceToken::factory()->create(['user_id' => $user->id, 'sns_endpoint_arn' => FakeSns::endpoint('alive')]);
        $sns->fail('Publish', 'EndpointDisabled', 'Endpoint is disabled')
            ->expect('DeleteEndpoint')
            ->expect('Publish', ['MessageId' => 'm2']);

        app(PushNotifier::class)->send(collect([$dead, $alive]), snsPushMessage());

        expect($sns->operations())->toBe(['Publish', 'DeleteEndpoint', 'Publish'])
            ->and($sns->argumentsOf('DeleteEndpoint'))->toBe(['EndpointArn' => FakeSns::endpoint('dead')])
            ->and($sns->argumentsOf('Publish', 1)['TargetArn'])->toBe(FakeSns::endpoint('alive'))
            ->and(DeviceToken::query()->pluck('id')->all())->toBe([$alive->id])
            ->and(collect(snsPushLog())->firstWhere('message', 'push.device_removed')?->context)
            ->toBe(['device_id' => $dead->public_id, 'platform' => 'android', 'reason' => 'endpoint_disabled']);
    });

    it('recreates an endpoint deleted in SNS and sends once more', function () {
        $sns = FakeSns::swap();
        $device = DeviceToken::factory()->create(['sns_endpoint_arn' => FakeSns::endpoint('gone')]);
        $sns->fail('Publish', 'NotFound', 'Endpoint does not exist')
            ->fail('GetEndpointAttributes', 'NotFound', 'Endpoint does not exist')
            ->expect('CreatePlatformEndpoint', ['EndpointArn' => FakeSns::endpoint('new')])
            ->expect('GetEndpointAttributes', ['Attributes' => ['Token' => $device->token, 'Enabled' => 'true']])
            ->expect('Publish', ['MessageId' => 'm1']);

        app(PushNotifier::class)->send(collect([$device]), snsPushMessage());

        expect($sns->argumentsOf('Publish', 1)['TargetArn'])->toBe(FakeSns::endpoint('new'))
            ->and($device->refresh()->sns_endpoint_arn)->toBe(FakeSns::endpoint('new'))
            ->and($sns->pending())->toBe(0);
    });

    it('logs any other SNS error without the token and goes on with the next device', function () {
        $sns = FakeSns::swap();
        $first = DeviceToken::factory()->create(['sns_endpoint_arn' => FakeSns::endpoint('a')]);
        $second = DeviceToken::factory()->create(['sns_endpoint_arn' => FakeSns::endpoint('b')]);
        $sns->fail('Publish', 'Throttled', 'Rate exceeded')
            ->expect('Publish', ['MessageId' => 'm2']);

        app(PushNotifier::class)->send(collect([$first, $second]), snsPushMessage());

        $failure = collect(snsPushLog())->firstWhere('message', 'push.failed');
        expect($failure?->context)->toBe([
            'type' => 'competition.invited',
            'notification_id' => snsPushData()['notification_id'],
            'device_id' => $first->public_id,
            'platform' => 'android',
            'error' => 'Throttled',
        ])
            ->and(DeviceToken::query()->count())->toBe(2)
            ->and(collect(snsPushLog())->where('message', 'push.sent')->pluck('context.device_id')->all())->toBe([$second->public_id])
            ->and(json_encode(array_map(static fn (LogRecord $record): array => $record->context, snsPushLog())))
            ->not->toContain($first->token)->not->toContain($second->token);
    });
});

describe('platforms without an application ARN', function () {
    it('skips iOS and web devices with one log line when only FCM is configured', function () {
        $sns = FakeSns::swap(apnsApplication: '');
        $android = DeviceToken::factory()->create(['sns_endpoint_arn' => FakeSns::endpoint('a')]);
        $ios = DeviceToken::factory()->ios()->create();
        $web = DeviceToken::factory()->create(['platform' => DevicePlatform::Web]);
        $sns->expect('Publish', ['MessageId' => 'm1']);

        app(PushNotifier::class)->send(collect([$ios, $android, $web]), snsPushMessage());

        expect($sns->operations())->toBe(['Publish'])
            ->and(collect(snsPushLog())->firstWhere('message', 'push.skipped')?->context)->toBe([
                'type' => 'competition.invited',
                'notification_id' => snsPushData()['notification_id'],
                'reason' => 'platform_not_configured',
                'platforms' => ['ios' => 1, 'web' => 1],
            ])
            ->and(DeviceToken::query()->count())->toBe(3);
    });

    it('makes no SNS call at all when no ARN is configured (push off)', function () {
        $sns = FakeSns::swap(fcmApplication: '', apnsApplication: '');
        $user = User::factory()->withMembership(null, OrgRole::Owner)->create();
        $devices = collect([
            DeviceToken::factory()->create(['user_id' => $user->id]),
            DeviceToken::factory()->ios()->create(['user_id' => $user->id]),
        ]);

        app(PushNotifier::class)->send($devices, snsPushMessage());
        Sanctum::actingAs($user);
        $this->postJson('/api/app/v1/devices', ['token' => 'fcm-token-'.str_repeat('d', 140), 'platform' => 'android'])->assertCreated();

        expect($sns->calls)->toBe([])
            ->and(collect(snsPushLog())->firstWhere('message', 'push.skipped')?->context['platforms'])->toBe(['android' => 1, 'ios' => 1])
            ->and(collect(snsPushLog())->firstWhere('message', 'push.sent'))->toBeNull()
            ->and(collect(snsPushLog())->firstWhere('message', 'push.queued'))->toBeNull();
    });
});

describe('one delivery job per device', function () {
    it('queues one encrypted, never-retried PublishPush per device on the notifications queue', function () {
        $sns = FakeSns::swap(apnsApplication: '');
        Queue::fake();
        $user = User::factory()->create();
        $phone = DeviceToken::factory()->create(['user_id' => $user->id]);
        $tablet = DeviceToken::factory()->create(['user_id' => $user->id]);
        DeviceToken::factory()->ios()->create(['user_id' => $user->id]); // no APNs application: skipped

        app(PushNotifier::class)->send(collect([$phone, $tablet, ...DeviceToken::query()->where('platform', 'ios')->get()]), snsPushMessage());

        Queue::assertPushedOn('notifications', PublishPush::class);
        Queue::assertPushed(PublishPush::class, 2);
        Queue::assertPushed(PublishPush::class, fn (PublishPush $job): bool => $job->deviceId === $phone->id
            && $job->userId === $user->id
            && $job->tries === 1
            && $job->failOnTimeout
            && $job->timeout < 60 // below the `main` supervisor timeout (config/horizon.php)
            && $job instanceof ShouldBeEncrypted
            && $job->type === 'competition.invited'
            && $job->notificationId === snsPushData()['notification_id']);
        expect($sns->calls)->toBe([]);
    });

    it('bounds every SNS call: short timeouts and two attempts', function () {
        config(['bafo.notifications.push.driver' => 'sns']);
        app()->forgetInstance(SnsPlatformEndpoints::class);

        /** @var SnsClient $client */
        $client = (fn () => $this->client)->call(app(SnsPlatformEndpoints::class));
        $attempts = 0;
        $throttled = function (CommandInterface $command) use (&$attempts): SnsException {
            $attempts++;

            return new SnsException('Rate exceeded', $command, ['code' => 'Throttling', 'response' => new Response(400)]);
        };
        $client->getHandlerList()->setHandler(new MockHandler([$throttled, $throttled, $throttled]));
        // Fake keys first in the default credential chain: the call is signed, never sent.
        $saved = [getenv('AWS_ACCESS_KEY_ID'), getenv('AWS_SECRET_ACCESS_KEY')];
        putenv('AWS_ACCESS_KEY_ID=AKIDTEST');
        putenv('AWS_SECRET_ACCESS_KEY=test-secret');

        try {
            expect($client->getCommand('Publish', ['TargetArn' => FakeSns::endpoint('a'), 'Message' => '{}'])['@http'])
                ->toBe(['connect_timeout' => 2, 'timeout' => 5])
                ->and(fn () => $client->publish(['TargetArn' => FakeSns::endpoint('a'), 'Message' => '{}']))->toThrow(SnsException::class)
                ->and($attempts)->toBe(2);
        } finally {
            putenv($saved[0] === false ? 'AWS_ACCESS_KEY_ID' : 'AWS_ACCESS_KEY_ID='.$saved[0]);
            putenv($saved[1] === false ? 'AWS_SECRET_ACCESS_KEY' : 'AWS_SECRET_ACCESS_KEY='.$saved[1]);
        }
    });

    it('publishes nothing to a device removed or taken over by another user since the push was queued', function () {
        $sns = FakeSns::swap();
        $user = User::factory()->create();
        $taken = DeviceToken::factory()->create(['user_id' => $user->id, 'sns_endpoint_arn' => FakeSns::endpoint('taken')]);
        $removed = DeviceToken::factory()->create(['user_id' => $user->id, 'sns_endpoint_arn' => FakeSns::endpoint('removed')]);
        $jobs = [
            new PublishPush($taken->id, $user->id, '{}', 'competition.invited', snsPushData()['notification_id']),
            new PublishPush($removed->id, $user->id, '{}', 'competition.invited', snsPushData()['notification_id']),
        ];
        $taken->forceFill(['user_id' => User::factory()->create()->id])->save();
        $removed->delete();

        foreach ($jobs as $job) {
            $job->handle(app(PushNotifier::class));
        }

        expect($sns->calls)->toBe([])
            ->and(collect(snsPushLog())->where('message', 'push.device_gone')->count())->toBe(2);
    });

    it('does nothing once the driver is back to log', function () {
        $sns = FakeSns::swap();
        $device = DeviceToken::factory()->create(['sns_endpoint_arn' => FakeSns::endpoint('a')]);
        config(['bafo.notifications.push.driver' => 'log']);
        app()->forgetInstance(PushNotifier::class);

        (new PublishPush($device->id, $device->user_id, '{}', 'competition.invited', snsPushData()['notification_id']))->handle(app(PushNotifier::class));

        expect($sns->calls)->toBe([]);
    });
});

describe('clean-up', function () {
    it('deletes the endpoint when the app signs out (DELETE /devices/{id})', function () {
        $sns = FakeSns::swap();
        $user = User::factory()->withMembership(null, OrgRole::Owner)->create();
        $device = DeviceToken::factory()->create(['user_id' => $user->id, 'sns_endpoint_arn' => FakeSns::endpoint('e1')]);
        $sns->expect('DeleteEndpoint');

        Sanctum::actingAs($user);
        $this->deleteJson('/api/app/v1/devices/'.$device->public_id)->assertNoContent();

        expect($sns->argumentsOf('DeleteEndpoint'))->toBe(['EndpointArn' => FakeSns::endpoint('e1')])
            ->and($sns->pending())->toBe(0);
    });

    it('deletes the endpoints of pruned devices, but not one a device uses again', function () {
        $sns = FakeSns::swap();
        $now = CarbonImmutable::now();
        DeviceToken::factory()->create(['last_seen_at' => $now->subDays(120), 'sns_endpoint_arn' => FakeSns::endpoint('stale')]);
        DeviceToken::factory()->create(['last_seen_at' => $now->subDays(100)]);
        DeviceToken::factory()->create(['last_seen_at' => $now->subDay(), 'sns_endpoint_arn' => FakeSns::endpoint('fresh')]);
        $sns->expect('DeleteEndpoint');

        expect(app(PruneStaleDevices::class)->handle($now))->toBe(2)
            ->and($sns->operations())->toBe(['DeleteEndpoint'])
            ->and($sns->argumentsOf('DeleteEndpoint'))->toBe(['EndpointArn' => FakeSns::endpoint('stale')]);

        (new DeletePushEndpoints([FakeSns::endpoint('fresh')]))->handle(app(SnsPlatformEndpoints::class));

        expect($sns->operations())->toBe(['DeleteEndpoint']);
    });

    it('logs a failed endpoint deletion and carries on', function () {
        $sns = FakeSns::swap();
        $sns->fail('DeleteEndpoint', 'AuthorizationError', 'not authorized')
            ->expect('DeleteEndpoint');

        app(SnsPlatformEndpoints::class)->delete([FakeSns::endpoint('a'), FakeSns::endpoint('b')]);

        expect($sns->operations())->toBe(['DeleteEndpoint', 'DeleteEndpoint'])
            ->and(collect(snsPushLog())->firstWhere('message', 'push.endpoint_delete_failed')?->context)->toBe(['error' => 'AuthorizationError']);
    });
});

describe('wiring', function () {
    it('selects the sns driver with PUSH_DRIVER=sns, SNS in eu-central-1 by default and no ARN (push off)', function () {
        config(['bafo.notifications.push.driver' => 'sns']);
        app()->forgetInstance(PushNotifier::class);

        $endpoints = app(SnsPlatformEndpoints::class);

        expect(app(PushNotifier::class))->toBeInstanceOf(SnsPushNotifier::class)
            ->and(config('bafo.notifications.push.sns.region'))->toBe('eu-central-1')
            ->and((fn () => $this->client->getRegion())->call($endpoints))->toBe('eu-central-1')
            ->and($endpoints->applicationArn(DevicePlatform::Android))->toBeNull()
            ->and($endpoints->applicationArn(DevicePlatform::Ios))->toBeNull();
    });
});
