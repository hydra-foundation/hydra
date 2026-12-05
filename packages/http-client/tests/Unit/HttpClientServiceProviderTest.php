<?php

declare(strict_types=1);

namespace Hydra\HttpClient\Tests\Unit;

use Hydra\Core\Testing\FakeContainer;
use Hydra\HttpClient\CurlClient;
use Hydra\HttpClient\HttpClientOptions;
use Hydra\HttpClient\HttpClientServiceProvider;
use Hydra\Nyholm\NyholmServiceProvider;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;

#[CoversClass(HttpClientServiceProvider::class)]
#[CoversClass(HttpClientOptions::class)]
final class HttpClientServiceProviderTest extends TestCase
{
    public function test_it_binds_psr18_to_the_curl_client_with_the_options_given(): void
    {
        $container = new FakeContainer;
        (new NyholmServiceProvider)->register($container);
        $options = new HttpClientOptions('App/1.0 (+https://app.test)', timeout: 5);
        (new HttpClientServiceProvider($options))->register($container);

        $this->assertInstanceOf(CurlClient::class, $container->get(ClientInterface::class));
        $this->assertSame($container->get(ClientInterface::class), $container->get(ClientInterface::class));
        $this->assertSame($options, $container->get(HttpClientOptions::class));
    }

    /** @return iterable<string, array{callable(): HttpClientOptions}> */
    public static function badOptions(): iterable
    {
        yield 'no timeout' => [fn () => new HttpClientOptions(timeout: 0)];
        yield 'no connect timeout' => [fn () => new HttpClientOptions(connectTimeout: 0)];
        yield 'negative redirects' => [fn () => new HttpClientOptions(maxRedirects: -1)];
        yield 'blank agent' => [fn () => new HttpClientOptions(' ')];
        yield 'agent with a header injected' => [fn () => new HttpClientOptions("App\r\nX-Evil: 1")];
    }

    /** @param callable(): HttpClientOptions $make */
    #[DataProvider('badOptions')]
    public function test_options_that_cannot_work_are_refused(callable $make): void
    {
        $this->expectException(InvalidArgumentException::class);

        $make();
    }
}
