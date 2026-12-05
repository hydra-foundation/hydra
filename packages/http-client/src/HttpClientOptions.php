<?php

declare(strict_types=1);

namespace Hydra\HttpClient;

use InvalidArgumentException;

/**
 * How the client behaves for every request it sends.
 *
 * The User-Agent should name the app and where to reach its owner: public
 * APIs such as MusicBrainz ask for one, and block callers without it. A
 * request's own User-Agent header wins over this one.
 *
 * The timeouts are short because the usual caller is a queued job, and a
 * hung host should cost that job one failed attempt, not a worker.
 */
final readonly class HttpClientOptions
{
    public function __construct(
        public string $userAgent = 'Hydra',
        public int $timeout = 20,
        public int $connectTimeout = 10,
        public int $maxRedirects = 5,
    ) {
        if ($timeout < 1 || $connectTimeout < 1) {
            throw new InvalidArgumentException("An HTTP client timeout is at least a second; got {$timeout} (connect {$connectTimeout}).");
        }

        if ($maxRedirects < 0) {
            throw new InvalidArgumentException("maxRedirects is 0 (follow none) or more; got {$maxRedirects}.");
        }

        if (trim($userAgent) === '' || preg_match('/[\r\n]/', $userAgent) === 1) {
            throw new InvalidArgumentException('The User-Agent is one line of text naming the app, such as "Soprano/1.0 (+https://example.com)".');
        }
    }
}
