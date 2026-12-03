<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

use SharpPhp\Runtime\System\ObjectDisposedException;

/**
 * System.IO.StreamReader: reads a text file. A byte order mark names its encoding (UTF-8, UTF-16, UTF-32) and is
 * skipped, as in .NET; without one the text is UTF-8, or the given encoding. Invalid UTF-8 becomes U+FFFD.
 *
 *   using (var reader = new StreamReader("data.csv"))
 *   {
 *       while (!reader.EndOfStream) Console.WriteLine(reader.ReadLine());
 *   }
 */
class StreamReader extends TextReader
{
    /** @var resource|null */
    private $handle;

    /** Characters read from the file and not yet returned. */
    private string $buffer = '';

    private ?Stream $stream = null;

    private bool $leaveOpen = false;

    /** (path) or (stream): a reader of a file or of a stream, which it closes when it is disposed. */
    public function __construct(
        string|Stream $path,
        mixed $encoding = null,
        bool $detectEncodingFromByteOrderMarks = true,
        int $bufferSize = -1,
        bool $leaveOpen = false,
    ) {
        if ($bufferSize === 0 || $bufferSize < -1) {
            throw new \SharpPhp\Runtime\System\ArgumentOutOfRangeException('bufferSize', 'Positive number required.');
        }
        // (path, bool detectEncodingFromByteOrderMarks), as .NET has it.
        if (is_bool($encoding)) {
            [$detectEncodingFromByteOrderMarks, $encoding] = [$encoding, null];
        }
        if ($path instanceof Stream) {
            $this->stream = $path;
            $this->leaveOpen = $leaveOpen;
            $this->handle = $path->open();
            $this->begin($encoding, $detectEncodingFromByteOrderMarks);

            return;
        }
        $full = FileSystem::fullPath($path);
        FileSystem::requireReadableFile($full);
        $handle = @fopen($full, 'rb');
        if ($handle === false) {
            throw FileSystem::error($full);
        }
        $this->handle = $handle;
        $this->begin($encoding, $detectEncodingFromByteOrderMarks);
    }

    /**
     * Skips a byte order mark, whose encoding then wins over the given one (as in .NET), and reads text of another
     * encoding than UTF-8 as UTF-8. Without detection, only the mark of the reader's own encoding (UTF-8 when none is
     * given) is skipped, as .NET does. A stream that cannot seek is not looked at for a mark.
     */
    private function begin(mixed $encoding, bool $detect): void
    {
        if ($this->handle === null) {
            return;
        }
        $encoding = $encoding instanceof \SharpPhp\Runtime\System\Text\Encoding ? $encoding : null;
        if (stream_get_meta_data($this->handle)['seekable']) {
            $start = (int) ftell($this->handle);
            $head = (string) fread($this->handle, 4);
            $own = FileSystem::preamble($encoding ?? \SharpPhp\Runtime\System\Text\Encoding::$UTF8);
            $found = $detect ? FileSystem::detectEncoding($head) : null;
            $skip = $found[1] ?? ($own !== '' && str_starts_with($head, $own) ? strlen($own) : 0);
            if ($found !== null) {
                $encoding = $found[0];
            }
            fseek($this->handle, $start + $skip);
        }
        $name = $encoding?->phpName() ?? 'UTF-8';
        if (!in_array($name, ['UTF-8', 'ASCII'], true)) {
            stream_filter_append($this->handle, "convert.iconv.$name/UTF-8", STREAM_FILTER_READ);
        }
    }

    /** True when everything has been read. */
    public bool $EndOfStream {
        get => $this->peek() === -1;
    }

    /**
     * reader.Peek(): the next character's code without reading it, or -1 at the end of the file
     * (then EndOfStream is true).
     */
    public function peek(): int
    {
        $this->fill();

        return $this->buffer === '' ? -1 : mb_ord(mb_substr($this->buffer, 0, 1));
    }

    /**
     * reader.Read(): the next character's code, or -1 at the end. A character above U+FFFF is one
     * code point here, not two UTF-16 chars as in .NET.
     */
    public function read(): int
    {
        $this->fill();
        if ($this->buffer === '') {
            return -1;
        }
        $c = mb_substr($this->buffer, 0, 1);
        $this->buffer = substr($this->buffer, strlen($c));

        return mb_ord($c);
    }

    /**
     * reader.ReadLine(): the next line without its line break (\n, \r\n or \r), "" for an empty
     * line, or null at the end of the file.
     */
    public function readLine(): ?string
    {
        $this->fill();
        if ($this->buffer === '') {
            return null;
        }
        // Whole lines at a time: much faster than character by character.
        while (!preg_match('/\r\n|\n|\r(?!$)/', $this->buffer, $m, PREG_OFFSET_CAPTURE) && $this->more()) {
        }
        if (preg_match('/\r\n|\n|\r/', $this->buffer, $m, PREG_OFFSET_CAPTURE) === 1) {
            [$break, $at] = $m[0];
            $line = substr($this->buffer, 0, $at);
            $this->buffer = substr($this->buffer, $at + strlen($break));

            return $line;
        }
        $line = $this->buffer;
        $this->buffer = '';

        return $line;
    }

    /** reader.ReadToEnd(): the rest of the file ("" at the end). */
    public function readToEnd(): string
    {
        while ($this->more()) {
        }
        $text = $this->buffer;
        $this->buffer = '';

        return $text;
    }

    /**
     * reader.Dispose() (a using block): closes the file; a later read that needs more of the file
     * throws ObjectDisposedException.
     */
    public function dispose(): void
    {
        if (is_resource($this->handle)) {
            $this->stream !== null ? ($this->leaveOpen ? null : $this->stream->dispose()) : fclose($this->handle);
        }
        $this->handle = null;
        $this->buffer = ''; // what was read ahead cannot be read any more
    }

    private function fill(): void
    {
        if ($this->buffer === '') {
            $this->more();
        }
    }

    /** Reads more of the file into the buffer (whole UTF-8 characters); false at the end. */
    private function more(): bool
    {
        if ($this->handle === null) {
            throw new ObjectDisposedException('StreamReader', 'Cannot read from a closed TextReader.');
        }
        if (feof($this->handle)) {
            return false;
        }
        $chunk = fread($this->handle, 8192);
        if ($chunk === false || $chunk === '') {
            return false;
        }
        // Do not split a UTF-8 character between two reads.
        while (!mb_check_encoding($chunk, 'UTF-8') && !feof($this->handle) && strlen($chunk) < 8196) {
            $next = fread($this->handle, 1);
            if ($next === false || $next === '') {
                break;
            }
            $chunk .= $next;
        }
        $this->buffer .= FileSystem::scrub($chunk);

        return true;
    }
}
