<?php

declare(strict_types=1);

namespace Hydra\HttpClient;

use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/** The request could not be sent as it is: a scheme other than http or https, or no host. */
final class RequestException extends RuntimeException implements RequestExceptionInterface
{
    public function __construct(private readonly RequestInterface $request, string $reason)
    {
        parent::__construct($reason);
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
