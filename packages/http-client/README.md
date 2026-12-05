# Hydra HTTP Client

Part of the [Hydra PHP framework](https://hydra.williamhleucka.com). Documentation: [hydra.williamhleucka.com/docs](https://hydra.williamhleucka.com/docs/).

> Read-only mirror. `hydrakit/http-client` is developed in
> [hydra-foundation/hydra](https://github.com/hydra-foundation/hydra) under
> `packages/http-client`, and republished here on every push. A commit pushed to
> this repository is overwritten by the next one; issues are disabled for that
> reason, and a pull request opened here cannot be merged. Both belong upstream.

A PSR-18 client on curl, for an app that calls another service. Register
`HttpClientServiceProvider` after `NyholmServiceProvider`, and ask the
container for `Psr\Http\Client\ClientInterface`:

```php
new HttpClientServiceProvider(new HttpClientOptions(
    userAgent: 'MyApp/1.0 (+https://myapp.example)',
    timeout: 20,
));
```

- **http and https only**, for the request and every redirect it follows.
- **Short timeouts** (20 s, 10 s to connect): the usual caller is a queued job,
  and a hung host should cost one attempt, not a worker.
- **An error status is a response.** Only no response at all throws, as a
  `NetworkException`, whose message names the host but not the query string,
  which can carry a key.
- **The app's User-Agent** goes on every request that sets none; public APIs
  such as MusicBrainz ask for one.
- **Compressed bodies are decoded**, and their encoding headers dropped.

In tests, bind `Testing\FakeClient` in its place: it answers from a script
(`respond()`, `respondJson()`, `failNext()`), keeps what it was sent, and fails
a request nobody scripted an answer for.

Needs `ext-curl`.
