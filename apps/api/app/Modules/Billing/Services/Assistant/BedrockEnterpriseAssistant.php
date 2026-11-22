<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Assistant;

use Anthropic\Bedrock\MantleClient;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Messages\Message;
use App\Modules\Billing\Data\AssistantPrompt;
use Aws\Exception\CredentialsException;
use Throwable;

/**
 * «مساعد بافو» on Amazon Bedrock (`BAFO_AI_DRIVER=bedrock`), through the official PHP SDK's
 * Bedrock Mantle client: the Messages API at https://bedrock-mantle.{region}.api.aws/anthropic,
 * signed with SigV4 (service `bedrock-mantle`) by the default AWS credential chain, so the ECS
 * task role in production and no key anywhere. EnterpriseAssistantManager builds the client for
 * `bafo.ai.bedrock.region` (eu-central-1 by default: Bedrock is not offered in me-central-1).
 *
 * The shared request of ClaudeEnterpriseAssistant, sent with `$client->messages->create` (Mantle
 * has no beta namespace), with the Bedrock model id (`anthropic.claude-opus-5-5`). Without the
 * Claude API's server-side `fallbacks` (not offered on Bedrock), a refusal is a refusal: the
 * visitor gets the form fallback, exactly as when the Claude API's fallback chain also declines.
 * (The SDK's client-side RefusalFallbackMiddleware cannot stand in: it only handles requests to
 * the beta Messages surface, `?beta=true`, which the Mantle client never sends.)
 *
 * Until the account is granted the model, Bedrock answers 403 AccessDeniedException: that, an
 * unknown model, throttling, 5xx, network errors and missing AWS credentials all become
 * AssistantUnavailable (503 `assistant_unavailable`, the web shows the form). The log line carries
 * the AWS error code and request id, never the request or the response body; a 403 is logged at
 * WARNING (logLevel()), so the expected gating does not page.
 *
 * IAM: `bedrock-mantle:CreateInference` in the region, and for Anthropic (third-party) models
 * `aws-marketplace:Subscribe` and `aws-marketplace:ViewSubscriptions` under the condition
 * `aws:CalledViaLast = bedrock-mantle.amazonaws.com` (as in AmazonBedrockMantleInferenceAccess).
 */
final readonly class BedrockEnterpriseAssistant extends ClaudeEnterpriseAssistant
{
    public function __construct(
        private MantleClient $client,
        string $model,
        string $effort,
        int $maxTokens,
    ) {
        parent::__construct($model, $effort, $maxTokens);
    }

    protected function send(AssistantPrompt $prompt): Message
    {
        try {
            return $this->client->messages->create(...$this->request($prompt));
        } catch (CredentialsException $e) {
            // The credential chain found nothing (no task role, an expired profile): configuration.
            throw $this->unavailable('error', 'credentials', $e);
        }
    }

    /**
     * A 403 is logged at WARNING, not ERROR. Until AWS grants the account the model (new-account
     * gating, out of our hands and possibly for days) every visitor message gets 403
     * AccessDeniedException: as ERROR, ordinary traffic would keep the production ERROR-log alarm
     * firing and mask real errors. A missing IAM permission is a 403 too, so it is not paged
     * either: it stays findable as `reason` `auth` with `status` 403 and its `aws_error_code`.
     * Every other level is call()'s (401, 404, 400 and missing credentials stay ERROR).
     */
    protected function logLevel(string $level, string $reason, Throwable $e): string
    {
        return $e instanceof PermissionDeniedException ? 'warning' : $level;
    }

    /**
     * The AWS error code (`AccessDeniedException`, `ThrottlingException`, …) and request id.
     *
     * @return array{aws_error_code: string|null, aws_request_id: string|null}
     */
    protected function errorContext(APIException $e): array
    {
        return [
            'aws_error_code' => self::awsErrorCode($e),
            'aws_request_id' => self::identifier($e->response?->getHeaderLine('x-amzn-RequestId')),
        ];
    }

    /**
     * From the `x-amzn-ErrorType` header (`AccessDeniedException:http://internal.amazon.com/…`),
     * else the body's `__type` / `code`, else the Messages API error type (`permission_error`).
     */
    private static function awsErrorCode(APIException $e): ?string
    {
        $header = $e->response?->getHeaderLine('x-amzn-ErrorType') ?? '';

        if ($header !== '') {
            return self::identifier(explode(':', $header, 2)[0]);
        }

        $body = is_array($e->body) ? $e->body : [];

        foreach (['__type', 'code', 'Code'] as $key) {
            if (is_string($body[$key] ?? null)) {
                // `com.amazon.coral.service#AccessDeniedException` → AccessDeniedException
                $hash = strrpos($body[$key], '#');

                return self::identifier($hash === false ? $body[$key] : substr($body[$key], $hash + 1));
            }
        }

        $error = $body['error'] ?? null;

        return is_array($error) && is_string($error['type'] ?? null) ? self::identifier($error['type']) : null;
    }

    /**
     * An identifier-shaped value only, so nothing free-form from the response reaches the logs.
     */
    private static function identifier(?string $value): ?string
    {
        $value = trim((string) $value);

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\-]{0,99}$/', $value) === 1 ? $value : null;
    }
}
