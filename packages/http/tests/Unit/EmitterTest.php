<?php

declare(strict_types=1);

namespace Hydra\Http\Tests\Unit;

use Hydra\Http\Emitter;
use Hydra\Http\FileSlice;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The CLI SAPI records no headers, so the header lines are read through the
 * constructor's stand-in for header() and only the body through real output.
 */
#[CoversClass(Emitter::class)]
final class EmitterTest extends TestCase
{
    /**
     * Runs in its own process so emit()'s header() calls and the headers_sent()
     * guard are isolated from the rest of the suite. PHPUnit keeps an output
     * buffer open, so headers_sent() reports false and the guard lets the emit
     * proceed; a nested buffer captures the body the Emitter echoes.
     */
    #[RunInSeparateProcess]
    public function test_emits_body_to_output(): void
    {
        $psr17 = new Psr17Factory;
        $response = $psr17->createResponse(200)
            ->withBody($psr17->createStream('hello world'));

        ob_start();
        (new Emitter)->emit($response);
        $output = ob_get_clean();

        $this->assertSame('hello world', $output);
    }

    /**
     * A body larger than a chunk comes out whole and in order, from the start
     * even when the stream was left at its end, and a file body is read from
     * disk as it goes rather than copied first.
     */
    #[RunInSeparateProcess]
    public function test_a_large_body_is_emitted_in_chunks_from_the_start(): void
    {
        $psr17 = new Psr17Factory;
        $data = random_bytes(Emitter::CHUNK * 3 + 17);
        $stream = $psr17->createStream($data);
        $stream->getContents(); // left at the end

        ob_start();
        (new Emitter)->emit($psr17->createResponse(200)->withBody($stream));
        $output = ob_get_clean();

        $this->assertSame($data, $output);

        $file = tempnam(sys_get_temp_dir(), 'emit');
        file_put_contents($file, $data);

        ob_start();
        (new Emitter)->emit($psr17->createResponse(206)->withBody(new FileSlice($file, 10, Emitter::CHUNK + 5)));
        $slice = ob_get_clean();
        unlink($file);

        $this->assertSame(substr($data, 10, Emitter::CHUNK + 5), $slice);
    }

    /**
     * A body that cannot be read in chunks is written as its string, and a
     * file that shrank while it was being sent ends the body rather than
     * spinning on reads that return nothing.
     */
    #[RunInSeparateProcess]
    public function test_an_unreadable_body_and_a_shrunk_file_end_cleanly(): void
    {
        $psr17 = new Psr17Factory;
        $file = tempnam(sys_get_temp_dir(), 'emit');
        file_put_contents($file, str_repeat('x', 100));

        $closed = new FileSlice($file, 0, 100);
        $closed->close();

        ob_start();
        (new Emitter)->emit($psr17->createResponse(200)->withBody($closed));
        $this->assertSame('', ob_get_clean());

        $shrinking = new FileSlice($file, 50, 50);
        file_put_contents($file, 'short');

        ob_start();
        (new Emitter)->emit($psr17->createResponse(206)->withBody($shrinking));
        $this->assertSame('', ob_get_clean());
        unlink($file);
    }

    #[RunInSeparateProcess]
    public function test_a_name_replaces_on_its_first_value_and_appends_after_it(): void
    {
        $calls = [];
        $response = (new Psr17Factory)->createResponse(304)
            ->withHeader('Cache-Control', 'public, max-age=0')
            ->withHeader('Set-Cookie', ['a=1', 'b=2']);

        ob_start();
        (new Emitter(function (string $line, bool $replace, int $code = 0) use (&$calls): void {
            $calls[] = [$line, $replace];
        }))->emit($response);
        ob_end_clean();

        $this->assertSame([
            ['HTTP/1.1 304 Not Modified', true],
            ['Cache-Control: public, max-age=0', true],
            ['Set-Cookie: a=1', true],
            ['Set-Cookie: b=2', false],
        ], $calls);
    }
}
