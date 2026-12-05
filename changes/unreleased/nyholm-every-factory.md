---
section: Nyholm
kind: fixed
---
`NyholmServiceProvider` binds every PSR-17 interface, adding `RequestFactoryInterface`, `UriFactoryInterface` and `UploadedFileFactoryInterface` to the three it had. An app that called another service had to bind the request factory itself, though the `Psr17Factory` behind the other three implements it too. Soprano did, for its LRCLIB and MusicBrainz clients.

### Upgrading

- An app that binds `RequestFactoryInterface` or `UriFactoryInterface` to nyholm's `Psr17Factory` itself can delete those lines.
