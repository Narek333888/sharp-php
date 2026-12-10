<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

use SharpPhp\Runtime\System\ObjectDisposedException;
use SharpPhp\Runtime\System\Text\Encoding;

/**
 * System.IO.StreamWriter: writes a text file, replacing it or appending to it: UTF-8 without a byte order mark, or
 * the given encoding, whose preamble (the byte order mark of Encoding.UTF8, Unicode, UTF32) starts a new or empty
 * file, as in .NET. What is written reaches the file on Flush() and Dispose() (a using block), or at once with
 * AutoFlush.
 *
 *   using (var writer = new StreamWriter("report.txt"))
 *   {
 *       writer.WriteLine("Name;Total");
 *   }
 */
class StreamWriter extends TextWriter
{
    /** @var resource|null */
    private $handle;

    private string $pending = '';

    /** Write to the file after every Write. */
    public bool $AutoFlush = false;

    private ?Stream $stream = null;

    private bool $leaveOpen = false;

    /** The encoding of the bytes written; null for UTF-8 without a byte order mark. */
    private ?Encoding $encoding = null;

    /**
     * (path[, append[, encoding[, bufferSize]]]) or (stream[, encoding[, bufferSize[, leaveOpen]]]): a writer of a
     * file or of a stream, which it closes when it is disposed (unless leaveOpen).
     */
    public function __construct(string|Stream $path, mixed $append = false, mixed $encoding = null, mixed $bufferSize = -1, bool $leaveOpen = false)
    {
        // The overloads of a stream put the encoding second: (stream, encoding, bufferSize, leaveOpen).
        if ($path instanceof Stream || $append instanceof Encoding) {
            [$encoding, $bufferSize, $leaveOpen] = [
                $append instanceof Encoding ? $append : $encoding,
                is_int($encoding) ? $encoding : $bufferSize,
                is_bool($bufferSize) ? $bufferSize : $leaveOpen,
            ];
        }
        if (!is_int($bufferSize) || $bufferSize === 0 || $bufferSize < -1) {
            throw new \SharpPhp\Runtime\System\ArgumentOutOfRangeException('bufferSize', 'Positive number required.');
        }
        $this->encoding = $encoding instanceof Encoding ? $encoding : null;
        $preamble = FileSystem::preamble($this->encoding);
        if ($path instanceof Stream) {
            $this->stream = $path;
            $this->leaveOpen = $leaveOpen;
            $this->handle = $path->open();
            // .NET writes the preamble at the start of a stream only.
            if ($preamble !== '' && (!stream_get_meta_data($this->handle)['seekable'] || ftell($this->handle) === 0)) {
                fwrite($this->handle, $preamble);
            }

            return;
        }
        $append = $append === true;
        $full = FileSystem::fullPath($path);
        clearstatcache(true, $full);
        if (is_dir($full)) {
            throw FileSystem::accessDenied($full);
        }
        $fresh = !$append || !is_file($full) || filesize($full) === 0;
        $handle = @fopen($full, $append ? 'ab' : 'wb');
        if ($handle === false) {
            throw FileSystem::error($full);
        }
        $this->handle = $handle;
        if ($fresh && $preamble !== '') {
            fwrite($handle, $preamble);
        }
    }

    protected function append(string $text): void
    {
        if ($this->handle === null) {
            throw new ObjectDisposedException('StreamWriter', 'Cannot write to a closed TextWriter.');
        }
        $this->pending .= $text;
        if ($this->AutoFlush || strlen($this->pending) > 65536) {
            $this->flush();
        }
    }

    /**
     * writer.Flush(): writes the pending text to the file (Write collects it until Flush, Dispose
     * or 64 KB, or writes at once with AutoFlush).
     */
    public function flush(): void
    {
        if ($this->handle === null) {
            throw new ObjectDisposedException('StreamWriter', 'Cannot write to a closed TextWriter.');
        }
        if ($this->pending !== '') {
            fwrite($this->handle, FileSystem::encode($this->pending, $this->encoding));
            fflush($this->handle);
            $this->pending = '';
        }
    }

    /**
     * writer.Dispose() (a using block): writes the pending text and closes the file; Write then
     * throws ObjectDisposedException. A second Dispose does nothing.
     */
    public function dispose(): void
    {
        if ($this->handle === null) {
            return;
        }
        $this->flush();
        if (is_resource($this->handle)) {
            $this->stream !== null ? ($this->leaveOpen ? null : $this->stream->dispose()) : fclose($this->handle);
        }
        $this->handle = null;
    }

    /**
     * When PHP frees a writer that was not disposed, it disposes it: the pending text still reaches
     * the file, where .NET would lose it.
     */
    public function __destruct()
    {
        // A writer that was never disposed still writes what it has, as .NET's finalizer would not:
        // PHP frees it at a known point, so nothing is lost.
        $this->dispose();
    }

    /** Write(format, (object[])null) throws for "arg", as .NET's StreamWriter does. */
    protected function nullArgumentsName(): string
    {
        return 'arg';
    }

    /** Write(format, args) gives an IFormattable argument no provider, as .NET's StreamWriter does. */
    protected function formatArgumentsProvider(): ?\SharpPhp\Runtime\System\IFormatProvider
    {
        return null;
    }
}
