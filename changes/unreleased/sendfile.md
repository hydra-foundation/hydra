---
section: HTTP
kind: added
---
`Responder::file($request, $path, $contentType)` answers with a file on disk, for a file the app has decided this request may have: a song, a private upload, an export. `downloadAs:` makes it an attachment, and `cacheControl:` defaults to `private, no-cache`.

- **Behind nginx**, bind `new Sendfile(nginx: true, locations: ['/srv/media' => '/_sendfile/media'])` and add an `internal` location for each. A file under one is an `X-Accel-Redirect`, and nginx sends the bytes, ranges and 304s included, without holding a PHP worker for the download. The file's real path is matched, so neither `..` nor a symlink reaches outside a location.
- **Without it** (the default, the tests, `php -S`, or a file under no location), PHP sends it: a 200, a 206 for one range (`If-Range` honoured), a 416 past the end, a 304 on a matching ETag or date.
- **The emitter streams every body in 64 KiB chunks**, from the start, and stops when the client has gone. It used to `echo` the whole body, so a large response was read into memory first. A file, whole or a range, is now read from disk as it is sent, through the new `FileSlice` stream.
- `Status` has `PartialContent` (206) and `RangeNotSatisfiable` (416).

Soprano's player streamed its library on the first version of this.

### Upgrading

- Code that constructs `Responder` with named arguments is unaffected. Its new last argument, `sendfile`, is optional; the kernel binds `Sendfile` to PHP-sends-it, and an app behind nginx rebinds it in its own provider.
