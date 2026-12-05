<?php

declare(strict_types=1);

namespace Hydra\HttpClient\Tests\Integration;

use Hydra\HttpClient\CurlClient;
use Hydra\HttpClient\HttpClientOptions;
use Hydra\HttpClient\NetworkException;
use Hydra\HttpClient\RequestException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The client against a real server: PHP's own, started once for the class
 * on a free port, with tests/Fixtures/server.php as its router.
 */
#[CoversClass(CurlClient::class)]
#[CoversClass(NetworkException::class)]
#[CoversClass(RequestException::class)]
final class CurlClientTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static string $base = '';

    private Psr17Factory $factory;

    public static function setUpBeforeClass(): void
    {
        // Ask the OS for a free port, then hand it to the server.
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        $router = dirname(__DIR__) . '/Fixtures/server.php';
        $server = proc_open([PHP_BINARY, '-S', $address, $router], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);
        self::$server = $server;
        self::$base = 'http://' . $address;

        for ($i = 0; $i < 100; $i++) {
            $socket = @stream_socket_client('tcp://' . $address, timeout: 0.05);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(20_000);
        }

        self::fail('php -S did not start on ' . $address);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
    }

    protected function setUp(): void
    {
        $this->factory = new Psr17Factory;
    }

    private function client(HttpClientOptions $options = new HttpClientOptions('HydraTest/1.0')): CurlClient
    {
        return new CurlClient($this->factory, $this->factory, $options);
    }

    /** @return array<string, mixed> */
    private static function json(string $body): array
    {
        $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    public function test_a_get_carries_the_app_s_user_agent_and_the_request_s_headers(): void
    {
        $response = $this->client()->sendRequest(
            $this->factory->createRequest('GET', self::$base . '/echo?q=a+b')->withHeader('Accept', 'application/json'),
        );

        $this->assertSame(200, $response->getStatusCode());
        $seen = self::json((string) $response->getBody());
        $this->assertSame('HydraTest/1.0', $seen['agent']);
        $this->assertSame('application/json', $seen['accept']);
        $this->assertSame('q=a+b', $seen['query']);
        $this->assertSame(['one', 'two'], $response->getHeader('X-Seen'), 'a repeated header keeps every value');
    }

    public function test_the_request_s_own_user_agent_wins(): void
    {
        $response = $this->client()->sendRequest(
            $this->factory->createRequest('GET', self::$base . '/echo')->withHeader('User-Agent', 'Mine/2'),
        );

        $this->assertSame('Mine/2', self::json((string) $response->getBody())['agent']);
    }

    public function test_a_post_sends_its_body_and_an_empty_post_still_posts(): void
    {
        $request = $this->factory->createRequest('POST', self::$base . '/echo')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($this->factory->createStream('a=1&b=2'));

        $seen = self::json((string) $this->client()->sendRequest($request)->getBody());
        $this->assertSame('POST', $seen['method']);
        $this->assertSame('a=1&b=2', $seen['body']);

        $empty = self::json((string) $this->client()->sendRequest($this->factory->createRequest('POST', self::$base . '/echo'))->getBody());
        $this->assertSame('POST', $empty['method']);
        $this->assertSame('', $empty['body']);
    }

    public function test_other_methods_are_sent_as_given(): void
    {
        $request = $this->factory->createRequest('PUT', self::$base . '/echo')->withBody($this->factory->createStream('{"x":1}'));

        $seen = self::json((string) $this->client()->sendRequest($request)->getBody());
        $this->assertSame('PUT', $seen['method']);
        $this->assertSame('{"x":1}', $seen['body']);
    }

    public function test_an_error_status_is_a_response_not_an_exception(): void
    {
        $response = $this->client()->sendRequest($this->factory->createRequest('GET', self::$base . '/missing'));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('not here', (string) $response->getBody());
    }

    public function test_a_redirect_is_followed_and_only_the_last_response_s_headers_are_kept(): void
    {
        $response = $this->client()->sendRequest($this->factory->createRequest('GET', self::$base . '/hop'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('from=hop', self::json((string) $response->getBody())['query']);
        $this->assertFalse($response->hasHeader('X-Hop'));
        $this->assertFalse($response->hasHeader('Location'));
    }

    public function test_with_redirects_off_the_redirect_itself_is_the_response(): void
    {
        $response = $this->client(new HttpClientOptions(maxRedirects: 0))
            ->sendRequest($this->factory->createRequest('GET', self::$base . '/hop'));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/echo?from=hop', $response->getHeaderLine('Location'));
    }

    public function test_a_redirect_loop_stops_at_the_limit(): void
    {
        $this->expectException(NetworkException::class);

        $this->client(new HttpClientOptions(maxRedirects: 3))->sendRequest($this->factory->createRequest('GET', self::$base . '/loop'));
    }

    public function test_a_redirect_to_another_scheme_is_refused(): void
    {
        $this->expectException(NetworkException::class);

        $this->client()->sendRequest($this->factory->createRequest('GET', self::$base . '/to-file'));
    }

    public function test_a_compressed_body_is_decoded_and_its_encoding_headers_dropped(): void
    {
        $response = $this->client()->sendRequest($this->factory->createRequest('GET', self::$base . '/gzip'));

        $this->assertSame(str_repeat('squeezed ', 100), (string) $response->getBody());
        $this->assertFalse($response->hasHeader('Content-Encoding'));
        $this->assertFalse($response->hasHeader('Content-Length'));
    }

    public function test_a_host_slower_than_the_timeout_is_no_response(): void
    {
        $started = microtime(true);

        try {
            $this->client(new HttpClientOptions(timeout: 1))->sendRequest($this->factory->createRequest('GET', self::$base . '/slow'));
            $this->fail('expected a timeout');
        } catch (NetworkException $e) {
            $this->assertLessThan(2.5, microtime(true) - $started);
            $this->assertStringStartsWith('GET 127.0.0.1 got no response: ', $e->getMessage());
            $this->assertSame('/slow', $e->getRequest()->getUri()->getPath());
        }
    }

    public function test_nothing_listening_is_no_response_and_the_message_leaves_out_the_query(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        try {
            $this->client()->sendRequest($this->factory->createRequest('GET', "http://{$address}/x?key=secret"));
            $this->fail('expected no response');
        } catch (NetworkException $e) {
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public function test_a_scheme_other_than_http_is_refused_before_anything_is_sent(): void
    {
        foreach (['file:///etc/passwd', 'gopher://example.com/', 'ftp://example.com/x'] as $url) {
            try {
                $this->client()->sendRequest($this->factory->createRequest('GET', $url));
                $this->fail("{$url} was sent");
            } catch (RequestException $e) {
                $this->assertSame(parse_url($url, PHP_URL_SCHEME), $e->getRequest()->getUri()->getScheme());
            }
        }
    }
}
