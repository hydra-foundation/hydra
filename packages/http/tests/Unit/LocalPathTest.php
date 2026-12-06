<?php

declare(strict_types=1);

namespace Hydra\Http\Tests\Unit;

use Hydra\Http\LocalPath;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What counts as a path on this site, safe to redirect to. */
#[CoversClass(LocalPath::class)]
final class LocalPathTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function paths(): iterable
    {
        yield 'root' => ['/', true];
        yield 'a page, its query and fragment' => ['/album/x?y=1&z=%2F#tracks', true];
        yield 'empty' => ['', false];
        yield 'relative' => ['album/x', false];
        yield 'scheme relative' => ['//evil.example/x', false];
        yield 'backslash, read as //' => ['/\\evil.example', false];
        yield 'a backslash later on' => ['/a\\b', false];
        yield 'absolute' => ['https://evil.example/', false];
        yield 'a newline' => ["/a\nLocation: //evil.example", false];
        yield 'a tab' => ["/\t/evil.example", false];
        yield 'DEL' => ["/a\x7f", false];
        yield 'too long' => ['/' . str_repeat('a', LocalPath::MAX), false];
    }

    #[DataProvider('paths')]
    public function test_a_path_on_this_site_and_nothing_else(string $path, bool $local): void
    {
        $this->assertSame($local, LocalPath::is($path));
    }
}
