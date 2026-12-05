<?php

declare(strict_types=1);

namespace Hydra\Http\Tests\Unit;

use Hydra\Http\Emitter;
use Hydra\Http\FileSlice;
use Hydra\Http\Responder;
use Hydra\Http\Sendfile;
use Hydra\Http\Status;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Sendfile::class)]
#[CoversClass(Responder::class)]
#[CoversClass(FileSlice::class)]
final class SendfileTest extends TestCase
{
    private string $root = '';

    private string $file = '';

    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sendfile-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/media/A Band', 0o777, true);
        $this->file = $this->root . '/media/A Band/01 Song #1.mp3';
        file_put_contents($this->file, str_repeat('0123456789', 100));
        touch($this->file, 1_700_000_000);
        $this->psr17 = new Psr17Factory;
    }

    protected function tearDown(): void
    {
        if ($this->root === '') {
            return;
        }

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($this->root);
    }

    private function responder(Sendfile $sendfile = new Sendfile): Responder
    {
        return new Responder($this->psr17, $this->psr17, sendfile: $sendfile);
    }

    /** @param array<string, string> $headers */
    private static function get(array $headers = [], string $method = 'GET'): ServerRequest
    {
        return new ServerRequest($method, '/file', $headers);
    }

    public function test_php_sends_the_whole_file_with_validators(): void
    {
        $response = $this->responder()->file(self::get(), $this->file, 'audio/mpeg');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('1000', $response->getHeaderLine('Content-Length'));
        $this->assertSame('bytes', $response->getHeaderLine('Accept-Ranges'));
        $this->assertSame('private, no-cache', $response->getHeaderLine('Cache-Control'));
        $this->assertSame('"6553f100-3e8"', $response->getHeaderLine('ETag'));
        $this->assertSame('Tue, 14 Nov 2023 22:13:20 GMT', $response->getHeaderLine('Last-Modified'));
        $this->assertInstanceOf(FileSlice::class, $response->getBody(), 'streamed, not read into memory');
        $this->assertSame(file_get_contents($this->file), (string) $response->getBody());
        $this->assertFalse($response->hasHeader('Content-Disposition'));
    }

    public function test_one_range_is_a_206_of_just_those_bytes(): void
    {
        $response = $this->responder()->file(self::get(['Range' => 'bytes=10-19']), $this->file, 'audio/mpeg');

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('bytes 10-19/1000', $response->getHeaderLine('Content-Range'));
        $this->assertSame('10', $response->getHeaderLine('Content-Length'));
        $this->assertSame('0123456789', (string) $response->getBody());
    }

    public function test_an_open_range_runs_to_the_end_however_large(): void
    {
        $response = $this->responder()->file(self::get(['Range' => 'bytes=0-']), $this->file, 'audio/mpeg');

        $this->assertSame('bytes 0-999/1000', $response->getHeaderLine('Content-Range'));
        $this->assertSame('1000', $response->getHeaderLine('Content-Length'));
    }

    public function test_a_range_past_the_end_is_a_416(): void
    {
        $response = $this->responder()->file(self::get(['Range' => 'bytes=1000-']), $this->file, 'audio/mpeg');

        $this->assertSame(Status::RangeNotSatisfiable->value, $response->getStatusCode());
        $this->assertSame('bytes */1000', $response->getHeaderLine('Content-Range'));
        $this->assertSame('', (string) $response->getBody());
    }

    public function test_a_stale_if_range_gets_the_whole_file(): void
    {
        $stale = $this->responder()->file(self::get(['Range' => 'bytes=10-19', 'If-Range' => '"old"']), $this->file, 'audio/mpeg');
        $this->assertSame(200, $stale->getStatusCode());

        $current = $this->responder()->file(self::get(['Range' => 'bytes=10-19', 'If-Range' => '"6553f100-3e8"']), $this->file, 'audio/mpeg');
        $this->assertSame(206, $current->getStatusCode());

        $byDate = $this->responder()->file(self::get(['Range' => 'bytes=10-19', 'If-Range' => 'Tue, 14 Nov 2023 22:13:20 GMT']), $this->file, 'audio/mpeg');
        $this->assertSame(206, $byDate->getStatusCode());
    }

    public function test_a_matching_etag_is_a_304(): void
    {
        $response = $this->responder()->file(self::get(['If-None-Match' => '"6553f100-3e8"']), $this->file, 'audio/mpeg');

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }

    public function test_download_as_makes_it_an_attachment(): void
    {
        $response = $this->responder()->file(self::get(), $this->file, 'audio/mpeg', downloadAs: 'Song "1".mp3', cacheControl: 'private, max-age=60');

        $this->assertStringStartsWith('attachment; filename="Song_1_.mp3"', $response->getHeaderLine('Content-Disposition'));
        $this->assertSame('private, max-age=60', $response->getHeaderLine('Cache-Control'));
    }

    public function test_behind_nginx_a_file_in_a_location_is_handed_over_encoded(): void
    {
        $sendfile = new Sendfile(nginx: true, locations: [$this->root . '/media/' => '/_sendfile/media/']);

        $response = $this->responder($sendfile)->file(self::get(['Range' => 'bytes=10-19']), $this->file, 'audio/mpeg', 'song.mp3');

        $this->assertSame(200, $response->getStatusCode(), 'nginx answers the range');
        $this->assertSame('/_sendfile/media/A%20Band/01%20Song%20%231.mp3', $response->getHeaderLine('X-Accel-Redirect'));
        $this->assertSame('audio/mpeg', $response->getHeaderLine('Content-Type'));
        $this->assertStringStartsWith('attachment;', $response->getHeaderLine('Content-Disposition'));
        $this->assertFalse($response->hasHeader('Content-Length'));
        $this->assertSame('', (string) $response->getBody());
    }

    public function test_behind_nginx_a_file_outside_every_location_is_sent_by_php(): void
    {
        $outside = $this->root . '/elsewhere.txt';
        file_put_contents($outside, 'x');
        $sendfile = new Sendfile(nginx: true, locations: [$this->root . '/media' => '/_sendfile/media']);

        $response = $this->responder($sendfile)->file(self::get(), $outside, 'text/plain');

        $this->assertFalse($response->hasHeader('X-Accel-Redirect'));
        $this->assertSame('x', (string) $response->getBody());
    }

    public function test_a_dot_dot_or_a_symlink_cannot_reach_out_of_a_location(): void
    {
        $secret = $this->root . '/secret.txt';
        file_put_contents($secret, 's');
        symlink($secret, $this->root . '/media/link.txt');
        $sendfile = new Sendfile(nginx: true, locations: [$this->root . '/media' => '/_sendfile/media']);

        $this->assertNull($sendfile->internalUri($this->root . '/media/../secret.txt'));
        $this->assertNull($sendfile->internalUri($this->root . '/media/link.txt'));
        $this->assertNull($sendfile->internalUri($this->root . '/media-other/x'), 'a sibling with the same prefix is not inside');
        $this->assertNull((new Sendfile(locations: [$this->root . '/media' => '/m']))->internalUri($this->file), 'not behind nginx');
    }

    public function test_a_missing_file_is_the_app_s_404_to_answer(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Answer a 404 before calling it');

        $this->responder()->file(self::get(), $this->root . '/nope', 'text/plain');
    }

    public function test_a_relative_location_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Sendfile(true, ['media' => '/_sendfile/media']);
    }

    /** @return iterable<string, array{string, int, array{0: int, 1: int}|false|null}> */
    public static function ranges(): iterable
    {
        yield 'none' => ['', 100, null];
        yield 'a span' => ['bytes=0-9', 100, [0, 9]];
        yield 'open' => ['bytes=90-', 100, [90, 99]];
        yield 'suffix' => ['bytes=-10', 100, [90, 99]];
        yield 'suffix longer than the file' => ['bytes=-500', 100, [0, 99]];
        yield 'end past the file is clamped' => ['bytes=50-500', 100, [50, 99]];
        yield 'start past the end' => ['bytes=100-', 100, false];
        yield 'empty suffix' => ['bytes=-0', 100, false];
        yield 'an empty file' => ['bytes=0-', 0, false];
        yield 'backwards is ignored' => ['bytes=9-0', 100, null];
        yield 'several get the whole file' => ['bytes=0-9,20-29', 100, null];
        yield 'another unit' => ['items=0-9', 100, null];
        yield 'nothing either side' => ['bytes=-', 100, null];
    }

    /** @param array{0: int, 1: int}|false|null $expected */
    #[DataProvider('ranges')]
    public function test_range_parsing(string $header, int $size, array|false|null $expected): void
    {
        $this->assertSame($expected, Sendfile::range($header, $size));
    }

    public function test_the_emitter_s_chunk_is_what_a_slice_reads_at_once(): void
    {
        $this->assertSame(65536, Emitter::CHUNK);
    }
}
