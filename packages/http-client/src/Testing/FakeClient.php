<?php

declare(strict_types=1);

namespace Hydra\HttpClient\Testing;

use Hydra\HttpClient\NetworkException;
use LogicException;
use PHPUnit\Framework\Assert;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * A ClientInterface that answers from a script, in order, and keeps every
 * request it was sent. Bind it in place of the curl client:
 *
 *     $fake = new FakeClient($factory, $factory);
 *     $fake->respond(200, '{"ok":true}')->respond(404)->failNext();
 *     $container->instance(ClientInterface::class, $fake);
 *
 * A request with nothing left to answer it fails the test, naming the URL,
 * rather than inventing a response.
 */
final class FakeClient implements ClientInterface
{
    /** @var list<ResponseInterface|ClientExceptionInterface|null> null: fail with no response */
    private array $script = [];

    /** @var list<RequestInterface> */
    private array $sent = [];

    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
    ) {}

    /** @param array<string, string|list<string>> $headers */
    public function respond(int $status = 200, string $body = '', array $headers = []): self
    {
        $response = $this->responses->createResponse($status)->withBody($this->streams->createStream($body));

        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        $this->script[] = $response;

        return $this;
    }

    /** @param array<array-key, mixed> $data */
    public function respondJson(array $data, int $status = 200): self
    {
        return $this->respond($status, (string) json_encode($data, JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']);
    }

    /** The next request gets no response: a NetworkException, or the exception given. */
    public function failNext(?ClientExceptionInterface $exception = null): self
    {
        $this->script[] = $exception;

        return $this;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->sent[] = $request;

        if ($this->script === []) {
            throw new LogicException("FakeClient has no answer scripted for {$request->getMethod()} {$request->getUri()}; add one with respond() or failNext().");
        }

        $next = array_shift($this->script);

        if ($next instanceof ResponseInterface) {
            return $next;
        }

        throw $next ?? new NetworkException($request, 'a failure scripted by FakeClient');
    }

    /** @return list<RequestInterface> */
    public function sent(): array
    {
        return $this->sent;
    }

    public function assertSentCount(int $count): void
    {
        Assert::assertCount($count, $this->sent, "FakeClient was sent {$this->count()} request(s), not {$count}.");
    }

    /** Every scripted answer was asked for: a test that expected more requests than it made fails here. */
    public function assertScriptUsed(): void
    {
        Assert::assertSame([], $this->script, sprintf('FakeClient still has %d answer(s) nobody asked for.', count($this->script)));
    }

    private function count(): int
    {
        return count($this->sent);
    }
}
