---
section: HTTP
kind: added
---
A route parameter can carry a pattern: `#[Route('/album/{hash:[0-9a-f]{32}}')]` matches only what the pattern does, so anything else goes on to the next route, or to a 404, before a controller sees it. The pattern is matched against the segment as sent, never crosses a slash, and may hold braces of its own. A pattern PCRE refuses, an unclosed `{` or a placeholder without a name fails when the route is registered, naming the route. A path the log may not print shows `{hash}`, not the pattern (`CompiledRoute::$template`).

In Soprano, twenty-five `Identity::isHash()` checks in controllers stood in for this, and a route had to live outside `/play/` so `/play/{hash}` would not take it for a track.

### Upgrading

A `{` in a route path now always opens a placeholder. A path with a literal brace in it, which no route is known to have, has to percent-encode it.
