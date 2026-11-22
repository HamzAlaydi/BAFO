<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Assistant;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Messages\Message;
use Anthropic\Messages\TextBlock;
use App\Modules\Billing\Contracts\EnterpriseAssistant;
use App\Modules\Billing\Data\AssistantOutput;
use App\Modules\Billing\Data\AssistantPrompt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * «مساعد بافو» on Claude, whatever the platform: what AnthropicEnterpriseAssistant (the Claude
 * API) and BedrockEnterpriseAssistant (Amazon Bedrock) share. One Messages request per visitor
 * message, built by request():
 *
 *   - model: the driver's (Claude Opus 5.5 by default). No `thinking` parameter: Opus 5.5 always
 *     thinks adaptively (sending `disabled` is a 400); depth is `output_config.effort` (`low`).
 *     No temperature / top_p (400 on this model), no forced tool_choice, no assistant prefill.
 *   - structured output: `output_config.format` = AssistantOutputSchema (json_schema); the first
 *     text block is the JSON, decoded by AssistantOutput::fromJson().
 *   - system: AssistantInstructions (static instructions + fact sheet, `cache_control` on the last
 *     block); the top-level `cache_control` also caches the growing conversation turn by turn.
 *   - messages: the server-side transcript (user first and last, alternating). Assistant turns are
 *     replayed as their JSON text only, never with thinking blocks: with no thinking block in the
 *     history there is nothing for the preserved-thinking prefix check to reject, and the history
 *     stays byte-stable (append-only) for the prompt cache.
 *
 * A driver adds its platform's own parameters in send() (the Claude API: the server-side refusal
 * fallback). A refusal, a `max_tokens` stop or output that is not the schema JSON becomes an
 * AssistantOutput failure (a friendly reply suggesting the form). API and transport errors are
 * logged by type and become AssistantUnavailable (503 to the visitor); their details never leave
 * the server.
 */
abstract readonly class ClaudeEnterpriseAssistant implements EnterpriseAssistant
{
    public function __construct(
        protected string $model,
        protected string $effort,
        protected int $maxTokens,
    ) {}

    final public function respond(AssistantPrompt $prompt): AssistantOutput
    {
        $message = $this->call($prompt);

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
            if ($block instanceof BetaTextBlock || $block instanceof TextBlock) {
                return AssistantOutput::fromJson($block->text, $message->model);
            }
        }

        return AssistantOutput::failed(AssistantOutput::FAILURE_INVALID_OUTPUT, $message->model);
    }

    /**
     * Sends request(), plus the platform's own parameters, through the platform's SDK client.
     *
     * @throws APIException left to call() to classify
     * @throws AssistantUnavailable for a platform failure outside the SDK's exceptions
     */
    abstract protected function send(AssistantPrompt $prompt): Message|BetaMessage;

    /**
     * The request every platform sends, as named arguments of the SDK's `messages->create()`.
     *
     * @return array{
     *     maxTokens: int,
     *     messages: list<array{role: 'user'|'assistant', content: string}>,
     *     model: string,
     *     cacheControl: array{type: 'ephemeral'},
     *     outputConfig: array{effort: string, format: array{type: 'json_schema', schema: array<string, mixed>}},
     *     system: list<array{type: 'text', text: string, cacheControl?: array{type: 'ephemeral'}}>,
     * }
     */
    protected function request(AssistantPrompt $prompt): array
    {
        return [
            'maxTokens' => $this->maxTokens,
            'messages' => $prompt->history,
            'model' => $this->model,
            'cacheControl' => ['type' => 'ephemeral'],
            'outputConfig' => [
                'effort' => $this->effort,
                'format' => ['type' => 'json_schema', 'schema' => AssistantOutputSchema::schema()],
            ],
            'system' => AssistantInstructions::system($prompt->locale),
        ];
    }

    /**
     * Extra fields for the `enterprise_assistant.api_error` log line (a platform's own error code,
     * request id…): identifiers only, never the request, the response body or a credential.
     *
     * @return array<string, scalar|null>
     */
    protected function errorContext(APIException $e): array
    {
        return [];
    }

    /**
     * The level of the `enterprise_assistant.api_error` line: `$level` is the default for the
     * failure's class (ERROR for what we must fix, WARNING for an outage we only wait out). A
     * platform lowers it for a failure it expects and that ERROR would page on (production alarms
     * on ERROR log lines).
     */
    protected function logLevel(string $level, string $reason, Throwable $e): string
    {
        return $level;
    }

    /**
     * Logs the failure by type and returns the 503 to throw.
     */
    protected function unavailable(string $level, string $reason, Throwable $e): AssistantUnavailable
    {
        // The exception class, status and API error type only: never the request (visitor data),
        // the response body or the key.
        Log::log($this->logLevel($level, $reason, $e), 'enterprise_assistant.api_error', [
            'reason' => $reason,
            'exception' => $e::class,
            'status' => $e instanceof APIStatusException ? $e->status : null,
            'type' => $e instanceof APIStatusException ? $e->type?->value : null,
            'model' => $this->model,
            ...($e instanceof APIException ? $this->errorContext($e) : []),
        ]);

        return new AssistantUnavailable($reason, $e);
    }

    /**
     * @throws AssistantUnavailable
     */
    private function call(AssistantPrompt $prompt): Message|BetaMessage
    {
        try {
            return $this->send($prompt);
        } catch (AuthenticationException|PermissionDeniedException $e) {
            // Wrong, revoked or missing credentials, or no access to the model: a configuration
            // problem, not the visitor's.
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
}
