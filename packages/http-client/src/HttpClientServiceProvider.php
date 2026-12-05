<?php

declare(strict_types=1);

namespace Hydra\HttpClient;

use Hydra\Core\Contracts\ContainerInterface;
use Hydra\Core\Providers\ServiceProvider;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Binds PSR-18's ClientInterface to the curl client. Needs the PSR-17
 * factories bound, as hydrakit/nyholm's provider does.
 */
final class HttpClientServiceProvider extends ServiceProvider
{
    public function __construct(private readonly HttpClientOptions $options = new HttpClientOptions) {}

    public function register(ContainerInterface $container): void
    {
        $container->singleton(HttpClientOptions::class, fn () => $this->options);

        $container->singleton(ClientInterface::class, fn () => new CurlClient(
            $container->get(ResponseFactoryInterface::class),
            $container->get(StreamFactoryInterface::class),
            $this->options,
        ));
    }
}
