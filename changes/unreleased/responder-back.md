---
section: HTTP
kind: added
---
`Responder::back($request, $fallback)` redirects to the page a form came from, which the form names in a `back` field (the body, then the query string), and to `$fallback` when it names none or names anywhere but this site. The field's name and the status are arguments.

The check is `LocalPath::is($path)`, usable alone for anything else a request carries that will become a `Location`, such as where a guest was going before signing in. A path on this site passes, its query and fragment included; `//host`, `/\host` (which browsers read as `//`), an absolute URL, a relative path and any control character do not.

Soprano had the check in a controller and the redirect three times over.
