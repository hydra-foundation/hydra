<?php

declare(strict_types=1);

namespace Hydra\Auth;

use Hydra\Auth\Contracts\AuthenticatableInterface;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Auth\Contracts\HasherInterface;
use Hydra\Auth\Contracts\SignInStoreInterface;
use Hydra\Auth\Contracts\UserProviderInterface;
use Hydra\Auth\Events\Attempting;
use Hydra\Auth\Events\LoggedIn;
use Hydra\Auth\Events\LoggedOut;
use Hydra\Auth\Events\LoginFailed;
use Hydra\Auth\Events\Remembered;
use Hydra\Session\Contracts\SessionInterface;
use LogicException;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * The session-backed {@see GuardInterface}: authentication state lives in the
 * session as a single stored identifier, so who the user is stays the app's to
 * define through a {@see UserProviderInterface}.
 */
final class SessionGuard implements GuardInterface
{
    /** Where the authenticated user's id lives in the session (framework-reserved). */
    private const SESSION_KEY = '_auth_id';

    /**
     * The digest of the password hash the session was signed in against. A
     * password changed anywhere else no longer matches it, which is what ends
     * every other session the account had.
     */
    private const DIGEST_KEY = '_auth_digest';

    /**
     * The id of this sign-in's record, when the app keeps them. The guard's own
     * id, not the session's: it survives regenerate(), and a list of sign-ins
     * can show it without showing anyone a credential. Deleting the record is
     * how a sign-in is revoked.
     */
    private const SIGN_IN_KEY = '_auth_sign_in';

    /** Seconds between writes of "last seen" for a sign-in seen from the same place. */
    private const SEEN_EVERY = 60;

    /** What a store is promised to fit; a longer agent is cut, not refused. */
    private const MAX_USER_AGENT = 255;

    /** How long remember() keeps a browser signed in, unless told otherwise: 30 days. */
    public const REMEMBER_TTL = 2_592_000;

    /**
     * The cookie's shape: the sign-in's id, a dot, and 256 random bits. D, so
     * $ is the very end and not also the place before a trailing newline.
     */
    private const REMEMBER_COOKIE = '/^([0-9a-f]{32})\.([0-9a-f]{64})$/D';

    /** Per-request cache of the resolved user; $resolved distinguishes "null" from "not looked up yet". */
    private ?AuthenticatableInterface $cachedUser = null;
    private bool $resolved = false;

    /** The record user() found this sign-in's to be, when there is a store. */
    private ?SignIn $signIn = null;

    /** What the remember-me cookie becomes on this response, if anything. */
    private ?RememberCookie $rememberCookie = null;

    /**
     * $signIns and $clock are OPTIONAL, and come as a pair: bound, every login
     * is recorded and every request checks its record is still there. Left
     * out, the guard is exactly what it was before sign-ins were recorded.
     */
    public function __construct(
        private readonly SessionInterface $session,
        private readonly UserProviderInterface $provider,
        private readonly HasherInterface $hasher,
        private readonly ?EventDispatcherInterface $events = null,
        private readonly ?SignInStoreInterface $signIns = null,
        private readonly ?ClockInterface $clock = null,
    ) {
        if ($signIns !== null && $clock === null) {
            throw new LogicException(
                'SessionGuard keeps sign-in records with a clock; bind Psr\Clock\ClockInterface (ClockServiceProvider does).',
            );
        }
    }

    public function check(): bool
    {
        // Deliberately resolves the user rather than just checking the id: a
        // session pointing at a since-deleted account is not authenticated.
        return $this->user() !== null;
    }

    public function user(): ?AuthenticatableInterface
    {
        if ($this->resolved) {
            return $this->cachedUser;
        }

        $this->resolved = true;

        $id = $this->id();
        if ($id === null) {
            return $this->cachedUser = null;
        }

        $user = $this->provider->byIdentifier($id);

        if ($user === null) {
            // The marker points at a user the provider no longer knows, a
            // deleted account. Left in place it would repeat the futile lookup
            // on every request while the session went on asserting a login that
            // can never resolve. The id is deliberately NOT regenerated: this is
            // a read path, the session only DROPS its claim, and the next real
            // login() rotates the id as it always does.
            $this->session->remove(self::SESSION_KEY);

            return $this->cachedUser = null;
        }

        if (!$this->stampedFor($user)) {
            // Flushed rather than just unmarked, as logout() does: whoever holds
            // this session is, by assumption, not the account's owner, and what
            // it stored belongs to the account. A session from before the stamp
            // existed carries none and ends here too. Its record goes with it,
            // so a list of sign-ins shows only ones that still work.
            $this->revokeHeld();
            $this->session->clear();
            $this->rememberCookie = RememberCookie::forget();

            return $this->cachedUser = null;
        }

        if (!$this->recorded($user)) {
            // Revoked: flushed for the same reason as a changed password.
            $this->session->clear();
            $this->rememberCookie = RememberCookie::forget();

            return $this->cachedUser = null;
        }

        return $this->cachedUser = $user;
    }

    /**
     * The record of this sign-in, as user() found it, or null when there is
     * nobody signed in or the app keeps no records. What a middleware needs to
     * say when and from where it was last seen, and a list to mark "this one".
     */
    public function signIn(): ?SignIn
    {
        $this->user();

        return $this->signIn;
    }

    /**
     * Records that this sign-in was seen now, from $ip with $userAgent: at most
     * once a minute, unless where it is seen from has changed, so a signed-in
     * visitor costs the store one write a minute and not one per request.
     * Does nothing with nobody signed in or no store bound.
     */
    public function seen(?string $ip, ?string $userAgent): void
    {
        $signIn = $this->signIn();

        if ($signIn === null || $this->signIns === null || $this->clock === null) {
            return;
        }

        $now = $this->clock->now();
        $userAgent = $userAgent === null ? null : mb_substr($userAgent, 0, self::MAX_USER_AGENT);

        if (
            $signIn->ip === $ip
            && $signIn->userAgent === $userAgent
            && $now->getTimestamp() - $signIn->lastSeenAt->getTimestamp() < self::SEEN_EVERY
        ) {
            return;
        }

        $this->signIns->touch($signIn->id, $now, $ip, $userAgent);
        $this->signIn = new SignIn($signIn->id, $signIn->userId, $signIn->createdAt, $now, $ip, $userAgent);
    }

    public function id(): int|string|null
    {
        $id = $this->session->get(self::SESSION_KEY);

        // The session surface is untyped; only a scalar id is a real login marker.
        return is_int($id) || is_string($id) ? $id : null;
    }

    public function attempt(string $username, string $password): bool
    {
        $user = $this->validate($username, $password);

        if ($user === null) {
            return false;
        }

        $this->login($user);

        return true;
    }

    /**
     * The user these credentials name, without signing them in: what a second
     * factor needs to know before it asks for a code. Announces Attempting and
     * LoginFailed exactly as attempt() does, and costs the same either way.
     */
    public function validate(string $username, string $password): ?AuthenticatableInterface
    {
        // Announced before any lookup, so a listener sees every attempt.
        $this->events?->dispatch(new Attempting($username));

        $user = $this->provider->byUsername($username);
        $hash = $user?->getAuthPassword() ?? '';

        // A missing user, or one with no usable password, must cost the same as
        // a genuine verify: otherwise response timing distinguishes "no such
        // account" from a real wrong-password attempt. Burn exactly one hash at
        // the configured cost, which approximates the work verify() spends on a
        // stored hash made at that cost. Fresh on every miss, deliberately: a
        // cached dummy hash made the FIRST miss pay two hash runs where later
        // misses paid one, and precomputing it in the constructor would bill
        // every request that merely constructs the guard a full hash.
        if ($user === null || $hash === '') {
            $this->hasher->hash($password);
            $this->events?->dispatch(new LoginFailed($username));

            return null;
        }

        if (!$this->hasher->verify($password, $hash)) {
            $this->events?->dispatch(new LoginFailed($username));

            return null;
        }

        return $user;
    }

    public function login(AuthenticatableInterface $user): void
    {
        // A session signing in again without signing out first held a sign-in
        // of its own, which this one replaces.
        $this->revokeHeld();

        // Rotate the id first so the authenticated session can never be the one a
        // pre-login token referred to; regenerate() carries the data over.
        $this->session->regenerate();
        $this->session->set(self::SESSION_KEY, $user->getAuthIdentifier());
        $this->stamp($user);
        $this->signIn = $this->record($user);

        // Prime the cache: user()/check() later this request need no provider hit.
        $this->cachedUser = $user;
        $this->resolved = true;

        // Announced after the session and cache are set, so a listener that reads
        // the guard already sees the logged-in state.
        $this->events?->dispatch(new LoggedIn($user));
    }

    public function refresh(AuthenticatableInterface $user): void
    {
        if ($this->id() !== $user->getAuthIdentifier()) {
            throw new LogicException('refresh() re-stamps the signed-in user; sign anyone else in with login().');
        }

        // Asked before the new stamp is written: a password that moved has
        // already ended every other session the account had, and their records
        // go too, so a list of sign-ins shows only the ones that still work. A
        // refresh for anything else, a new avatar, ends nothing.
        $passwordChanged = !$this->stampedFor($user);

        $this->session->regenerate();
        $this->stamp($user);

        $this->cachedUser = $user;
        $this->resolved = true;

        if ($passwordChanged && $this->signIns !== null) {
            $held = $this->session->get(self::SIGN_IN_KEY);
            $this->signIns->revokeAll($user, except: is_string($held) ? $held : null);

            // This browser's cookie was made against the old password and
            // would no longer match; if it was remembered, it gets a new one
            // for the time it had left.
            $signIn = is_string($held) && $held !== '' ? $this->signIns->find($held) : null;

            if ($signIn !== null && $this->clock !== null && $signIn->rememberedAt($this->clock->now())) {
                $this->signIn = $signIn;
                $this->issueRemember($user, $signIn, $signIn->rememberUntil);
            }
        }
    }

    /**
     * Keep this browser signed in after its session ends, for $seconds: the
     * sign-in is remembered, and the response carries a cookie that starts a
     * new session on it (RememberMeMiddleware sets it). Call it after login()
     * when the visitor asked to be remembered.
     *
     * The cookie stops working when it expires, when the sign-in is revoked
     * (signing out, the list of sign-ins, signing out everywhere), and when
     * the password changes, since the validator is hashed with it.
     */
    public function remember(int $seconds = self::REMEMBER_TTL): void
    {
        if ($this->signIns === null || $this->clock === null) {
            throw new LogicException('Remember me is kept on the sign-in record; bind a SignInStoreInterface (and a clock) to use it.');
        }

        if ($seconds < 1) {
            throw new LogicException("A browser is remembered for at least a second; got {$seconds}.");
        }

        $user = $this->user();
        $signIn = $this->signIn;

        if ($user === null || $signIn === null) {
            throw new LogicException('remember() keeps the signed-in user signed in; call it after login().');
        }

        $this->issueRemember($user, $signIn, $this->clock->now()->modify("+{$seconds} seconds"));
    }

    /**
     * Sign in again from a remember-me cookie, when the session has none:
     * a new session id on the same sign-in record, as login() would make.
     * False, with nothing changed, for a cookie that is malformed, expired,
     * revoked, made before a password change, or not this sign-in's.
     */
    public function restore(#[\SensitiveParameter] string $cookie): bool
    {
        if ($this->signIns === null || $this->clock === null || preg_match(self::REMEMBER_COOKIE, $cookie, $m) !== 1) {
            return false;
        }

        $signIn = $this->signIns->find($m[1]);

        if ($signIn === null || !$signIn->rememberedAt($this->clock->now())) {
            return false;
        }

        $user = $this->provider->byIdentifier($signIn->userId);

        // Compared even when the user is gone, so a miss costs the same.
        $expected = (string) $signIn->rememberHash;
        $given = self::rememberHash($m[2], $user?->getAuthPassword() ?? '');

        if (!hash_equals($expected, $given) || $user === null) {
            return false;
        }

        $this->session->regenerate();
        $this->session->set(self::SESSION_KEY, $user->getAuthIdentifier());
        $this->session->set(self::SIGN_IN_KEY, $signIn->id);
        $this->stamp($user);

        $this->signIn = $signIn;
        $this->cachedUser = $user;
        $this->resolved = true;

        $this->events?->dispatch(new Remembered($user, $signIn->id));

        return true;
    }

    /**
     * What the remember-me cookie should become on this response: set by
     * remember() and refresh(), removed by logout() and by a sign-in found
     * revoked; null to leave it as it is.
     */
    public function rememberCookie(): ?RememberCookie
    {
        return $this->rememberCookie;
    }

    public function logout(): void
    {
        // Captured before the marker is cleared, since afterwards the guard can
        // no longer say. Null only when logout() ran with nobody logged in.
        $id = $this->id();

        $this->revokeHeld();
        $this->signIn = null;
        $this->rememberCookie = RememberCookie::forget();

        // Flush EVERYTHING, not just the auth marker, as OWASP asks on any
        // privilege drop: anything a controller stashed during the authenticated
        // session (cart, profile fragments, CSRF token) belongs to the user who
        // just left, and on a shared machine the next person at the browser
        // would inherit it. Flush BEFORE regenerating, since regenerate() would
        // otherwise carry that data over to the fresh id.
        $this->session->clear();
        $this->session->regenerate();

        $this->cachedUser = null;
        $this->resolved = true;

        $this->events?->dispatch(new LoggedOut($id));
    }

    /**
     * Whether this session's sign-in is still on record, remembering the
     * record if so. A signed-in session that has no record yet began before
     * the app kept them, and is adopted rather than signed out, so turning
     * the store on signs nobody out. A record that is gone, or names somebody
     * else, is a revoked sign-in. A store that cannot answer throws, and is
     * never read as "still signed in".
     */
    private function recorded(AuthenticatableInterface $user): bool
    {
        if ($this->signIns === null) {
            return true;
        }

        $id = $this->session->get(self::SIGN_IN_KEY);

        if (!is_string($id) || $id === '') {
            $this->signIn = $this->record($user);

            return true;
        }

        $signIn = $this->signIns->find($id);

        if ($signIn === null || (string) $signIn->userId !== (string) $user->getAuthIdentifier()) {
            return false;
        }

        $this->signIn = $signIn;

        return true;
    }

    /** A new record for $user, its id kept in the session. Null when the app keeps none. */
    private function record(AuthenticatableInterface $user): ?SignIn
    {
        if ($this->signIns === null || $this->clock === null) {
            return null;
        }

        $id = bin2hex(random_bytes(16));
        $this->session->set(self::SIGN_IN_KEY, $id);

        return $this->signIns->create($id, $user, $this->clock->now());
    }

    /** Deletes the record of the sign-in this session holds, if it holds one. */
    private function revokeHeld(): void
    {
        $id = $this->session->get(self::SIGN_IN_KEY);

        if ($this->signIns !== null && is_string($id) && $id !== '') {
            $this->signIns->revoke($id);
        }
    }

    private function issueRemember(AuthenticatableInterface $user, SignIn $signIn, \DateTimeImmutable $until): void
    {
        \assert($this->signIns !== null);

        $validator = bin2hex(random_bytes(32));
        $this->signIns->remember($signIn->id, self::rememberHash($validator, $user->getAuthPassword()), $until);
        $this->rememberCookie = new RememberCookie("{$signIn->id}.{$validator}", $until);
    }

    /**
     * Only this is stored, never the validator. The password hash is mixed in,
     * so a password changed anywhere ends every remembered browser, as it ends
     * every session.
     */
    private static function rememberHash(#[\SensitiveParameter] string $validator, string $passwordHash): string
    {
        return hash('sha256', $validator . "\n" . SignedToken::digest($passwordHash));
    }

    private function stamp(AuthenticatableInterface $user): void
    {
        $this->session->set(self::DIGEST_KEY, SignedToken::digest($user->getAuthPassword()));
    }

    private function stampedFor(AuthenticatableInterface $user): bool
    {
        $stamp = $this->session->get(self::DIGEST_KEY);

        return is_string($stamp) && hash_equals(SignedToken::digest($user->getAuthPassword()), $stamp);
    }
}
