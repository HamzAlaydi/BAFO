<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Assistant;

use Anthropic\Client;
use App\Modules\Billing\Contracts\EnterpriseAssistant;
use Illuminate\Contracts\Foundation\Application;

/**
 * Picks the «مساعد بافو» driver from `bafo.ai.driver`:
 *
 *   anthropic  AnthropicEnterpriseAssistant (needs ANTHROPIC_API_KEY; without it the assistant is off)
 *   fake       FakeEnterpriseAssistant
 *   disabled   (or anything else) no assistant: GET /app-config has features.enterprise_assistant
 *              = false and the endpoints answer 503 assistant_unavailable
 *
 * The Claude client (Anthropic\Client) is resolved from the container (BillingServiceProvider
 * binds it with the key and a Guzzle transport carrying the timeouts); tests swap it for one with a
 * recording transport.
 */
final readonly class EnterpriseAssistantManager
{
    public const string ANTHROPIC = 'anthropic';

    public const string FAKE = 'fake';

    public const string DISABLED = 'disabled';

    public function __construct(private Application $app) {}

    public function driverName(): string
    {
        return match (config('bafo.ai.driver')) {
            self::ANTHROPIC => $this->anthropicKey() !== '' ? self::ANTHROPIC : self::DISABLED,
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
            self::FAKE => new FakeEnterpriseAssistant,
            default => throw new AssistantUnavailable('disabled'),
        };
    }

    private function anthropicKey(): string
    {
        $key = config('bafo.ai.anthropic_key');

        return is_string($key) ? trim($key) : '';
    }
}
