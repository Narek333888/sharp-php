<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\Globalization\CultureInfo;
use SharpPhp\Runtime\System\IDisposable;
use SharpPhp\Runtime\System\IFormatProvider;
use SharpPhp\Runtime\System\String_;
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

    /**
     * What Write(format, (object[])null) passes for the null array: the writer throws ArgumentNullException with the
     * parameter name of its .NET class (see nullArgumentsName()).
     *
     * @internal
     */
    public const string NULL_ARGUMENTS = "\0SharpPHP: null arguments\0";

    /** The provider the writer was made with (new StringWriter(culture)); null: the current culture. */
    protected ?IFormatProvider $formatProvider = null;

    abstract protected function append(string $text): void;

    /**
     * writer.FormatProvider: what writes numbers and IFormattable values, the culture the writer was made with or
     * the current culture.
     */
    public IFormatProvider $FormatProvider {
        get => $this->formatProvider ?? CultureInfo::getCurrentCulture();
    }

    /**
     * What Write(format, args) gives an IFormattable argument: the FormatProvider (StreamWriter and the console give
     * none, as .NET's StreamWriter formats without it).
     */
    protected function formatArgumentsProvider(): ?IFormatProvider
    {
        return $this->FormatProvider;
    }

    /** The parameter of the ArgumentNullException of Write(format, (object[])null): string.Format's "args". */
    protected function nullArgumentsName(): string
    {
        return 'args';
    }

    /**
     * Writes a value as text (true is "True", a double 0.5 is "0.5", the chars of a char[]), or a composite format:
     * Write("{0} items", n). The overloads are .NET's, in its order.
     *
     * @sharp-overload fn(bool $value)
     * @sharp-overload fn(char $value)
     * @sharp-overload fn(char[]|null $buffer)
     * @sharp-overload fn(char[] $buffer, int32 $index, int32 $count)
     * @sharp-overload fn(decimal $value)
     * @sharp-overload fn(double $value)
     * @sharp-overload fn(int32 $value)
     * @sharp-overload fn(long $value)
     * @sharp-overload fn(object|null $value)
     * @sharp-overload fn(ReadOnlySpan<char> $buffer)
     * @sharp-overload fn(single $value)
     * @sharp-overload fn(string|null $value)
     * @sharp-overload fn(string $format, object|null $arg0)
     * @sharp-overload fn(string $format, object|null $arg0, object|null $arg1)
     * @sharp-overload fn(string $format, object|null $arg0, object|null $arg1, object|null $arg2)
     * @sharp-overload fn(string $format, list<object|null>|null ...$arg)
     * @sharp-overload fn(uint $value)
     * @sharp-overload fn(ulong $value)
     * @sharp-typed-numbers $value boxed
     * @sharp-typed-numbers $args
     * @sharp-null-params [\SharpPhp\Runtime\System\IO\TextWriter::NULL_ARGUMENTS]
     */
    public function write(mixed $value = '', mixed ...$args): void
    {
        if ($args === [self::NULL_ARGUMENTS]) {
            throw new \SharpPhp\Runtime\System\ArgumentNullException($this->nullArgumentsName());
        }
        $provider = $this->FormatProvider;
        $this->append($args !== [] && is_string($value)
            ? CultureInfo::using($provider, fn(): string => String_::compose($this->formatArgumentsProvider(), $value, $args))
            : CultureInfo::using($provider, static fn(): string => Op::written($value, $provider)));
    }

    /**
     * Writes a value as Write does, and a line break (NewLine). The overloads are .NET's, in its order.
     *
     * @sharp-overload fn()
     * @sharp-overload fn(bool $value)
     * @sharp-overload fn(char $value)
     * @sharp-overload fn(char[]|null $buffer)
     * @sharp-overload fn(char[] $buffer, int32 $index, int32 $count)
     * @sharp-overload fn(decimal $value)
     * @sharp-overload fn(double $value)
     * @sharp-overload fn(int32 $value)
     * @sharp-overload fn(long $value)
     * @sharp-overload fn(object|null $value)
     * @sharp-overload fn(ReadOnlySpan<char> $buffer)
     * @sharp-overload fn(single $value)
     * @sharp-overload fn(string|null $value)
     * @sharp-overload fn(string $format, object|null $arg0)
     * @sharp-overload fn(string $format, object|null $arg0, object|null $arg1)
     * @sharp-overload fn(string $format, object|null $arg0, object|null $arg1, object|null $arg2)
     * @sharp-overload fn(string $format, list<object|null>|null ...$arg)
     * @sharp-overload fn(uint $value)
     * @sharp-overload fn(ulong $value)
     * @sharp-typed-numbers $value boxed
     * @sharp-typed-numbers $args
     * @sharp-null-params [\SharpPhp\Runtime\System\IO\TextWriter::NULL_ARGUMENTS]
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
