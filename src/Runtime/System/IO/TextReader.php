<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

use SharpPhp\Runtime\System\IDisposable;
use SharpPhp\Runtime\System\Threading\Tasks\Task;

/**
 * System.IO.TextReader: reads text a character or a line at a time (StreamReader, StringReader).
 *
 *   using var reader = new StreamReader("data.txt");
 *   string? line;
 *   while ((line = reader.ReadLine()) != null) { ... }
 */
abstract class TextReader implements IDisposable
{
    /** The next character's code without reading it, or -1 at the end. */
    abstract public function peek(): int;

    /** The next character's code, or -1 at the end. */
    abstract public function read(): int;

    /** The next line without its line break (\n, \r\n or \r), or null at the end. */
    public function readLine(): ?string
    {
        if ($this->peek() === -1) {
            return null;
        }
        $line = '';
        while (($c = $this->read()) !== -1) {
            if ($c === 10) {
                break;
            }
            if ($c === 13) {
                if ($this->peek() === 10) {
                    $this->read();
                }
                break;
            }
            $line .= mb_chr($c);
        }

        return $line;
    }

    /** The rest of the text. */
    public function readToEnd(): string
    {
        $text = '';
        while (($c = $this->read()) !== -1) {
            $text .= mb_chr($c);
        }

        return $text;
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<string?>
     */
    public function readLineAsync(): Task
    {
        return Task::fromResult($this->readLine());
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<string>
     */
    public function readToEndAsync(): Task
    {
        return Task::fromResult($this->readToEnd());
    }

    /** reader.Close(): the same as Dispose(). */
    public function close(): void
    {
        $this->dispose();
    }

    /**
     * reader.Dispose() (a using block): releases what the reader holds: StreamReader closes its
     * file, a StringReader holds nothing.
     */
    public function dispose(): void
    {
    }
}
