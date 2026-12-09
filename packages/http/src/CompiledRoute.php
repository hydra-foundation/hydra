<?php

declare(strict_types=1);

namespace Hydra\Http;

/**
 * One registered route, with its path compiled to a matcher. Distinct from
 * the #[Route] attribute, which only declares one: this is what the Router
 * stores and matches a request against.
 */
final class CompiledRoute
{
    /** Compiled regex with named groups, anchored to the full path. */
    private readonly string $pattern;

    /**
     * The path with each placeholder as {name}, its pattern left out: what a
     * log shows in place of a path it may not print.
     */
    public readonly string $template;

    /** @param list<class-string> $middleware PSR-15 middleware for this route, outermost first */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly mixed $target,
        public readonly array $middleware = [],
    ) {
        [$this->pattern, $this->template] = $this->compile($path);
    }

    /**
     * Match a (already-normalized) request path against this route.
     *
     * @return array<string, string>|null extracted params on match, null otherwise.
     *         Static routes return an empty array.
     */
    public function matchPath(string $path): ?array
    {
        if (preg_match($this->pattern, $path, $matches) !== 1) {
            return null;
        }

        // A parameter is one segment, so a pattern that can match a slash
        // (`{rest:.+}`) does not reach into the next one.
        foreach ($matches as $name => $value) {
            if (is_string($name) && str_contains($value, '/')) {
                return null;
            }
        }

        // Keep only named captures, url-decoded (e.g. "john%20doe" => "john doe").
        // Note: a percent-encoded slash (%2F) decodes to a literal "/" inside a
        // single param, intentional since matching already happened per-segment.
        $params = [];
        foreach ($matches as $name => $value) {
            if (is_string($name)) {
                $params[$name] = rawurldecode($value);
            }
        }

        return $params;
    }

    /**
     * $path with each named parameter's segment replaced by its {name}, as
     * sent rather than decoded, so the rest of the path reads as it arrived.
     *
     * @param list<string> $names
     */
    public function mask(string $path, array $names): string
    {
        if (preg_match($this->pattern, $path, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return $path;
        }

        $spans = [];
        foreach ($names as $name) {
            if (isset($matches[$name])) {
                $spans[$matches[$name][1]] = [strlen($matches[$name][0]), '{' . $name . '}'];
            }
        }

        krsort($spans);
        foreach ($spans as $offset => [$length, $placeholder]) {
            $path = substr_replace($path, $placeholder, $offset, $length);
        }

        return $path;
    }

    /**
     * Turn "/users/{id}" into "#^/users/(?P<id>[^/]+)$#": literal segments
     * are regex-escaped, and a {name} placeholder becomes a named capture
     * that stops at a slash (one path segment). {name:pattern} captures only
     * what the pattern matches, so `/album/{hash:[0-9a-f]{32}}` leaves any
     * other value to the next route, or to a 404. The pattern is matched
     * against the segment as sent, percent-encoding and all. It may hold
     * braces of its own; a group in it should not capture: `(?:a|b)`.
     *
     * @return array{string, string} the regex, and the path as a template
     */
    private function compile(string $path): array
    {
        $regex = '';
        $template = '';
        $seen = [];
        $at = 0;
        $length = strlen($path);

        while ($at < $length) {
            $open = strpos($path, '{', $at);

            if ($open === false) {
                $regex .= preg_quote(substr($path, $at), '#');
                $template .= substr($path, $at);
                break;
            }

            $regex .= preg_quote(substr($path, $at, $open - $at), '#');
            $template .= substr($path, $at, $open - $at);
            [$name, $pattern, $at] = $this->placeholder($path, $open);

            if (isset($seen[$name])) {
                throw new \InvalidArgumentException(
                    "Route \"{$path}\" declares parameter {{$name}} more than once."
                );
            }

            $seen[$name] = true;
            $regex .= '(?P<' . $name . '>' . ($pattern ?? '[^/]+') . ')';
            $template .= '{' . $name . '}';
        }

        return ['#^' . $regex . '$#', $template];
    }

    /**
     * The placeholder that opens at $open: its name, its pattern (null for
     * none) and where the path goes on after it. The closing brace is the
     * one that balances the opening, so a pattern's own {32} stays inside.
     *
     * @return array{string, ?string, int}
     */
    private function placeholder(string $path, int $open): array
    {
        $depth = 0;

        for ($i = $open, $length = strlen($path); $i < $length; $i++) {
            if ($path[$i] === '\\') {
                $i++;
                continue;
            }

            if ($path[$i] === '{') {
                $depth++;
            } elseif ($path[$i] === '}' && --$depth === 0) {
                break;
            }
        }

        if ($depth !== 0) {
            throw new \InvalidArgumentException("Route \"{$path}\" opens a placeholder at offset {$open} that is never closed.");
        }

        $inner = substr($path, $open + 1, $i - $open - 1);

        if (preg_match('/^(\w+)(?::(.+))?$/s', $inner, $m) !== 1) {
            throw new \InvalidArgumentException(
                "Route \"{$path}\" has a placeholder {{$inner}}: write {name} or {name:pattern}, the name in letters, digits and underscores."
            );
        }

        // The regex is #-delimited: a bare # in the pattern is escaped, one
        // already escaped is left.
        $pattern = isset($m[2]) ? preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)#/', '$1\\#', $m[2]) : null;

        if ($pattern !== null && @preg_match('#^(?:' . $pattern . ')$#', '') === false) {
            throw new \InvalidArgumentException(
                "Route \"{$path}\" gives {{$m[1]}} a pattern PCRE refuses ({$m[2]}): " . preg_last_error_msg() . '.'
            );
        }

        return [$m[1], $pattern === null ? null : '(?:' . $pattern . ')', $i + 1];
    }
}
