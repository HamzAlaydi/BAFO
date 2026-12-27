<?php

declare(strict_types=1);

namespace Tests\Support\Platform;

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * An in-memory S3 for the AWS SDK `handler` option: objects by key, and every command with the
 * HTTP request the SDK built (validated, serialised and signed) for it. Nothing leaves the process.
 */
final class InMemoryS3
{
    /** @var array<string, string> */
    public array $objects = [];

    /** @var list<array{name: string, args: array<string, mixed>, request: RequestInterface|null}> */
    public array $requests = [];

    public function __invoke(CommandInterface $command, ?RequestInterface $request = null): PromiseInterface
    {
        $args = $command->toArray();
        $this->requests[] = ['name' => $command->getName(), 'args' => $args, 'request' => $request];
        $key = (string) ($args['Key'] ?? '');

        return match ($command->getName()) {
            'PutObject' => $this->put($key, (string) $args['Body']),
            'HeadObject' => isset($this->objects[$key])
                ? Create::promiseFor(new Result(['ContentLength' => strlen($this->objects[$key])]))
                : Create::rejectionFor($this->notFound($command)),
            'GetObject' => isset($this->objects[$key])
                ? Create::promiseFor(new Result(['Body' => Utils::streamFor($this->objects[$key]), 'ContentLength' => strlen($this->objects[$key])]))
                : Create::rejectionFor($this->notFound($command)),
            'DeleteObject' => $this->delete($key),
            'ListObjectsV2' => Create::promiseFor($this->list((string) ($args['Prefix'] ?? ''))),
            default => Create::rejectionFor(new RuntimeException('Unexpected S3 call '.$command->getName())),
        };
    }

    /**
     * @return list<array{name: string, args: array<string, mixed>, request: RequestInterface|null}>
     */
    public function calls(string $name): array
    {
        return array_values(array_filter($this->requests, fn (array $call): bool => $call['name'] === $name));
    }

    private function put(string $key, string $body): PromiseInterface
    {
        $this->objects[$key] = $body;

        return Create::promiseFor(new Result(['ETag' => '"'.md5($body).'"']));
    }

    private function list(string $prefix): Result
    {
        $keys = array_values(array_filter(array_keys($this->objects), fn (string $key): bool => str_starts_with($key, $prefix)));

        return new Result($keys === [] ? ['KeyCount' => 0] : [
            'KeyCount' => count($keys),
            'Contents' => array_map(fn (string $key): array => ['Key' => $key, 'Size' => strlen($this->objects[$key])], $keys),
        ]);
    }

    private function delete(string $key): PromiseInterface
    {
        unset($this->objects[$key]);

        return Create::promiseFor(new Result([]));
    }

    private function notFound(CommandInterface $command): AwsException
    {
        return new S3Exception('Not Found', $command, ['code' => 'NotFound', 'response' => new Response(404)]);
    }
}
