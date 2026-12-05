<?php

declare(strict_types=1);

namespace Hydra\Nyholm;

use Hydra\Core\Contracts\ContainerInterface;
use Hydra\Core\Providers\ServiceProvider;
use Hydra\Http\Contracts\ServerRequestProviderInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

/**
 * Fills Hydra's PSR-7/17 seams with nyholm.
 */
final class NyholmServiceProvider extends ServiceProvider
{
    /** Every PSR-17 interface. */
    public const FACTORIES = [
        RequestFactoryInterface::class,
        ResponseFactoryInterface::class,
        ServerRequestFactoryInterface::class,
        StreamFactoryInterface::class,
        UploadedFileFactoryInterface::class,
        UriFactoryInterface::class,
    ];

    public function register(ContainerInterface $container): void
    {
        // nyholm's Psr17Factory implements every PSR-17 factory interface,
        // and each is bound to it: an app calling another service needs the
        // request and URI factories as much as the kernel needs the others.
        $container->singleton(Psr17Factory::class, fn () => new Psr17Factory);

        foreach (self::FACTORIES as $interface) {
            $container->singleton($interface, fn () => $container->get(Psr17Factory::class));
        }

        $container->singleton(ServerRequestProviderInterface::class, function () use ($container) {
            return NyholmRequestProvider::create($container->get(Psr17Factory::class));
        });
    }
}
