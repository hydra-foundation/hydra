<?php

declare(strict_types=1);

namespace Hydra\HttpClient;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * A PSR-18 client on curl.
 *
 * Only http and https, for the request and every redirect: a redirect to
 * file:// or gopher:// from a host the app does not control is refused.
 * Redirects are followed up to the options' limit, and the response is the
 * last one's. Compressed responses are decoded.
 *
 * An error status is a response like any other (PSR-18); only no response
 * at all throws, as a NetworkException.
 */
final class CurlClient implements ClientInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        private readonly HttpClientOptions $options = new HttpClientOptions,
    ) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $uri = $request->getUri();

        if (!in_array(strtolower($uri->getScheme()), ['http', 'https'], true) || $uri->getHost() === '') {
            throw new RequestException($request, "Only http and https URLs with a host can be sent; got \"{$uri->getScheme()}://{$uri->getHost()}\".");
        }

        $headers = [];

        foreach ($request->getHeaders() as $name => $values) {
            $headers[] = $name . ': ' . implode(', ', $values);
        }

        // Without this curl sends "Expect: 100-continue" with a large body
        // and waits a second for an answer many servers never give.
        $headers[] = 'Expect:';

        $body = (string) $request->getBody();
        $responseHeaders = [];
        $curl = curl_init((string) $uri);

        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $request->getMethod(),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => $request->getHeaderLine('User-Agent') ?: $this->options->userAgent,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $this->options->maxRedirects > 0,
            CURLOPT_MAXREDIRS => $this->options->maxRedirects,
            CURLOPT_PROTOCOLS_STR => 'http,https',
            CURLOPT_REDIR_PROTOCOLS_STR => 'http,https',
            CURLOPT_CONNECTTIMEOUT => $this->options->connectTimeout,
            CURLOPT_TIMEOUT => $this->options->timeout,
            CURLOPT_HTTP_VERSION => match ($request->getProtocolVersion()) {
                '1.0' => CURL_HTTP_VERSION_1_0,
                '2', '2.0' => CURL_HTTP_VERSION_2_0,
                default => CURL_HTTP_VERSION_1_1,
            },
            // Every encoding curl can decode, and decoded before the body is read.
            CURLOPT_ENCODING => '',
            // Each response in a redirect chain starts its headers again;
            // only the last one's are kept.
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $responseHeaders = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[trim($name)][] = trim($value);
                }

                return strlen($line);
            },
        ] + ($body !== '' || $request->getMethod() === 'POST' ? [CURLOPT_POSTFIELDS => $body] : []));

        $content = curl_exec($curl);

        if (!is_string($content)) {
            throw new NetworkException($request, curl_error($curl));
        }

        $response = $this->responses
            ->createResponse((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE))
            ->withBody($this->streams->createStream($content));

        foreach ($responseHeaders as $name => $values) {
            // The body is already decoded and its length is what it is now.
            if (in_array(strtolower($name), ['content-encoding', 'content-length', 'transfer-encoding'], true)) {
                continue;
            }

            $response = $response->withHeader($name, $values);
        }

        return $response;
    }
}
