<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Assistant;

use Anthropic\Bedrock\MantleClient;
use Anthropic\Client;
use App\Modules\Billing\Contracts\EnterpriseAssistant;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Contracts\Foundation\Application;
use Psr\Http\Client\ClientInterface;

/**
 * Picks the «مساعد بافو» driver from `bafo.ai.driver`:
 *
 *   anthropic  AnthropicEnterpriseAssistant (needs ANTHROPIC_API_KEY; without it the assistant is off)
 *   bedrock    BedrockEnterpriseAssistant (Amazon Bedrock with the default AWS credential chain;
 *              on whenever a region and a model are configured: whether the account may call the
 *              model is only known per request, and a denial is a 503 like any other API error)
 *   fake       FakeEnterpriseAssistant
 *   disabled   (or anything else) no assistant: GET /app-config has features.enterprise_assistant
 *              = false and the endpoints answer 503 assistant_unavailable
 *
 * The Claude client (Anthropic\Client) is resolved from the container (BillingServiceProvider
 * binds it with the key and a Guzzle transport carrying the timeouts); the Bedrock client is
 * built by bedrockClient() unless the container has one. Tests swap either for one with a
 * recording transport.
 */
final readonly class EnterpriseAssistantManager
{
    public const string ANTHROPIC = 'anthropic';

    public const string BEDROCK = 'bedrock';

    public const string FAKE = 'fake';

    public const string DISABLED = 'disabled';

    public function __construct(private Application $app) {}

    public function driverName(): string
    {
        return match (config('bafo.ai.driver')) {
            self::ANTHROPIC => $this->anthropicKey() !== '' ? self::ANTHROPIC : self::DISABLED,
            self::BEDROCK => $this->bedrock('region') !== '' && $this->bedrock('model') !== '' ? self::BEDROCK : self::DISABLED,
            self::FAKE => self::FAKE,
            default => self::DISABLED,
        };
    }

    public function enabled(): bool
    {
        return $this->driverName() !== self::DISABLED;
    }

    /**
     * @throws AssistantUnavailable when the assistant is disabled
     */
    public function driver(): EnterpriseAssistant
    {
        return match ($this->driverName()) {
            self::ANTHROPIC => new AnthropicEnterpriseAssistant(
                client: $this->app->make(Client::class),
                model: (string) config('bafo.ai.model', 'claude-opus-5-5'),
                effort: (string) config('bafo.ai.effort', 'low'),
                maxTokens: (int) config('bafo.ai.max_tokens', 2000),
                fallbacks: (bool) config('bafo.ai.fallbacks', true),
            ),
            self::BEDROCK => new BedrockEnterpriseAssistant(
                client: $this->app->bound(MantleClient::class) ? $this->app->make(MantleClient::class) : $this->bedrockClient(),
                model: $this->bedrock('model'),
                effort: (string) config('bafo.ai.effort', 'low'),
                maxTokens: (int) config('bafo.ai.max_tokens', 2000),
            ),
            self::FAKE => new FakeEnterpriseAssistant,
            default => throw new AssistantUnavailable('disabled'),
        };
    }

    /**
     * The Bedrock Mantle client for `bafo.ai.bedrock.region`. No key, profile or access key is
     * passed, so the SDK signs with SigV4 from the default AWS credential chain (the ECS task role
     * in production). The SDK does not enforce timeouts itself: the transport carries them.
     */
    public function bedrockClient(?ClientInterface $transporter = null): MantleClient
    {
        $timeout = (float) config('bafo.ai.timeout_seconds', 25);

        return new MantleClient(
            awsRegion: $this->bedrock('region'),
            requestOptions: [
                'timeout' => $timeout,
                'maxRetries' => (int) config('bafo.ai.max_retries', 1),
                'transporter' => $transporter ?? new GuzzleClient([
                    'timeout' => $timeout,
                    'connect_timeout' => (float) config('bafo.ai.connect_timeout_seconds', 5),
                ]),
            ],
        );
    }

    private function anthropicKey(): string
    {
        $key = config('bafo.ai.anthropic_key');

        return is_string($key) ? trim($key) : '';
    }

    /**
     * @param  'region'|'model'  $key
     */
    private function bedrock(string $key): string
    {
        $value = config("bafo.ai.bedrock.{$key}");

        return is_string($value) ? trim($value) : '';
    }
}
