<?php

declare(strict_types=1);

namespace Hydra\Auth\Tests\Unit;

use DateTimeImmutable;
use Hydra\Auth\AuthConfig;
use Hydra\Auth\Contracts\AuthenticatableInterface;
use Hydra\Auth\Events\Remembered;
use Hydra\Auth\RememberCookie;
use Hydra\Auth\RememberMeMiddleware;
use Hydra\Auth\SessionGuard;
use Hydra\Auth\SignIn;
use Hydra\Auth\Testing\ArraySignInStore;
use Hydra\Auth\Testing\ArrayUserProvider;
use Hydra\Auth\Testing\FakeHasher;
use Hydra\Auth\Testing\FakeUser;
use Hydra\Core\Testing\FrozenClock;
use Hydra\Session\SessionConfig;
use Hydra\Session\Stores\ArraySessionStore;
use LogicException;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

/**
 * Remember me: a browser whose session ended is signed in again from its
 * cookie, on the sign-in it was remembered under, until the cookie expires,
 * the sign-in is revoked, or the password changes. Each "request" is a fresh
 * guard over whichever session the browser has, because that is what the
 * next request is.
 */
#[CoversClass(SessionGuard::class)]
#[CoversClass(RememberMeMiddleware::class)]
#[CoversClass(RememberCookie::class)]
#[CoversClass(SignIn::class)]
#[CoversClass(ArraySignInStore::class)]
#[CoversClass(AuthConfig::class)]
final class RememberMeTest extends TestCase
{
    private ArrayUserProvider $provider;

    private ArraySignInStore $signIns;

    private FrozenClock $clock;

    /** @var list<object> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->provider = (new ArrayUserProvider)->add('ada', new FakeUser(1, 'hashed:ada'));
        $this->signIns = new ArraySignInStore;
        $this->clock = new FrozenClock('2026-12-05 10:00:00');
    }

    public function test_a_remembered_browser_is_signed_in_again_on_the_same_sign_in(): void
    {
        [$cookie, $signInId] = $this->signInRemembered();

        $later = $this->session();
        $guard = $this->guard($later);

        $this->assertTrue($guard->restore($cookie));
        $this->assertSame(1, $guard->id());
        $this->assertSame($signInId, $guard->signIn()?->id);
        $this->assertCount(1, $this->signIns->forUser($this->ada()), 'no second sign-in');
        $this->assertInstanceOf(Remembered::class, $this->events[array_key_last($this->events)]);

        // And it is a real session from here on: the next request needs no cookie.
        $this->assertSame(1, $this->guard($later)->user()?->getAuthIdentifier());
    }

    public function test_only_a_hash_is_kept_and_the_cookie_expires_when_the_sign_in_does(): void
    {
        $session = $this->session();
        $guard = $this->guard($session);
        $guard->login($this->ada());
        $guard->remember(3600);

        $wanted = $guard->rememberCookie();
        $this->assertNotNull($wanted?->value);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.[0-9a-f]{64}$/', $wanted->value);
        $this->assertEquals(new DateTimeImmutable('2026-12-05 11:00:00'), $wanted->expires);

        $signIn = $this->signIns->forUser($this->ada())[0];
        $validator = explode('.', $wanted->value)[1];
        $this->assertNotNull($signIn->rememberHash);
        $this->assertStringNotContainsString($validator, $signIn->rememberHash);
        $this->assertEquals($wanted->expires, $signIn->rememberUntil);
    }

    public function test_an_expired_cookie_does_nothing(): void
    {
        [$cookie] = $this->signInRemembered(seconds: 60);
        $this->clock->advance('+61 seconds');

        $later = $this->session();
        $this->assertFalse($this->guard($later)->restore($cookie));
        $this->assertNull($this->guard($later)->id());
    }

    public function test_a_revoked_sign_in_cannot_be_restored(): void
    {
        [$cookie, $signInId] = $this->signInRemembered();
        $this->signIns->revoke($signInId);

        $this->assertFalse($this->guard($this->session())->restore($cookie));
    }

    public function test_a_wrong_validator_or_a_malformed_cookie_is_refused(): void
    {
        [$cookie, $signInId] = $this->signInRemembered();

        foreach ([$signInId . '.' . str_repeat('0', 64), $signInId, 'x.y', '', $cookie . 'a', strtoupper($cookie), $cookie . "\n"] as $bad) {
            $this->assertFalse($this->guard($this->session())->restore($bad), $bad);
        }
    }

    public function test_a_password_changed_elsewhere_ends_every_remembered_browser(): void
    {
        [$cookie] = $this->signInRemembered();
        $this->provider->add('ada', new FakeUser(1, 'hashed:new'));

        $this->assertFalse($this->guard($this->session())->restore($cookie));
    }

    public function test_changing_the_password_here_keeps_this_browser_remembered_with_a_new_cookie(): void
    {
        $session = $this->session();
        $guard = $this->guard($session);
        $guard->login($this->ada());
        $guard->remember(3600);
        $old = (string) $guard->rememberCookie()?->value;

        // Another remembered browser, which the change should end.
        $other = $this->guard($this->session());
        $other->login($this->ada());
        $other->remember();
        $otherCookie = (string) $other->rememberCookie()?->value;

        $this->clock->advance('+10 minutes');
        $this->provider->add('ada', new FakeUser(1, 'hashed:new'));
        $here = $this->guard($session);
        $here->refresh($this->ada());

        $new = $here->rememberCookie();
        $this->assertNotNull($new?->value);
        $this->assertNotSame($old, $new->value);
        $this->assertEquals(new DateTimeImmutable('2026-12-05 11:00:00'), $new->expires, 'the time it had left, not a fresh 30 days');
        $this->assertFalse($this->guard($this->session())->restore($old));
        $this->assertTrue($this->guard($this->session())->restore($new->value));
        $this->assertFalse($this->guard($this->session())->restore($otherCookie), 'revoked with the other sign-ins');
    }

    public function test_logout_ends_the_remembered_sign_in_and_asks_to_remove_the_cookie(): void
    {
        $session = $this->session();
        $guard = $this->guard($session);
        $guard->login($this->ada());
        $guard->remember();
        $cookie = (string) $guard->rememberCookie()?->value;

        $out = $this->guard($session);
        $out->logout();

        $this->assertNull($out->rememberCookie()?->value);
        $this->assertNotNull($out->rememberCookie());
        $this->assertFalse($this->guard($this->session())->restore($cookie));
    }

    public function test_remember_needs_a_store_and_a_signed_in_user(): void
    {
        $guard = $this->guard($this->session());

        try {
            $guard->remember();
            $this->fail('remembered nobody');
        } catch (LogicException $e) {
            $this->assertStringContainsString('after login()', $e->getMessage());
        }

        $plain = new SessionGuard($this->session(), $this->provider, new FakeHasher);
        $plain->login($this->ada());
        $this->assertFalse($plain->restore('whatever'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('bind a SignInStoreInterface');
        $plain->remember();
    }

    public function test_a_remembered_sign_in_outlives_the_idle_prune_until_it_expires(): void
    {
        [, $signInId] = $this->signInRemembered(seconds: 86_400 * 30);
        $this->guard($this->session())->login($this->ada()); // not remembered

        $this->clock->advance('+10 days');
        $this->signIns->prune($this->clock->now()->modify('-7 days'));
        $this->assertSame([$signInId], array_map(static fn (SignIn $s): string => $s->id, $this->signIns->forUser($this->ada())));

        $this->clock->advance('+30 days');
        $this->signIns->prune($this->clock->now()->modify('-7 days'));
        $this->assertSame([], $this->signIns->forUser($this->ada()));
    }

    public function test_the_middleware_signs_a_returning_browser_in_before_the_handler(): void
    {
        [$cookie] = $this->signInRemembered();
        $guard = $this->guard($this->session());
        $seen = null;

        $response = $this->middleware($guard)->process(
            $this->request($cookie),
            $this->handler(function () use ($guard, &$seen): void {
                $seen = $guard->id();
            }),
        );

        $this->assertSame(1, $seen);
        $this->assertSame([], $response->getHeader('Set-Cookie'), 'a working cookie is left alone');
    }

    public function test_an_htmx_request_signed_in_again_reloads_the_page_whole(): void
    {
        // The page was drawn for the session that ended, and htmx swaps only
        // part of it: a CSRF token left outside the swap would be refused.
        [$cookie] = $this->signInRemembered();

        $response = $this->middleware($this->guard($this->session()))->process(
            $this->request($cookie)->withHeader('HX-Request', 'true')->withHeader('HX-Boosted', 'true'),
            $this->handler(),
        );

        $this->assertSame('true', $response->getHeaderLine('HX-Refresh'));
    }

    public function test_a_page_load_a_session_in_hand_or_a_refused_cookie_is_not_refreshed(): void
    {
        [$cookie, $signInId] = $this->signInRemembered();

        $whole = $this->middleware($this->guard($this->session()))->process($this->request($cookie), $this->handler());
        $this->assertFalse($whole->hasHeader('HX-Refresh'), 'a full page load draws every token already');

        $session = $this->session();
        $this->guard($session)->restore($cookie);
        $inHand = $this->middleware($this->guard($session))->process(
            $this->request($cookie)->withHeader('HX-Request', 'true'),
            $this->handler(),
        );
        $this->assertFalse($inHand->hasHeader('HX-Refresh'), 'the session the page was drawn for is the one in hand');

        $this->signIns->revoke($signInId);
        $refused = $this->middleware($this->guard($this->session()))->process(
            $this->request($cookie)->withHeader('HX-Request', 'true'),
            $this->handler(),
        );
        $this->assertFalse($refused->hasHeader('HX-Refresh'), 'nobody was signed in');
    }

    public function test_the_middleware_sets_the_cookie_remember_asked_for(): void
    {
        $guard = $this->guard($this->session());

        $response = $this->middleware($guard, new SessionConfig(path: '/app', domain: 'example.com', secure: true, sameSite: 'None'))->process(
            new ServerRequest('POST', '/login'),
            $this->handler(function () use ($guard): void {
                $guard->login($this->ada());
                $guard->remember(3600);
            }),
        );

        $header = $response->getHeaderLine('Set-Cookie');
        $this->assertMatchesRegularExpression('/^remember=[0-9a-f]{32}\.[0-9a-f]{64}; /', $header);
        $this->assertStringContainsString('; Expires=Sat, 05 Dec 2026 11:00:00 GMT; Max-Age=3600; Path=/app; Domain=example.com; Secure; HttpOnly; SameSite=Lax', $header);
    }

    public function test_the_middleware_removes_a_cookie_that_no_longer_works(): void
    {
        [$cookie, $signInId] = $this->signInRemembered();
        $this->signIns->revoke($signInId);
        $guard = $this->guard($this->session());

        $response = $this->middleware($guard)->process($this->request($cookie), $this->handler());

        $this->assertNull($guard->id());
        $this->assertStringStartsWith('remember=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Path=/; HttpOnly; SameSite=Lax', $response->getHeaderLine('Set-Cookie'));
    }

    public function test_the_middleware_removes_the_cookie_on_logout_and_only_if_it_was_sent(): void
    {
        [$cookie] = $this->signInRemembered();
        $session = $this->session();
        $guard = $this->guard($session);
        $guard->restore($cookie);

        $out = $this->guard($session);
        $response = $this->middleware($out)->process($this->request($cookie), $this->handler(fn () => $out->logout()));
        $this->assertStringContainsString('Max-Age=0', $response->getHeaderLine('Set-Cookie'));

        $anonymous = $this->guard($this->session());
        $response = $this->middleware($anonymous)->process(new ServerRequest('POST', '/logout'), $this->handler(fn () => $anonymous->logout()));
        $this->assertSame([], $response->getHeader('Set-Cookie'), 'nothing to remove');
    }

    public function test_a_signed_in_session_does_not_restore_and_a_bearer_request_is_passed_over(): void
    {
        [$cookie] = $this->signInRemembered();
        $this->provider->add('bob', new FakeUser(2, 'hashed:bob'));
        $session = $this->session();
        $this->guard($session)->login($this->provider->byUsername('bob') ?? self::fail('no bob'));
        $count = count($this->events);

        $guard = $this->guard($session);
        $this->middleware($guard)->process($this->request($cookie), $this->handler());
        $this->assertSame(2, $guard->id(), 'the session in hand wins');
        $this->assertCount($count, $this->events);

        $fresh = $this->guard($this->session());
        $this->middleware($fresh)->process($this->request($cookie)->withHeader('Authorization', 'Bearer x'), $this->handler());
        $this->assertNull($fresh->id());
    }

    public function test_a_store_that_fails_is_logged_and_the_request_goes_on_signed_out(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
            }
        };
        $provider = new class extends \Hydra\Auth\Tests\Unit\ThrowingProvider {};
        $guard = new SessionGuard($this->session(), $provider, new FakeHasher, null, $this->signIns, $this->clock);
        [$cookie] = $this->signInRemembered();

        $middleware = new RememberMeMiddleware($guard, new AuthConfig(rememberCookie: 'remember'), new SessionConfig, $logger, $this->clock);
        $response = $middleware->process($this->request($cookie), $this->handler());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('Could not sign a remembered browser in', $logger->lines[0] ?? '');
    }

    public function test_config_reads_and_checks_the_remember_settings(): void
    {
        $this->assertSame(2_592_000, (new AuthConfig)->rememberTtl);
        $this->assertSame('hydra_remember', (new AuthConfig)->rememberCookie);

        try {
            new AuthConfig(rememberCookie: "hydra_remember\n");
            $this->fail('a trailing newline was accepted');
        } catch (\InvalidArgumentException) {
        }

        $this->expectException(\InvalidArgumentException::class);
        new AuthConfig(rememberCookie: 'bad name;');
    }

    /** @return array{string, string} the cookie and the sign-in id */
    private function signInRemembered(int $seconds = SessionGuard::REMEMBER_TTL): array
    {
        $guard = $this->guard($this->session());
        $guard->login($this->ada());
        $guard->remember($seconds);
        $cookie = (string) $guard->rememberCookie()?->value;

        return [$cookie, explode('.', $cookie)[0]];
    }

    private function guard(ArraySessionStore $session): SessionGuard
    {
        $events = new class ($this->events) implements EventDispatcherInterface {
            /** @param list<object> $events */
            public function __construct(private array &$events) {}

            public function dispatch(object $event): object
            {
                $this->events[] = $event;

                return $event;
            }
        };

        return new SessionGuard($session, $this->provider, new FakeHasher, $events, $this->signIns, $this->clock);
    }

    private function middleware(SessionGuard $guard, SessionConfig $session = new SessionConfig): RememberMeMiddleware
    {
        return new RememberMeMiddleware($guard, new AuthConfig(rememberCookie: 'remember'), $session, new NullLogger, $this->clock);
    }

    private function session(): ArraySessionStore
    {
        $session = new ArraySessionStore;
        $session->start();

        return $session;
    }

    private function request(string $cookie): ServerRequestInterface
    {
        return (new ServerRequest('GET', '/'))->withCookieParams(['remember' => $cookie]);
    }

    private function handler(?\Closure $during = null): RequestHandlerInterface
    {
        return new class ($during) implements RequestHandlerInterface {
            public function __construct(private readonly ?\Closure $during) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ($this->during)?->__invoke();

                return new Response(200);
            }
        };
    }

    private function ada(): AuthenticatableInterface
    {
        return $this->provider->byUsername('ada') ?? self::fail('ada is not seeded');
    }
}
