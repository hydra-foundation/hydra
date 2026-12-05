<?php

declare(strict_types=1);

namespace Hydra\Auth;

use DateTimeImmutable;
use Hydra\Session\SessionConfig;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Remember me, at the edges of a request.
 *
 * On the way in: a request whose session has nobody signed in, carrying a
 * remember-me cookie, is signed in again from it (SessionGuard::restore()).
 * On the way out: the cookie the guard asked for is set, or removed. A cookie
 * that no longer works is removed, so a browser stops sending it.
 *
 * Place it after the session middleware, which it needs, and before anything
 * that asks who is signed in. A bearer request has no session and is passed
 * over. The cookie takes the session cookie's path, domain and Secure flag,
 * is always HttpOnly, and is SameSite=Lax unless the session's is Strict.
 * A store that cannot answer is logged and the request goes on signed out:
 * remembering is a convenience, never a reason to fail a page.
 */
final class RememberMeMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly SessionGuard $guard,
        private readonly AuthConfig $auth,
        private readonly SessionConfig $session,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (preg_match('/^Bearer(\s|$)/i', $request->getHeaderLine('Authorization')) === 1) {
            return $handler->handle($request);
        }

        $cookie = $request->getCookieParams()[$this->auth->rememberCookie] ?? null;
        $cookie = is_string($cookie) && $cookie !== '' ? $cookie : null;
        $stale = false;

        if ($cookie !== null) {
            try {
                $stale = $this->guard->user() === null && !$this->guard->restore($cookie);
            } catch (Throwable $e) {
                $this->logger->warning('Could not sign a remembered browser in: ' . $e->getMessage(), ['exception' => $e]);
            }
        }

        $response = $handler->handle($request);
        $wanted = $this->guard->rememberCookie();

        if ($wanted?->value !== null) {
            return $response->withAddedHeader('Set-Cookie', $this->header($wanted->value, $wanted->expires));
        }

        if ($cookie !== null && ($stale || $wanted !== null)) {
            return $response->withAddedHeader('Set-Cookie', $this->header('', null));
        }

        return $response;
    }

    /** The Set-Cookie value; with no expiry, one that removes the cookie. */
    private function header(string $value, ?DateTimeImmutable $expires): string
    {
        $parts = [$this->auth->rememberCookie . '=' . $value];

        if ($expires === null) {
            $parts[] = 'Expires=Thu, 01 Jan 1970 00:00:00 GMT';
            $parts[] = 'Max-Age=0';
        } else {
            $parts[] = 'Expires=' . $expires->setTimezone(new \DateTimeZone('UTC'))->format('D, d M Y H:i:s') . ' GMT';
            $parts[] = 'Max-Age=' . max(0, $expires->getTimestamp() - $this->clock->now()->getTimestamp());
        }

        $parts[] = 'Path=' . $this->session->path;

        if ($this->session->domain !== '') {
            $parts[] = 'Domain=' . $this->session->domain;
        }

        if ($this->session->secure) {
            $parts[] = 'Secure';
        }

        $parts[] = 'HttpOnly';
        $parts[] = 'SameSite=' . ($this->session->sameSite === 'Strict' ? 'Strict' : 'Lax');

        return implode('; ', $parts);
    }
}
