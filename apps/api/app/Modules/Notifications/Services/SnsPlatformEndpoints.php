<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Modules\Notifications\Enums\DevicePlatform;
use App\Modules\Notifications\Models\DeviceToken;
use Aws\Exception\AwsException;
use Aws\Sns\Exception\SnsException;
use Aws\Sns\SnsClient;
use Psr\Log\LoggerInterface;

/**
 * The Amazon SNS platform endpoints of device tokens (the `sns` push driver).
 *
 * One endpoint per token, under the platform application of its platform: FCM (`GCM`, HTTP v1)
 * for Android, APNs for iOS. A platform without an application ARN has no endpoints; web tokens
 * never have one. The endpoint ARN is kept on the token row (`device_tokens.sns_endpoint_arn`).
 *
 * `sync()` follows the AWS registration flow: create the endpoint when the row has none (an
 * existing endpoint for the same token is reused), then read its attributes and, when the token
 * differs or the endpoint is disabled, set the token and enable it. A token SNS rejects removes the
 * row. Tokens and credentials are never logged.
 */
final readonly class SnsPlatformEndpoints
{
    /** CreatePlatformEndpoint's answer when an endpoint with this token exists with other attributes. */
    private const string EXISTING_ENDPOINT = '/Endpoint (arn:aws[^ ]+) already exists with the same [Tt]oken/';

    public function __construct(
        private SnsClient $client,
        private string $fcmApplicationArn,
        private string $apnsApplicationArn,
        private LoggerInterface $log,
    ) {}

    /**
     * The platform application of the platform, or null when none is configured.
     */
    public function applicationArn(DevicePlatform $platform): ?string
    {
        $arn = match ($platform) {
            DevicePlatform::Android => $this->fcmApplicationArn,
            DevicePlatform::Ios => $this->apnsApplicationArn,
            DevicePlatform::Web => '',
        };

        return $arn === '' ? null : $arn;
    }

    /**
     * The endpoint to publish to: the stored one when it belongs to the current platform
     * application, otherwise a new or refreshed one (`sync()`). Null when the platform has no
     * application or SNS rejected the token (the row is then removed).
     */
    public function endpointFor(DeviceToken $device): ?string
    {
        $application = $this->applicationArn($device->platform);

        if ($application === null) {
            return null;
        }

        $stored = $device->sns_endpoint_arn;

        return $stored !== null && self::belongsTo($stored, $application) ? $stored : $this->sync($device);
    }

    /**
     * Creates or refreshes the endpoint of the device and stores its ARN on the row.
     *
     * @throws SnsException on any other SNS error (throttling, permissions, network)
     */
    public function sync(DeviceToken $device): ?string
    {
        $application = $this->applicationArn($device->platform);

        if ($application === null) {
            return null;
        }

        $stored = $device->sns_endpoint_arn;
        $arn = $stored !== null && self::belongsTo($stored, $application) ? $stored : null;

        try {
            $arn ??= $this->create($application, $device->token);
            $attributes = $this->attributes($arn);

            if ($attributes === null) {
                // Deleted in SNS since it was stored: create it again.
                $arn = $this->create($application, $device->token);
                $attributes = $this->attributes($arn) ?? [];
            }

            if (($attributes['Token'] ?? null) !== $device->token || ($attributes['Enabled'] ?? null) !== 'true') {
                $this->client->setEndpointAttributes([
                    'EndpointArn' => $arn,
                    'Attributes' => ['Token' => $device->token, 'Enabled' => 'true'],
                ]);
            }
        } catch (SnsException $exception) {
            if (self::rejectsToken($exception)) {
                $this->forget($device, 'invalid_token');

                return null;
            }

            throw $exception;
        }

        if ($device->sns_endpoint_arn !== $arn) {
            $device->sns_endpoint_arn = $arn;
            $device->save();
        }

        return $arn;
    }

    /**
     * Publishes a message (an `SnsPushPayload`) to one endpoint.
     *
     * @throws SnsException
     */
    public function publish(DevicePlatform $platform, string $endpointArn, string $message): void
    {
        $arguments = [
            'TargetArn' => $endpointArn,
            'MessageStructure' => 'json',
            'Message' => $message,
        ];

        if ($platform === DevicePlatform::Ios) {
            $arguments['MessageAttributes'] = [
                'AWS.SNS.MOBILE.APNS.PUSH_TYPE' => ['DataType' => 'String', 'StringValue' => 'alert'],
                'AWS.SNS.MOBILE.APNS.PRIORITY' => ['DataType' => 'String', 'StringValue' => '10'],
            ];
        }

        $this->client->publish($arguments);
    }

    /**
     * Removes a device whose token no longer works: the row, then its endpoint.
     */
    public function forget(DeviceToken $device, string $reason): void
    {
        $endpoint = $device->sns_endpoint_arn;

        $device->delete();

        $this->log->info('push.device_removed', [
            'device_id' => $device->public_id,
            'platform' => $device->platform->value,
            'reason' => $reason,
        ]);

        if ($endpoint !== null) {
            $this->delete([$endpoint]);
        }
    }

    /**
     * Deletes endpoints (best effort: DeleteEndpoint is idempotent; a failure is logged).
     *
     * @param  list<string>  $endpointArns
     */
    public function delete(array $endpointArns): void
    {
        foreach (array_unique($endpointArns) as $arn) {
            try {
                $this->client->deleteEndpoint(['EndpointArn' => $arn]);
            } catch (AwsException $exception) {
                $this->log->warning('push.endpoint_delete_failed', [
                    'error' => $exception->getAwsErrorCode() ?? 'unknown',
                ]);
            }
        }
    }

    private function create(string $application, string $token): string
    {
        try {
            $result = $this->client->createPlatformEndpoint([
                'PlatformApplicationArn' => $application,
                'Token' => $token,
            ]);
        } catch (SnsException $exception) {
            if ($exception->getAwsErrorCode() === 'InvalidParameter'
                && preg_match(self::EXISTING_ENDPOINT, (string) $exception->getAwsErrorMessage(), $match) === 1) {
                return $match[1];
            }

            throw $exception;
        }

        $arn = $result['EndpointArn'] ?? null;

        return is_string($arn) && $arn !== ''
            ? $arn
            : throw new SnsException('CreatePlatformEndpoint returned no EndpointArn.', $this->client->getCommand('CreatePlatformEndpoint'));
    }

    /**
     * @return array<string, string>|null null when the endpoint does not exist
     */
    private function attributes(string $endpointArn): ?array
    {
        try {
            $result = $this->client->getEndpointAttributes(['EndpointArn' => $endpointArn]);
        } catch (SnsException $exception) {
            if ($exception->getAwsErrorCode() === 'NotFound') {
                return null;
            }

            throw $exception;
        }

        $attributes = [];

        foreach ((array) ($result['Attributes'] ?? []) as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $attributes[$name] = $value;
            }
        }

        return $attributes;
    }

    /**
     * Whether the endpoint was created under the application: `...:app/GCM/bafo` owns
     * `...:endpoint/GCM/bafo/<id>`. A replaced platform application gets new endpoints.
     */
    private static function belongsTo(string $endpoint, string $application): bool
    {
        return str_starts_with($endpoint, str_replace(':app/', ':endpoint/', $application).'/');
    }

    /**
     * SNS refused the token itself (malformed, wrong platform), not the request.
     */
    public static function rejectsToken(AwsException $exception): bool
    {
        $message = (string) $exception->getAwsErrorMessage();

        return $exception->getAwsErrorCode() === 'InvalidParameter'
            && str_contains($message, 'Token')
            && ! str_contains($message, 'already exists');
    }
}
