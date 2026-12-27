<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Modules\Notifications\Contracts\PushNotifier;
use App\Modules\Notifications\Services\SnsPlatformEndpoints;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\Sns\Exception\SnsException;
use Aws\Sns\SnsClient;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Amazon SNS for tests: a real `SnsClient` (parameter validation, query serialisation, signing
 * with fake credentials) whose transport is the AWS SDK `MockHandler`. Each expected call is
 * queued in order with the operation it must be; the arguments of every call are recorded.
 *
 *     $sns = FakeSns::swap();                       // PUSH_DRIVER=sns with these ARNs
 *     $sns->expect('CreatePlatformEndpoint', ['EndpointArn' => FakeSns::endpoint('a')])
 *         ->fail('Publish', 'EndpointDisabled', 'Endpoint is disabled');
 *     ...
 *     expect($sns->operations())->toBe([...])->and($sns->pending())->toBe(0);
 */
final class FakeSns
{
    public const string FCM_APPLICATION = 'arn:aws:sns:eu-central-1:123456789012:app/GCM/bafo-test-fcm';

    public const string APNS_APPLICATION = 'arn:aws:sns:eu-central-1:123456789012:app/APNS/bafo-test-apns';

    /** @var list<array{name: string, args: array<string, mixed>}> */
    public array $calls = [];

    public readonly MockHandler $handler;

    public readonly SnsClient $client;

    public function __construct()
    {
        $this->handler = new MockHandler;
        $this->client = new SnsClient([
            'version' => '2010-03-31',
            'region' => 'eu-central-1',
            'credentials' => ['key' => 'AKIDTEST', 'secret' => 'test-secret'],
            'retries' => 0,
            'handler' => $this->handler,
        ]);
    }

    /**
     * Switches the app to the `sns` push driver backed by this fake. Configure
     * `logging.channels.push` before calling it to capture the driver's log lines.
     */
    public static function swap(string $fcmApplication = self::FCM_APPLICATION, string $apnsApplication = self::APNS_APPLICATION): self
    {
        $fake = new self;

        config(['bafo.notifications.push.driver' => 'sns']);
        app()->instance(SnsPlatformEndpoints::class, new SnsPlatformEndpoints(
            $fake->client,
            $fcmApplication,
            $apnsApplication,
            Log::channel('push'),
        ));
        app()->forgetInstance(PushNotifier::class);

        return $fake;
    }

    /** An endpoint ARN under the FCM (or APNs) test application. */
    public static function endpoint(string $id, string $application = self::FCM_APPLICATION): string
    {
        return str_replace(':app/', ':endpoint/', $application).'/'.$id;
    }

    /**
     * The next call must be [operation]; it succeeds with [result].
     *
     * @param  array<string, mixed>  $result
     */
    public function expect(string $operation, array $result = []): self
    {
        $this->handler->append(function (CommandInterface $command) use ($operation, $result): Result {
            $this->record($command, $operation);

            return new Result($result);
        });

        return $this;
    }

    /** The next call must be [operation]; it fails with the SNS error [code]. */
    public function fail(string $operation, string $code, string $message = ''): self
    {
        $this->handler->append(function (CommandInterface $command) use ($operation, $code, $message): SnsException {
            $this->record($command, $operation);

            return new SnsException($message !== '' ? $message : $code, $command, ['code' => $code, 'message' => $message, 'type' => 'client']);
        });

        return $this;
    }

    /**
     * @return list<string> the operations called so far, in order
     */
    public function operations(): array
    {
        return array_map(static fn (array $call): string => $call['name'], $this->calls);
    }

    /**
     * @return array<string, mixed> the arguments of the [index]-th call of [operation]
     */
    public function argumentsOf(string $operation, int $index = 0): array
    {
        $calls = array_values(array_filter($this->calls, static fn (array $call): bool => $call['name'] === $operation));

        return $calls[$index]['args'] ?? throw new RuntimeException("No {$operation} call #{$index}.");
    }

    /** Expected calls that were not made. */
    public function pending(): int
    {
        return count($this->handler);
    }

    private function record(CommandInterface $command, string $expected): void
    {
        if ($command->getName() !== $expected) {
            throw new RuntimeException("Expected the SNS call {$expected}, got {$command->getName()}.");
        }

        $this->calls[] = [
            'name' => $command->getName(),
            'args' => array_filter($command->toArray(), static fn (string $key): bool => ! str_starts_with($key, '@'), ARRAY_FILTER_USE_KEY),
        ];
    }
}
