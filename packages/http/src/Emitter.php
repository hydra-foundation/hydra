<?php

declare(strict_types=1);

namespace Hydra\Http;

use Hydra\Http\Contracts\EmitterInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The SAPI emitter: header() and echo, which is everything a PHP-FPM or CLI
 * server request needs and the reason this is the one class the kernel cannot
 * test end to end.
 */
final class Emitter implements EmitterInterface
{
    public const CHUNK = 65536;

    /** @var \Closure(string, bool, int=): void */
    private readonly \Closure $header;

    /** @param (\Closure(string, bool, int=): void)|null $header stands in for header() where no SAPI records it */
    public function __construct(?\Closure $header = null)
    {
        $this->header = $header ?? header(...);
    }

    public function emit(ResponseInterface $response): void
    {
        // If output has already begun, the status line and headers are lost and
        // PHP would only emit "headers already sent" warnings. Fail loudly with
        // the culprit's location instead of corrupting the response.
        if (headers_sent($file, $line)) {
            throw new \RuntimeException("Cannot emit response: headers already sent in {$file}:{$line}.");
        }

        ($this->header)(sprintf(
            'HTTP/%s %d %s',
            $response->getProtocolVersion(),
            $response->getStatusCode(),
            $response->getReasonPhrase()
        ), true, $response->getStatusCode());

        foreach ($response->getHeaders() as $name => $values) {
            // Replace on a name's first value and append after it. The
            // response is the authority on a header it sets, including over
            // one PHP set on its own -- session_start()'s cache limiter is the
            // one that bites, since it makes every response uncacheable and no
            // amount of withHeader() can say otherwise. Appending from the
            // second value on is what keeps a name that legitimately repeats,
            // Set-Cookie above all, from losing all but its last.
            $replace = true;

            foreach ($values as $value) {
                ($this->header)("{$name}: {$value}", $replace);
                $replace = false;
            }
        }

        // In chunks, from the start: a file sent by Responder::file() is
        // never read into memory whole, and a client that went away stops
        // the reading.
        $body = $response->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        if (!$body->isReadable()) {
            echo $body;

            return;
        }

        while (!$body->eof()) {
            $chunk = $body->read(self::CHUNK);

            if ($chunk === '') {
                break;
            }

            echo $chunk;

            if (connection_aborted() === 1) {
                break;
            }
        }
    }
}
