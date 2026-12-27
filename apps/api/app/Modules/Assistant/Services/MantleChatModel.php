<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Services;

use App\Modules\Assistant\Contracts\ChatModel;
use Aws\Credentials\CredentialProvider;
use Aws\Credentials\CredentialsInterface;
use Aws\Signature\SignatureV4;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An open model on Amazon Bedrock Mantle through its OpenAI-compatible chat completions endpoint
 * (`POST https://bedrock-mantle.{region}.api.aws/v1/chat/completions`), signed with SigV4 for the
 * `bedrock-mantle` service from the default AWS credential chain: the ECS task role in
 * production (IAM `bedrock-mantle:CreateInference`), the developer's profile locally.
 *
 * No content is logged: only the model, the token usage and, on failure, the HTTP status and the
 * AWS error code.
 */
final class MantleChatModel implements ChatModel
{
    private ?CredentialsInterface $credentials = null;

    public function __construct(
        private readonly string $region,
        private readonly string $model,
        private readonly int $maxTokens,
        private readonly float $temperature,
        private readonly ClientInterface $http,
        /** @var (callable(): PromiseInterface)|null */
        private readonly mixed $credentialProvider = null,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            region: (string) config('bafo.assistant.mantle.region', 'eu-central-1'),
            model: (string) config('bafo.assistant.mantle.model'),
            maxTokens: (int) config('bafo.assistant.max_tokens', 1200),
            temperature: (float) config('bafo.assistant.temperature', 0.3),
            http: new Client([
                'timeout' => (float) config('bafo.assistant.mantle.timeout_seconds', 40),
                'connect_timeout' => (float) config('bafo.assistant.mantle.connect_timeout_seconds', 5),
                'http_errors' => false,
            ]),
        );
    }

    public function complete(array $messages, array $tools, ?float $timeoutSeconds = null): array
    {
        $body = [
            'model' => $this->model,
            'messages' => $messages,
            'max_tokens' => $this->maxTokens,
            'temperature' => $this->temperature,
        ];

        if ($tools !== []) {
            $body['tools'] = $tools;
            $body['tool_choice'] = 'auto';
        }

        $request = new Request(
            'POST',
            "https://bedrock-mantle.{$this->region}.api.aws/v1/chat/completions",
            ['content-type' => 'application/json', 'accept' => 'application/json'],
            json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );

        try {
            $signed = (new SignatureV4('bedrock-mantle', $this->region))->signRequest($request, $this->credentials());
            $response = $this->http->send($signed, $timeoutSeconds !== null ? ['timeout' => max(1.0, $timeoutSeconds)] : []);
        } catch (GuzzleException $e) {
            Log::warning('assistant.model_unreachable', ['model' => $this->model, 'error' => $e->getMessage()]);

            throw new AssistantUnavailable('connection', $e);
        } catch (Throwable $e) {
            Log::error('assistant.model_credentials', ['model' => $this->model, 'error' => $e->getMessage()]);

            throw new AssistantUnavailable('credentials', $e);
        }

        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true);
        $data = is_array($decoded) ? $decoded : [];

        if ($status < 200 || $status >= 300) {
            Log::warning('assistant.model_error', [
                'model' => $this->model,
                'status' => $status,
                'aws_error_code' => $response->getHeaderLine('x-amzn-ErrorType') ?: (is_array($data['error'] ?? null) ? ($data['error']['type'] ?? null) : null),
            ]);

            throw new AssistantUnavailable('http_'.$status);
        }

        $message = $data['choices'][0]['message'] ?? null;

        if (! is_array($message)) {
            Log::warning('assistant.model_invalid_response', ['model' => $this->model]);

            throw new AssistantUnavailable('invalid_response');
        }

        if (is_array($data['usage'] ?? null)) {
            Log::info('assistant.usage', [
                'model' => $this->model,
                'input_tokens' => $data['usage']['prompt_tokens'] ?? null,
                'output_tokens' => $data['usage']['completion_tokens'] ?? null,
            ]);
        }

        $calls = [];

        foreach (is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [] as $call) {
            $name = $call['function']['name'] ?? null;

            if (! is_string($name) || $name === '') {
                continue;
            }

            $arguments = $call['function']['arguments'] ?? '{}';

            $calls[] = [
                'id' => is_string($call['id'] ?? null) && $call['id'] !== '' ? $call['id'] : 'call_'.count($calls),
                'name' => $name,
                'arguments' => is_string($arguments) ? $arguments : (string) json_encode($arguments),
            ];
        }

        $content = $message['content'] ?? null;

        return [
            'content' => is_string($content) ? $content : null,
            'tool_calls' => $calls,
        ];
    }

    private function credentials(): CredentialsInterface
    {
        if ($this->credentials !== null && ! $this->credentials->isExpired()) {
            return $this->credentials;
        }

        $provider = $this->credentialProvider ?? CredentialProvider::defaultProvider();

        /** @var CredentialsInterface $credentials */
        $credentials = $provider()->wait();

        return $this->credentials = $credentials;
    }
}
