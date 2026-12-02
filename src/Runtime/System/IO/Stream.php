<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\IDisposable;
use SharpPhp\Runtime\System\IAsyncDisposable;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\System\ObjectDisposedException;
use SharpPhp\Runtime\System\Threading\Tasks\Task;

/**
 * System.IO.Stream: bytes to read and write, over a PHP stream (memory, a file).
 */
abstract class Stream implements IDisposable, IAsyncDisposable
{
    /** @var resource|null */
    protected $handle;

    public bool $CanRead {
        get => $this->handle !== null;
    }

    public bool $CanWrite {
        get => $this->handle !== null && $this->writable;
    }

    public bool $CanSeek {
        get => $this->handle !== null;
    }

    public int $Length {
        get => (int) (fstat($this->open())['size'] ?? 0);
    }

    public int $Position {
        get => (int) ftell($this->open());
        set {
            fseek($this->open(), $value);
        }
    }

    /** @param resource $handle */
    protected function __construct($handle, private readonly bool $writable = true)
    {
        $this->handle = $handle;
    }

    /** The next byte, or -1 at the end. */
    public function readByte(): int
    {
        $byte = fread($this->open(), 1);

        return $byte === false || $byte === '' ? -1 : ord($byte);
    }

    /**
     * Reads up to $count bytes into the array; how many it read, 0 at the end.
     *
     * @param Array_<int> $buffer
     * @sharp-param byte[] $buffer
     */
    public function read(Array_ $buffer, int $offset = 0, ?int $count = null): int
    {
        $count ??= count($buffer->items) - $offset;
        $bytes = $count > 0 ? (string) fread($this->open(), $count) : '';
        foreach (Array_::bytes($bytes)->items as $i => $byte) {
            $buffer->items[$offset + $i] = $byte;
        }

        return strlen($bytes);
    }

    /** Writes a byte. */
    public function writeByte(int $value): void
    {
        /** @var Array_<int> $byte */
        $byte = new Array_([$value & 255], 'byte');
        $this->write($byte);
    }

    /**
     * Writes the bytes, or some of them.
     *
     * @param Array_<int> $buffer
     * @sharp-param byte[] $buffer
     */
    public function write(Array_ $buffer, int $offset = 0, ?int $count = null): void
    {
        if (!$this->writable) {
            throw new NotSupportedException('Stream does not support writing.');
        }
        $items = array_slice($buffer->items, $offset, $count);
        fwrite($this->open(), $items === [] ? '' : pack('C*', ...$items));
    }

    /**
     * @param Array_<int> $buffer
     * @sharp-param byte[] $buffer
     * @return Task<mixed>
     * @sharp-return Task
     */
    public function writeAsync(Array_ $buffer, int $offset = 0, ?int $count = null, mixed $cancellationToken = null): Task
    {
        $this->write($buffer, $offset, $count);

        return Task::$CompletedTask;
    }

    /**
     * @param Array_<int> $buffer
     * @sharp-param byte[] $buffer
     * @return Task<mixed>
     * @sharp-return Task<int>
     */
    public function readAsync(Array_ $buffer, int $offset = 0, ?int $count = null, mixed $cancellationToken = null): Task
    {
        return Task::fromResult($this->read($buffer, $offset, $count));
    }

    /** Moves the position. */
    public function seek(int $offset, SeekOrigin $origin = SeekOrigin::Begin): int
    {
        fseek($this->open(), $offset, match ($origin) {
            SeekOrigin::Begin => SEEK_SET,
            SeekOrigin::Current => SEEK_CUR,
            SeekOrigin::End => SEEK_END,
        });

        return $this->Position;
    }

    /** Cuts it, or makes it longer with zeros. */
    public function setLength(int $value): void
    {
        ftruncate($this->open(), max(0, $value));
    }

    /** Copies what is left to another stream. */
    public function copyTo(Stream $destination): void
    {
        $rest = $this->rest();
        fwrite($destination->open(), $rest);
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task
     */
    public function copyToAsync(Stream $destination): Task
    {
        $this->copyTo($destination);

        return Task::$CompletedTask;
    }

    public function flush(): void
    {
        fflush($this->open());
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task
     */
    public function flushAsync(): Task
    {
        $this->flush();

        return Task::$CompletedTask;
    }

    public function close(): void
    {
        $this->dispose();
    }

    public function dispose(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }

    /**
     * @return Task<mixed>
     * @sharp-return ValueTask
     */
    public function disposeAsync(): Task
    {
        $this->dispose();

        return Task::$CompletedTask;
    }

    /**
     * What is left to read, as bytes.
     *
     * @internal
     */
    public function rest(): string
    {
        return (string) stream_get_contents($this->open());
    }

    /**
     * @internal
     * @return resource
     */
    public function open()
    {
        return $this->handle ?? throw new ObjectDisposedException(null, 'Cannot access a closed Stream.');
    }

    /** @internal */
    protected static function requireRange(int $offset, int $count, int $length): void
    {
        if ($offset < 0 || $count < 0 || $offset + $count > $length) {
            throw new ArgumentException('Offset and length were out of bounds for the array or count is greater than the number of elements from index to the end of the source collection.');
        }
    }
}
