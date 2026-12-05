<?php

declare(strict_types=1);

namespace Hydra\Http;

use InvalidArgumentException;

/**
 * How Responder::file() hands a file over.
 *
 * Without nginx (the default, and the tests, and `php -S`) PHP sends the
 * bytes, answering Range requests itself.
 *
 * Behind nginx, PHP decides who may have which file and answers with an
 * X-Accel-Redirect to an `internal` location; nginx sends the bytes, ranges
 * and 304s included, and no PHP worker is held for the length of a download.
 * Only files under a directory in $locations go that way; any other file is
 * sent by PHP. Each location needs a block in the nginx config:
 *
 *     location /_sendfile/media/ { internal; alias /srv/media/; }
 *
 * with `new Sendfile(nginx: true, locations: ['/srv/media' => '/_sendfile/media'])`.
 */
final readonly class Sendfile
{
    /** @var array<string, string> directory (no trailing slash) => internal URI prefix (no trailing slash) */
    public array $locations;

    /** @param array<string, string> $locations directory => the internal URI prefix nginx serves it under */
    public function __construct(
        public bool $nginx = false,
        array $locations = [],
    ) {
        $clean = [];

        foreach ($locations as $directory => $prefix) {
            if (!str_starts_with($directory, '/') || !str_starts_with($prefix, '/')) {
                throw new InvalidArgumentException("A sendfile location maps an absolute directory to a URI path that starts with /; got \"{$directory}\" => \"{$prefix}\".");
            }

            $clean[rtrim($directory, '/')] = rtrim($prefix, '/');
        }

        $this->locations = $clean;
    }

    /**
     * The internal URI nginx serves $file under, or null when no location
     * holds it. The file's real path is what is matched, so a `..` or a
     * symlink cannot reach outside a location.
     */
    public function internalUri(string $file): ?string
    {
        if (!$this->nginx) {
            return null;
        }

        $real = realpath($file);

        if ($real === false) {
            return null;
        }

        foreach ($this->locations as $directory => $prefix) {
            $root = realpath($directory);

            if ($root === false || !str_starts_with($real, $root . '/')) {
                continue;
            }

            $relative = substr($real, strlen($root) + 1);

            return $prefix . '/' . implode('/', array_map(rawurlencode(...), explode('/', $relative)));
        }

        return null;
    }

    /**
     * The single range a Range header asks for, as [first, last] byte
     * offsets clamped to the file: null to send the whole file (no Range, a
     * unit other than bytes, a malformed one, or several ranges, which PHP
     * does not answer as multipart), false when it cannot be satisfied.
     *
     * @return array{0: int, 1: int}|false|null
     */
    public static function range(string $header, int $size): array|false|null
    {
        if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;
        }

        if ($m[1] === '') {
            // "bytes=-500": the last 500 bytes.
            if ((int) $m[2] === 0) {
                return false;
            }

            $start = max(0, $size - (int) $m[2]);
            $end = $size - 1;
        } else {
            $start = (int) $m[1];
            $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);

            if ($m[2] !== '' && (int) $m[2] < $start) {
                return null; // RFC 9110 §14.1.1: invalid, so ignored.
            }
        }

        if ($size === 0 || $start >= $size) {
            return false;
        }

        return [$start, $end];
    }
}
