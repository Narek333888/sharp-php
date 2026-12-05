<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\IDisposable;
use SharpPhp\Runtime\System\Threading\Tasks\Task;

/**
 * System.IO.TextWriter: writes text (StreamWriter, StringWriter).
 *
 *   using var writer = new StreamWriter("log.txt", append: true);
 *   writer.WriteLine($"{DateTime.Now:HH:mm} started");
 */
abstract class TextWriter implements IDisposable
{
    /** What WriteLine() ends a line with: Environment.NewLine ("\n" on Linux and macOS, "\r\n" on Windows), as .NET's. */
    public string $NewLine = PHP_EOL;

    abstract protected function append(string $text): void;

    /**
     * Writes a value as text (true is "True", a double 0.5 is "0.5"), or a composite format: Write("{0} items", n).
     *
     * @sharp-typed-numbers $value
     * @sharp-typed-numbers $args
     * @sharp-null-params arg
     */
    public function write(mixed $value = '', mixed ...$args): void
    {
        $this->append($args !== [] && is_string($value) ? \SharpPhp\Runtime\System\String_::format($value, ...$args) : Op::written($value));
    }

    /**
     * @sharp-typed-numbers $value
     * @sharp-typed-numbers $args
     * @sharp-null-params arg
     */
    public function writeLine(mixed $value = '', mixed ...$args): void
    {
        $this->write($value, ...$args);
        $this->append($this->NewLine);
    }

    /** @return Task<mixed> */
    public function writeAsync(mixed $value = ''): Task
    {
        $this->write($value);

        return Task::fromResult(null);
    }

    /** @return Task<mixed> */
    public function writeLineAsync(mixed $value = ''): Task
    {
        $this->writeLine($value);

        return Task::fromResult(null);
    }

    /**
     * writer.Flush(): passes buffered text on to the destination; StreamWriter writes it to the
     * file, a StringWriter has nothing to flush.
     */
    public function flush(): void {}

    /** @return Task<mixed> */
    public function flushAsync(): Task
    {
        $this->flush();

        return Task::fromResult(null);
    }

    /** writer.Close(): the same as Dispose(). */
    public function close(): void
    {
        $this->dispose();
    }

    /** writer.Dispose() (a using block): flushes the writer; StreamWriter also closes its file. */
    public function dispose(): void
    {
        $this->flush();
    }
}
