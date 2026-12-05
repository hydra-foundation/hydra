---
section: Auth
kind: added
---
Remember me. After `login()`, `$guard->remember()` keeps the browser signed in after its session ends, for 30 days unless given another number of seconds (`AUTH_REMEMBER_TTL`). `RememberMeMiddleware`, placed after the session middleware, sets the cookie the guard asks for, and signs a returning browser in again from it: a new session id, on the same sign-in record.

- It is kept on the sign-in record, so everything that ends a sign-in ends it too: signing out, revoking it from the list of sign-ins, signing out everywhere. A remembered sign-in survives the idle prune until it expires.
- The cookie is the sign-in's id and 256 random bits. Only a hash is stored, made with the password hash mixed in, so a password changed anywhere ends every remembered browser. `refresh()` gives the browser that changed it a new cookie for the time it had left.
- The cookie is HttpOnly, takes the session cookie's path, domain and Secure flag, and is SameSite=Lax (Strict if the session's is). One that no longer works is removed. `AUTH_REMEMBER_COOKIE` names it (`hydra_remember`).
- A returning browser is announced as `Remembered`, which `LogAuthEventsListener::onRemembered()` logs as `auth.remembered` with the sign-in's id.
- It needs sign-in records. `remember()` says so when no `SignInStoreInterface` is bound.

### Upgrading

- `SignInStoreInterface` has a new method, `remember(string $id, string $hash, DateTimeImmutable $until)`, and `prune()` keeps a sign-in remembered past `$before`. An app with its own store adds the method, two nullable columns for the hash and the expiry (the skeleton's migration: `remember_hash CHAR(64) NULL`, `remember_until INT UNSIGNED NULL`), reads them into `SignIn`'s new `rememberHash` and `rememberUntil`, and adds the exception to its prune.
- To offer it: register `RememberMeMiddleware` after `StartSessionMiddleware`, add a "Remember me" checkbox to the sign-in form, and call `$guard->remember($config->rememberTtl)` after a sign-in that ticked it.
