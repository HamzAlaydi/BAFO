<?php

declare(strict_types=1);

namespace Tests\Support\Billing;

use Anthropic\Bedrock\MantleClient;
use Anthropic\Client;
use App\Modules\Billing\Services\Assistant\EnterpriseAssistantManager;
use Closure;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * A PSR-18 transport for the Anthropic SDK in tests: records every request the SDK sends and
 * answers from a queue, so the real AnthropicEnterpriseAssistant (`install()`) or
 * BedrockEnterpriseAssistant (`installBedrock()`) runs end to end without a key, AWS or the
 * network.
 */
final class RecordingAnthropicTransport implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<ResponseInterface|Closure(RequestInterface): ResponseInterface> */
    private array $queue = [];

    /**
     * Binds an Anthropic client on this transport (a dummy key, no retries) and turns the
     * anthropic driver on.
     */
    public static function install(): self
    {
        $transport = new self;

        config(['bafo.ai.driver' => 'anthropic', 'bafo.ai.anthropic_key' => 'sk-ant-test-not-a-real-key']);
        app()->instance(Client::class, new Client(
            apiKey: 'sk-ant-test-not-a-real-key',
            baseUrl: 'https://api.anthropic.test',
            requestOptions: ['transporter' => $transport, 'maxRetries' => 0],
        ));

        return $transport;
    }

    /**
     * Turns the bedrock driver on and binds the Mantle client EnterpriseAssistantManager builds
     * (region from config, default AWS credential chain) on this transport, without retries. The
     * caller provides credentials to the chain (test AWS_* environment variables) or binds its own
     * client.
     */
    public static function installBedrock(): self
    {
        $transport = new self;

        config(['bafo.ai.driver' => 'bedrock', 'bafo.ai.max_retries' => 0]);
        app()->instance(MantleClient::class, app(EnterpriseAssistantManager::class)->bedrockClient($transport));

        return $transport;
    }

    /**
     * @param  ResponseInterface|Closure(RequestInterface): ResponseInterface  ...$responses
     */
    public function queue(ResponseInterface|Closure ...$responses): self
    {
        array_push($this->queue, ...$responses);

        return $this;
    }

    /**
     * A structured-output turn: {"reply", "fields", "stage"} as the first text block.
     *
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $overrides  top-level message keys (stop_reason, content, …)
     */
    public function queueTurn(string $reply, array $fields = [], string $stage = 'collecting', array $overrides = []): self
    {
        $text = json_encode(['reply' => $reply, 'fields' => self::fields($fields), 'stage' => $stage], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $this->queue(self::message([
            'content' => [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'test-signature'],
                ['type' => 'text', 'text' => $text],
            ],
            ...$overrides,
        ]));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function message(array $overrides = []): ResponseInterface
    {
        return new Response(200, ['content-type' => 'application/json'], json_encode([
            'id' => 'msg_test',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-opus-5-5',
            'content' => [],
            'stop_reason' => 'end_turn',
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 1200, 'output_tokens' => 80, 'cache_read_input_tokens' => 1000, 'cache_creation_input_tokens' => 0],
            ...$overrides,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public static function error(int $status, string $type, string $message = 'upstream detail that must not leak'): ResponseInterface
    {
        return new Response($status, ['content-type' => 'application/json'], json_encode([
            'type' => 'error',
            'error' => ['type' => $type, 'message' => $message],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * An AWS-style error: the code in `x-amzn-ErrorType` (Bedrock's REST services) or, with
     * `$inBody`, as the body's `__type` (the AWS JSON protocol), and a request id.
     */
    public static function awsError(int $status, string $code, bool $inBody = false, string $message = 'upstream detail that must not leak'): ResponseInterface
    {
        $headers = ['content-type' => 'application/json', 'x-amzn-RequestId' => 'test-aws-request-id'];

        if (! $inBody) {
            $headers['x-amzn-ErrorType'] = $code.':http://internal.amazon.com/coral/com.amazon.bedrock/';
        }

        return new Response($status, $headers, json_encode(
            $inBody ? ['__type' => 'com.amazon.coral.service#'.$code, 'message' => $message] : ['message' => $message],
            JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * Every schema field, null unless given.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function fields(array $fields = []): array
    {
        return [
            'company_name' => null, 'contact_name' => null, 'email' => null, 'phone' => null,
            'procurement_staff_count' => null, 'users_count' => null, 'procurement_value' => null,
            'procurement_value_period' => null, 'erp' => null, 'erp_other' => null, 'active_suppliers_count' => null,
            'approved_suppliers_count' => null, 'budget' => null, 'timeline' => null, 'message' => null,
            ...$fields,
        ];
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue) ?? throw new RuntimeException('No queued Anthropic response.');

        return $next instanceof Closure ? $next($request) : $next;
    }

    /**
     * The JSON body of the n-th request (default: the last).
     *
     * @return array<string, mixed>
     */
    public function body(?int $index = null): array
    {
        $request = $this->requests[$index ?? array_key_last($this->requests)] ?? throw new RuntimeException('No request was sent.');
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

        return is_array($body) ? $body : [];
    }
}
