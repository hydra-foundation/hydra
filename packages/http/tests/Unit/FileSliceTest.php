<?php

declare(strict_types=1);

namespace Hydra\Http\Tests\Unit;

use Hydra\Http\FileSlice;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FileSlice::class)]
final class FileSliceTest extends TestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'slice');
        file_put_contents($this->file, '0123456789abcdef');
    }

    protected function tearDown(): void
    {
        if ($this->file !== '' && is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function test_it_reads_only_its_part_of_the_file(): void
    {
        $slice = new FileSlice($this->file, 4, 6);

        $this->assertSame(6, $slice->getSize());
        $this->assertSame('456', $slice->read(3));
        $this->assertSame(3, $slice->tell());
        $this->assertSame('789', $slice->read(100));
        $this->assertTrue($slice->eof());
        $this->assertSame('', $slice->read(1));
        $this->assertSame('456789', (string) $slice);
    }

    public function test_it_seeks_within_the_slice_only(): void
    {
        $slice = new FileSlice($this->file, 10, 6);
        $slice->read(2);

        $slice->seek(-2, SEEK_END);
        $this->assertSame('ef', $slice->getContents());

        $slice->seek(1);
        $slice->seek(1, SEEK_CUR);
        $this->assertSame('cd', $slice->read(2));

        $this->expectException(\RuntimeException::class);
        $slice->seek(7);
    }

    public function test_it_is_read_only_and_closes(): void
    {
        $slice = new FileSlice($this->file, 0, 4);
        $this->assertFalse($slice->isWritable());
        $this->assertTrue($slice->isReadable());
        $this->assertSame($this->file, $slice->getMetadata('uri'));

        $slice->close();
        $this->assertFalse($slice->isReadable());
        $this->assertSame('', (string) $slice, 'never throws from __toString');

        $this->expectException(\RuntimeException::class);
        $slice->write('x');
    }

    public function test_a_file_that_shrank_ends_the_slice(): void
    {
        $slice = new FileSlice($this->file, 12, 4);
        file_put_contents($this->file, 'short');

        $this->assertSame('', $slice->getContents());
        $this->assertTrue($slice->eof());
    }

    public function test_a_missing_file_fails_on_read_not_on_construction(): void
    {
        $slice = new FileSlice($this->file . '.gone', 0, 4);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not open');
        $slice->read(4);
    }

    public function test_a_negative_offset_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FileSlice($this->file, -1, 4);
    }
}
