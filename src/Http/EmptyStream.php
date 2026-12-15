<?php

declare(strict_types=1);

namespace MethorZ\HttpCache\Http;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Read-only stream without content
 *
 * Body of a 304 Not Modified response. It needs no stream factory, so the
 * middleware stays free of a PSR-17 dependency, and it implements the PSR-7
 * methods without parameter types so that it works with psr/http-message
 * 1.x as well as 2.x.
 *
 * @internal
 */
final class EmptyStream implements StreamInterface
{
    public function __toString(): string
    {
        return '';
    }

    public function close(): void
    {
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): int
    {
        return 0;
    }

    public function tell(): int
    {
        return 0;
    }

    public function eof(): bool
    {
        return true;
    }

    public function isSeekable(): bool
    {
        return true;
    }

    /**
     * @param int $offset
     * @param int $whence
     *
     * @throws RuntimeException
     */
    public function seek($offset, $whence = SEEK_SET): void
    {
        if ($offset !== 0) {
            throw new RuntimeException('Cannot seek beyond the end of an empty stream');
        }
    }

    public function rewind(): void
    {
    }

    public function isWritable(): bool
    {
        return false;
    }

    /**
     * @param string $string
     *
     * @throws RuntimeException
     */
    public function write($string): int
    {
        throw new RuntimeException('Cannot write to an empty stream');
    }

    public function isReadable(): bool
    {
        return true;
    }

    /**
     * @param int $length
     */
    public function read($length): string
    {
        return '';
    }

    public function getContents(): string
    {
        return '';
    }

    /**
     * @param string|null $key
     *
     * @return array<string, mixed>|null
     */
    public function getMetadata($key = null)
    {
        return $key === null ? [] : null;
    }
}
