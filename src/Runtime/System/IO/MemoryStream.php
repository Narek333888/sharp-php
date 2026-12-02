<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

use SharpPhp\Runtime\System\Array_;

/**
 * System.IO.MemoryStream: bytes in memory.
 *
 *   using var ms = new MemoryStream();
 *   ms.Write(bytes);
 *   byte[] all = ms.ToArray();
 */
final class MemoryStream extends Stream
{
    /**
     * (), (capacity), (bytes): the bytes to read, which it may not write after.
     *
     * @param Array_<int>|int|null $buffer
     * @sharp-param byte[] $buffer
     */
    public function __construct(Array_|int|null $buffer = null, bool $writable = true)
    {
        $handle = fopen('php://memory', 'w+b');
        if ($handle === false) {
            throw new IOException('Memory is not available.');
        }
        if ($buffer instanceof Array_ && $buffer->items !== []) {
            fwrite($handle, pack('C*', ...$buffer->items));
            rewind($handle);
        }
        parent::__construct($handle, $writable);
    }

    public int $Capacity {
        get => $this->Length;
    }

    /**
     * All the bytes, wherever the position is.
     *
     * @return Array_<int>
     * @sharp-return byte[]
     */
    public function toArray(): Array_
    {
        $position = $this->Position;
        rewind($this->open());
        $bytes = $this->rest();
        $this->Position = $position;

        return Array_::bytes($bytes);
    }

    /** Writes all of it to another stream. */
    public function writeTo(Stream $stream): void
    {
        $stream->write($this->toArray());
    }

    /**
     * @return Array_<int>
     * @sharp-return byte[]
     */
    public function getBuffer(): Array_
    {
        return $this->toArray();
    }
}
