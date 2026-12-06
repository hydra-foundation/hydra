<?php

declare(strict_types=1);

namespace Hydra\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Builds common PSR-7 responses from the PSR-17 factories
 */
final class Responder
{
    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        /**
         * OPTIONAL, and last, so an application with no policy in front of it
         * builds a Responder the way it always did. Without one the directive
         * elements below carry no nonce, which is correct: there is nothing for
         * them to be vouched against.
         */
        private readonly ?CspNonce $nonce = null,
        /**
         * OPTIONAL, for the same reason: mixed into every ETag so a deploy
         * makes every page new, and saying whether to answer 304s at all.
         */
        private readonly ?Release $release = null,
        /**
         * OPTIONAL: how file() hands a file over. Without one PHP sends it.
         */
        private readonly Sendfile $sendfile = new Sendfile,
    ) {}

    public function text(string $body, int|Status $status = Status::Ok): ResponseInterface
    {
        return $this->make($body, $status, 'text/plain; charset=utf-8');
    }

    public function html(string $body, int|Status $status = Status::Ok): ResponseInterface
    {
        return $this->make($body, $status, 'text/html; charset=utf-8');
    }

    /** A sitemap or a feed: application/xml, or the type given, in UTF-8. */
    public function xml(string $body, string $contentType = 'application/xml', int|Status $status = Status::Ok): ResponseInterface
    {
        return $this->make($body, $status, $contentType . '; charset=utf-8');
    }

    public function json(mixed $data, int|Status $status = Status::Ok): ResponseInterface
    {
        $body = json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        return $this->make($body, $status, 'application/json');
    }

    /**
     * One page of a list as JSON: the items under `data`, the counts under
     * `meta`, and `links` to the first, previous, next and last pages, which
     * are also sent as an RFC 8288 `Link` header.
     *
     * The links are the request's own path and query string with `page`
     * replaced, so filters carry over as the client sent them. `per_page` is
     * carried only if the client sent one, and then as the size actually used.
     * They are relative on purpose: an absolute link would have to trust the
     * Host header, and a forged one would be echoed back in every link.
     *
     * A page past the end is still a 200, with no items, and its `prev` leads
     * back to the last page.
     *
     * @param Paginated<mixed> $page
     */
    public function paginated(Paginated $page, ServerRequestInterface $request): ResponseInterface
    {
        $number = $page->paging->page;
        $last = $page->pages();
        $perPage = $page->paging->perPage;
        $link = static function (int $to) use ($request, $perPage): string {
            $query = $request->getQueryParams();

            // As paged, not as asked: ?per_page=5000 on a list capped at 100
            // links onward with 100, so every link agrees with meta.
            if (array_key_exists('per_page', $query)) {
                $query['per_page'] = $perPage;
            }

            unset($query['page']);
            $query['page'] = $to;

            return $request->getUri()->getPath() . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        };

        $links = [
            'first' => $link(1),
            'prev' => $page->hasPrevious() ? $link(min($number - 1, $last)) : null,
            'next' => $page->hasNext() ? $link($number + 1) : null,
            'last' => $link($last),
        ];

        $header = [];

        foreach ($links as $rel => $url) {
            if ($url !== null) {
                $header[] = "<{$url}>; rel=\"{$rel}\"";
            }
        }

        return $this->json([
            'data' => $page->items,
            'meta' => [
                'page' => $number,
                'per_page' => $page->paging->perPage,
                'total' => $page->total,
                'pages' => $last,
            ],
            'links' => $links,
        ])->withHeader('Link', implode(', ', $header));
    }

    /**
     * A body the browser saves rather than renders, under $filename. How the
     * name is made safe for the header is {@see ContentDisposition}'s to say.
     */
    public function download(
        string $body,
        string $filename,
        string $contentType = 'application/octet-stream',
    ): ResponseInterface {
        return $this->make($body, Status::Ok, $contentType)
            ->withHeader('Content-Disposition', ContentDisposition::header(ContentDisposition::ATTACHMENT, $filename))
            ->withHeader('Content-Length', (string) strlen($body));
    }

    /**
     * A file on disk as the response, for a file the app has already decided
     * this request may have. Behind nginx, under a configured location, it is
     * an X-Accel-Redirect and nginx sends it. Otherwise PHP does, streamed:
     * a 200 with the whole file, a 206 for one range (If-Range honoured), a
     * 416 for a range past the end, and a 304 when the request's validators
     * match. Several ranges in one Range header get the whole file.
     *
     * $downloadAs makes it an attachment saved under that name; without it the
     * file is inline. $cacheControl defaults to private and revalidated, since
     * a file worth guarding with PHP is usually not a shared cache's to keep.
     */
    public function file(
        ServerRequestInterface $request,
        string $path,
        string $contentType,
        ?string $downloadAs = null,
        string $cacheControl = 'private, no-cache',
    ): ResponseInterface {
        clearstatcache(true, $path);

        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException("Responder::file() was given {$path}, which is not a readable file. Answer a 404 before calling it.");
        }

        $response = $this->responses->createResponse(Status::toInt(Status::Ok))
            ->withHeader('Content-Type', $contentType)
            ->withHeader('Cache-Control', $cacheControl);

        if ($downloadAs !== null) {
            $response = $response->withHeader('Content-Disposition', ContentDisposition::header(ContentDisposition::ATTACHMENT, $downloadAs));
        }

        $internal = $this->sendfile->internalUri($path);

        if ($internal !== null) {
            // nginx keeps Content-Type, Cache-Control and Content-Disposition
            // from this response and works out length, ranges and validators
            // from the file.
            return $response->withHeader('X-Accel-Redirect', $internal);
        }

        $size = (int) filesize($path);
        $mtime = (int) filemtime($path);
        $etag = sprintf('"%x-%x"', $mtime, $size);
        $lastModified = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

        $response = $response
            ->withHeader('Accept-Ranges', 'bytes')
            ->withHeader('ETag', $etag)
            ->withHeader('Last-Modified', $lastModified);

        if (ConditionalGet::fresh($request, $etag, $lastModified)) {
            return $response->withStatus(Status::toInt(Status::NotModified))->withBody($this->streams->createStream(''));
        }

        $ifRange = $request->getHeaderLine('If-Range');
        $range = ($ifRange === '' || $ifRange === $etag || $ifRange === $lastModified)
            ? Sendfile::range($request->getHeaderLine('Range'), $size)
            : null;

        if ($range === false) {
            return $response->withStatus(Status::toInt(Status::RangeNotSatisfiable))
                ->withHeader('Content-Range', "bytes */{$size}")
                ->withBody($this->streams->createStream(''));
        }

        if ($range === null) {
            return $response->withHeader('Content-Length', (string) $size)
                ->withBody(new FileSlice($path, 0, $size));
        }

        [$start, $end] = $range;

        return $response->withStatus(Status::toInt(Status::PartialContent))
            ->withHeader('Content-Range', "bytes {$start}-{$end}/{$size}")
            ->withHeader('Content-Length', (string) ($end - $start + 1))
            ->withBody(new FileSlice($path, $start, $end - $start + 1));
    }

    public function noContent(int|Status $status = Status::NoContent): ResponseInterface
    {
        return $this->responses->createResponse(Status::toInt($status));
    }

    public function redirect(string $location, int|Status $status = Status::Found): ResponseInterface
    {
        return $this->responses->createResponse(Status::toInt($status))->withHeader('Location', $location);
    }

    /**
     * Back to the page a form came from, which it names in a `back` field
     * (the body, then the query string), or to $fallback when it names none,
     * or names anywhere but a path on this site ({@see LocalPath}). A crafted
     * form cannot send anyone elsewhere.
     */
    public function back(ServerRequestInterface $request, string $fallback, string $field = 'back', int|Status $status = Status::Found): ResponseInterface
    {
        $asked = ParsedBody::fromRequest($request)->string($field);

        if ($asked === '') {
            $asked = Query::fromRequest($request)->string($field);
        }

        return $this->redirect(LocalPath::is($asked) ? $asked : $fallback, $status);
    }

    /** A response with the caching headers $cache describes; the body is untouched. */
    public function cached(ResponseInterface $response, HttpCache $cache): ResponseInterface
    {
        foreach ($cache->headers($this->release) as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    /**
     * Whether the request already holds the page $cache describes, so the
     * controller can answer notModified() without rendering it. Never in
     * development (see Release).
     */
    public function isFresh(ServerRequestInterface $request, HttpCache $cache): bool
    {
        if ($this->release?->conditional === false) {
            return false;
        }

        $headers = $cache->headers($this->release);

        return ConditionalGet::fresh($request, $headers['ETag'] ?? '', $headers['Last-Modified'] ?? '');
    }

    /** A 304: no body, and the validators and policy a 200 would have carried. */
    public function notModified(HttpCache $cache): ResponseInterface
    {
        return $this->cached($this->responses->createResponse(Status::toInt(Status::NotModified)), $cache);
    }

    /**
     * Directives for an htmx client. They are written into the body rather than
     * the headers, which is why they need the stream factory this holds.
     */
    public function htmx(): HtmxResponse
    {
        return new HtmxResponse($this->streams, $this->nonce?->value());
    }

    private function make(string $body, int|Status $status, string $contentType): ResponseInterface
    {
        return $this->responses->createResponse(Status::toInt($status))
            ->withHeader('Content-Type', $contentType)
            ->withBody($this->streams->createStream($body));
    }
}
