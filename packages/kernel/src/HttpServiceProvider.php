<?php

declare(strict_types=1);

namespace Hydra\Kernel;

use Hydra\Core\Contracts\ContainerInterface;
use Hydra\Core\Contracts\ExceptionReporterInterface;
use Hydra\Core\Contracts\KernelInterface;
use Hydra\Core\Providers\ServiceProvider;
use Hydra\Http\Contracts\EmitterInterface;
use Hydra\Http\Contracts\ErrorRendererInterface;
use Hydra\Http\Contracts\PathRedactorInterface;
use Hydra\Http\Contracts\ServerRequestProviderInterface;
use Hydra\Http\CspNonce;
use Hydra\Http\Emitter;
use Hydra\Http\HttpKernel;
use Hydra\Http\Pipeline;
use Hydra\Http\PlainTextErrorRenderer;
use Hydra\Http\Release;
use Hydra\Http\Sendfile;
use Hydra\Http\Responder;
use Hydra\Http\RouteCache;
use Hydra\Http\RouteScanner;
use Hydra\Http\Router;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Binds the framework's HTTP plumbing.
 *
 * @phpstan-import-type RouteDefinition from RouteScanner
 */
final class HttpServiceProvider extends ServiceProvider
{
    /**
     * @param list<class-string> $controllers scanned for #[Route] attributes
     * @param list<class-string> $middleware the global pipeline, outermost first
     */
    public function __construct(
        private readonly array $controllers,
        private readonly array $middleware,
        private readonly bool $routeCacheEnabled,
        private readonly string $routeCachePath,
    ) {}

    public function register(ContainerInterface $container): void
    {
        $container->singleton(EmitterInterface::class, fn () => new Emitter);

        $container->singleton(CspNonce::class, fn () => new CspNonce);

        // A default the app replaces with its own (from APP_RELEASE or its
        // commit). Bound rather than asked about: PHP-DI's has() says yes to
        // any class it could try to autowire.
        $container->singleton(Release::class, fn () => new Release(''));

        // PHP sends files until the app binds its own, with nginx and its
        // internal locations.
        $container->singleton(Sendfile::class, fn () => new Sendfile);

        $container->singleton(Responder::class, function () use ($container) {
            return new Responder(
                $container->get(ResponseFactoryInterface::class),
                $container->get(StreamFactoryInterface::class),
                $container->get(CspNonce::class),
                $container->get(Release::class),
                $container->get(Sendfile::class),
            );
        });

        $container->singleton(ErrorRendererInterface::class, function () use ($container) {
            return new PlainTextErrorRenderer($container->get(Responder::class));
        });

        $container->singleton(RouteCache::class, fn () => new RouteCache($this->routeCachePath, $this->controllers));

        $container->singleton(Router::class, function () use ($container) {
            $router = new Router($container);
            $router->loadRoutes($this->compileRoutes($container));
            return $router;
        });

        $container->singleton(PathRedactorInterface::class, fn () => $container->get(Router::class));

        $container->singleton(RequestHandlerInterface::class, function () use ($container) {
            $middleware = array_map(
                fn (string $class) => $container->get($class),
                $this->middleware,
            );

            return new Pipeline($middleware, $container->get(Router::class));
        });

        $container->singleton(KernelInterface::class, function () use ($container) {
            return new HttpKernel(
                $container->get(ServerRequestProviderInterface::class),
                $container->get(RequestHandlerInterface::class),
                $container->get(EmitterInterface::class),
                $container->bound(ExceptionReporterInterface::class)
                    ? $container->get(ExceptionReporterInterface::class)
                    : null,
            );
        });
    }

    /**
     * A cache miss falls back to a live scan rather than an empty route table,
     * so a stale or absent cache file degrades to slow, not to 404.
     *
     * @return list<RouteDefinition>
     */
    private function compileRoutes(ContainerInterface $container): array
    {
        $scan = fn (): array => (new RouteScanner)->scan($this->controllers);

        if (!$this->routeCacheEnabled) {
            return $scan();
        }

        return $container->get(RouteCache::class)->load() ?? $scan();
    }
}
