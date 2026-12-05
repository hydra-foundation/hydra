<?php

declare(strict_types=1);

namespace Hydra\HttpClient;

use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * No response came back: the host did not resolve or answer, the connection
 * dropped, or the timeout passed. A response with an error status is not
 * this; it is a response. Thrown from a queued job, it is a failed attempt
 * the queue tries again.
 */
final class NetworkException extends RuntimeException implements NetworkExceptionInterface
{
    public function __construct(private readonly RequestInterface $request, string $reason)
    {
        // The host, not the whole URL: a query string can carry a key.
        parent::__construct(sprintf('%s %s got no response: %s', $request->getMethod(), $request->getUri()->getHost(), $reason));
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
