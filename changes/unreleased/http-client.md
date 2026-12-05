---
section: HTTP client
kind: added
---
A new package, `hydrakit/http-client`: a PSR-18 client on curl, for an app that calls another service. Register `HttpClientServiceProvider` after nyholm's and ask the container for `Psr\Http\Client\ClientInterface`.

- Only http and https, for the request and every redirect, so a redirect to `file://` from a host the app does not control goes nowhere.
- A short timeout (20 s, 10 to connect), because the usual caller is a queued job, and a hung host should cost one attempt, not a worker.
- An error status is a response; only no response at all throws, as a `NetworkException` whose message names the host and not the query string, which can carry a key.
- `HttpClientOptions` carries the app's User-Agent, which public APIs such as MusicBrainz ask for.
- `Testing\FakeClient` answers from a script in tests, keeps what it was sent, and fails a request nobody scripted an answer for.

Soprano's lyrics, MusicBrainz and Wikimedia lookups ran on its first version.
