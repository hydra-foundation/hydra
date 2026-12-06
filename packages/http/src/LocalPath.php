<?php

declare(strict_types=1);

namespace Hydra\Http;

/**
 * Whether a string a request carried is a path on this site, and so safe to
 * redirect to: a form's "back to where I was", a sign-in's "where I was
 * going". "/album/x?y=1#tracks" is; "//evil.example" (another host, scheme
 * relative), "/\evil.example" (which browsers read as "//"), "https://…",
 * "album" (relative to wherever the browser is) and anything holding a
 * control character are not.
 */
final class LocalPath
{
    /** Long enough for any real path; a longer one is someone's experiment. */
    public const MAX = 2000;

    public static function is(string $path): bool
    {
        return strlen($path) <= self::MAX
            && preg_match('#^/(?![/\\\\])[^\x00-\x1f\x7f\\\\]*$#D', $path) === 1;
    }
}
