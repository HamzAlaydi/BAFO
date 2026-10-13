<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Assistant;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Modules\Billing\Contracts\EnterpriseAssistant;
use App\Modules\Billing\Data\AssistantOutput;
use App\Modules\Billing\Data\AssistantPrompt;
use Illuminate\Support\Facades\Log;

/**
 * «مساعد بافو» on the Claude API, through the official PHP SDK (anthropic-ai/sdk).
 *
 * One request per visitor message (`$client->beta->messages->create`, the beta namespace for the
 * server-side refusal fallback):
 *
 *   - model `bafo.ai.model` (default claude-opus-5-5). No `thinking` parameter: Opus 5.5 always
 *     thinks adaptively (sending `disabled` is a 400); depth is `output_config.effort` (`low`).
 *     No temperature / top_p (400 on this model), no forced tool_choice, no assistant prefill.
 *   - structured output: `output_config.format` = AssistantOutputSchema (json_schema); the first
 *     text block is the JSON, decoded by AssistantOutput::fromJson().
 *   - system: AssistantInstructions (static instructions + fact sheet, `cache_control` on the last
 *     block); the top-level `cache_control` also caches the growing conversation turn by turn.
 *   - `fallbacks: "default"` with beta `server-side-fallback-2026-07-01`: a policy decline is
 *     re-run server-side on Anthropic's recommended model instead of failing the turn.
 *   - messages: the server-side transcript (user first and last, alternating). Assistant turns are
 *     replayed as their JSON text only, never with thinking blocks: with no thinking block in the
 *     history there is nothing for the preserved-thinking prefix check to reject, and the history
 *     stays byte-stable (append-only) for the prompt cache.
 *
 * A refusal, a `max_tokens` stop or output that is not the schema JSON becomes an AssistantOutput
 * failure (a friendly reply suggesting the form). API and transport errors are logged by type and
 * become AssistantUnavailable (503 to the visitor); their details never leave the server.
 */
final readonly class AnthropicEnterpriseAssistant implements EnterpriseAssistant
{
    public const string FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    public function __construct(
        private Client $client,
        private string $model,
        private string $effort,
        private int $maxTokens,
        private bool $fallbacks,
    ) {}

    public function respond(AssistantPrompt $prompt): AssistantOutput
    {
        $message = $this->send($prompt);

        if ($message->stopReason === 'refusal') {
            Log::notice('enterprise_assistant.refusal', [
                'model' => $message->model,
                'category' => $message->stopDetails?->category,
            ]);

            return AssistantOutput::failed(AssistantOutput::FAILURE_REFUSAL, $message->model);
        }

        if ($message->stopReason === 'max_tokens') {
            Log::warning('enterprise_assistant.max_tokens', ['model' => $message->model, 'max_tokens' => $this->maxTokens]);

            return AssistantOutput::failed(AssistantOutput::FAILURE_MAX_TOKENS, $message->model);
        }

        Log::info('enterprise_assistant.usage', [
            'model' => $message->model,
            'stop_reason' => $message->stopReason,
            'input_tokens' => $message->usage->inputTokens,
            'output_tokens' => $message->usage->outputTokens,
            'cache_creation_input_tokens' => $message->usage->cacheCreationInputTokens,
            'cache_read_input_tokens' => $message->usage->cacheReadInputTokens,
        ]);

        foreach ($message->content as $block) {
            if ($block instanceof BetaTextBlock) {
                return AssistantOutput::fromJson($block->text, $message->model);
            }
        }

        return AssistantOutput::failed(AssistantOutput::FAILURE_INVALID_OUTPUT, $message->model);
    }

    /**
     * @throws AssistantUnavailable
     */
    private function send(AssistantPrompt $prompt): BetaMessage
    {
        try {
            return $this->client->beta->messages->create(
                maxTokens: $this->maxTokens,
                messages: $prompt->history,
                model: $this->model,
                cacheControl: ['type' => 'ephemeral'],
                fallbacks: $this->fallbacks ? 'default' : null,
                outputConfig: [
                    'effort' => $this->effort,
                    'format' => ['type' => 'json_schema', 'schema' => AssistantOutputSchema::schema()],
                ],
                system: AssistantInstructions::system($prompt->locale),
                betas: $this->fallbacks ? [self::FALLBACK_BETA] : null,
            );
        } catch (AuthenticationException|PermissionDeniedException $e) {
            // The key is wrong, revoked or lacks access: a configuration problem, not the visitor's.
            throw $this->unavailable('error', 'auth', $e);
        } catch (BadRequestException|NotFoundException $e) {
            // Our request is invalid (unknown model, a parameter the model rejects): a bug to fix.
            throw $this->unavailable('error', 'request', $e);
        } catch (RateLimitException $e) {
            throw $this->unavailable('warning', 'rate_limited', $e);
        } catch (InternalServerException $e) {
            // 5xx, including 529 overloaded; the SDK has already retried.
            throw $this->unavailable('warning', 'server', $e);
        } catch (APIStatusException $e) {
            throw $this->unavailable('warning', 'status', $e);
        } catch (APIConnectionException $e) {
            // Network failure or timeout (APITimeoutException) after the SDK's retries.
            throw $this->unavailable('warning', 'connection', $e);
        } catch (APIException $e) {
            throw $this->unavailable('error', 'sdk', $e);
        }
    }

    private function unavailable(string $level, string $reason, APIException $e): AssistantUnavailable
    {
        // The exception class, status and API error type only: never the request (visitor data),
        // the response body or the key.
        Log::log($level, 'enterprise_assistant.api_error', [
            'reason' => $reason,
            'exception' => $e::class,
            'status' => $e instanceof APIStatusException ? $e->status : null,
            'type' => $e instanceof APIStatusException ? $e->type?->value : null,
            'model' => $this->model,
        ]);

        return new AssistantUnavailable($reason, $e);
    }
}
