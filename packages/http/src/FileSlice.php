<?php

declare(strict_types=1);

namespace Hydra\Http;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * A read-only stream over part of a file: $length bytes from $offset. The
 * body of a 206, so a range is read from disk as the emitter asks for it
 * rather than copied into memory first. The file is opened on the first
 * read, so a slice nobody emits costs nothing.
 */
final class FileSlice implements StreamInterface
{
    /** @var resource|null */
    private $handle = null;

    /** Bytes read from the start of the slice. */
    private int $position = 0;

    private bool $detached = false;

    public function __construct(
        private readonly string $path,
        private readonly int $offset,
        private readonly int $length,
    ) {
        if ($offset < 0 || $length < 0) {
            throw new \InvalidArgumentException("A file slice has a non-negative offset and length; got {$offset} and {$length}.");
        }
    }

    public function __toString(): string
    {
        try {
            $this->rewind();

            return $this->getContents();
        } catch (RuntimeException) {
            // PSR-7: __toString must not throw.
            return '';
        }
    }

    public function close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
        }

        $this->handle = null;
        $this->detached = true;
    }

    public function detach()
    {
        $handle = $this->handle;
        $this->handle = null;
        $this->detached = true;

        return $handle;
    }

    public function getSize(): int
    {
        return $this->length;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= $this->length;
    }

    public function isSeekable(): bool
    {
        return !$this->detached;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $target = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => $this->length + $offset,
            default => throw new RuntimeException("Unknown whence {$whence}."),
        };

        if ($this->detached || $target < 0 || $target > $this->length) {
            throw new RuntimeException("Cannot seek to {$target} in a slice of {$this->length} bytes.");
        }

        $this->position = $target;

        if ($this->handle !== null) {
            fseek($this->handle, $this->offset + $target);
        }
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('A file slice is read-only.');
    }

    public function isReadable(): bool
    {
        return !$this->detached;
    }

    public function read(int $length): string
    {
        $length = min($length, $this->length - $this->position);

        if ($length <= 0) {
            return '';
        }

        $bytes = fread($this->open(), $length);

        if ($bytes === false) {
            throw new RuntimeException("Could not read {$this->path}.");
        }

        $this->position += strlen($bytes);

        // A file that shrank under us ends the slice rather than looping.
        if ($bytes === '') {
            $this->position = $this->length;
        }

        return $bytes;
    }

    public function getContents(): string
    {
        $contents = '';

        while (!$this->eof()) {
            $contents .= $this->read(Emitter::CHUNK);
        }

        return $contents;
    }

    public function getMetadata(?string $key = null): mixed
    {
        $metadata = ['uri' => $this->path, 'seekable' => $this->isSeekable(), 'mode' => 'rb'];

        return $key === null ? $metadata : ($metadata[$key] ?? null);
    }

    /** @return resource */
    private function open()
    {
        if ($this->detached) {
            throw new RuntimeException('The file slice was closed.');
        }

        if ($this->handle === null) {
            $handle = @fopen($this->path, 'rb');

            if ($handle === false) {
                throw new RuntimeException("Could not open {$this->path} to send it.");
            }

            $this->handle = $handle;
            fseek($handle, $this->offset + $this->position);
        }

        return $this->handle;
    }
}
