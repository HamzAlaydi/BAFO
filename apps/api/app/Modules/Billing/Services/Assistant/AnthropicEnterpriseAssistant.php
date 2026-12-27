<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Assistant;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Client;
use App\Modules\Billing\Data\AssistantPrompt;

/**
 * «مساعد بافو» on the Claude API, through the official PHP SDK (anthropic-ai/sdk).
 *
 * The shared request of ClaudeEnterpriseAssistant, sent with `$client->beta->messages->create`
 * (the beta namespace for the server-side refusal fallback): `fallbacks: "default"` with beta
 * `server-side-fallback-2026-07-01`, so a policy decline is re-run server-side on Anthropic's
 * recommended model instead of failing the turn (`bafo.ai.fallbacks`, on by default).
 */
final readonly class AnthropicEnterpriseAssistant extends ClaudeEnterpriseAssistant
{
    public const string FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    public function __construct(
        private Client $client,
        string $model,
        string $effort,
        int $maxTokens,
        private bool $fallbacks,
    ) {
        parent::__construct($model, $effort, $maxTokens);
    }

    protected function send(AssistantPrompt $prompt): BetaMessage
    {
        return $this->client->beta->messages->create(
            ...$this->request($prompt),
            fallbacks: $this->fallbacks ? 'default' : null,
            betas: $this->fallbacks ? [self::FALLBACK_BETA] : null,
        );
    }
}
