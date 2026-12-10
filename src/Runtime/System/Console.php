<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Host;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\IO\ConsoleReader;
use SharpPhp\Runtime\System\IO\ConsoleStream;
use SharpPhp\Runtime\System\IO\ConsoleWriter;
use SharpPhp\Runtime\System\IO\Stream;
use SharpPhp\Runtime\System\IO\TextReader;
use SharpPhp\Runtime\System\IO\TextWriter;
use SharpPhp\Runtime\System\Text\Encoding;

/**
 * System.Console, as .NET has it on Linux and macOS: text in and out, colors, the cursor, the window's size and keys,
 * through the terminal's escape sequences. When output is redirected (to a file, a pipe, an editor's run window) or
 * the program serves a web request, what only a terminal does (colors, the cursor, Clear) does nothing, as in .NET.
 * What .NET does only on Windows (CapsLock, SetWindowSize, Beep with a frequency, ...) is a
 * PlatformNotSupportedException.
 */
final class Console
{
    /** @var resource|null */
    private static $input = null;

    private static ?TextWriter $out = null;

    private static ?TextWriter $error = null;

    private static ?TextReader $in = null;

    private static ?ConsoleColor $foreground = null;

    private static ?ConsoleColor $background = null;

    private static ?Encoding $outputEncoding = null;

    private static ?Encoding $inputEncoding = null;

    /** Whether Ctrl+C is read as a key by ReadKey() instead of stopping the program (raising CancelKeyPress). */
    public static bool $TreatControlCAsInput = false;

    /**
     * Raised by Ctrl+C (with PHP's pcntl extension); a handler that sets e.Cancel keeps the program running.
     *
     * @sharp-event
     * @var \Closure(mixed, ConsoleCancelEventArgs): void|null
     */
    public static ?\Closure $CancelKeyPress = null;

    /** ConsoleColor => the terminal's color code of the text. */
    private const array ANSI = [0 => 30, 1 => 34, 2 => 32, 3 => 36, 4 => 31, 5 => 35, 6 => 33, 7 => 37, 8 => 90, 9 => 94, 10 => 92, 11 => 96, 12 => 91, 13 => 95, 14 => 93, 15 => 97];

    // ---- writing and reading -----------------------------------------------------------------------------------

    /**
     * Console.WriteLine(value) or Console.WriteLine("{0} + {1}", a, b). The overloads are .NET's, in its order.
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
     * @sharp-overload fn(single $value)
     * @sharp-overload fn(string|null $value)
     * @sharp-overload fn(ReadOnlySpan<char> $value)
     * @sharp-overload fn(string $format, object|null $arg0)
     * @sharp-overload fn(string $format, object|null $arg0, object|null $arg1)
     * @sharp-overload fn(string $format, object|null $arg0, object|null $arg1, object|null $arg2)
     * @sharp-overload fn(string $format, list<object|null>|null ...$arg)
     * @sharp-overload fn(uint $value)
     * @sharp-overload fn(ulong $value)
     * @sharp-typed-numbers $value
     * @sharp-typed-numbers $args
     * @sharp-null-params [null, null]
     */
    public static function writeLine(mixed $value = '', mixed ...$args): void
    {
        if (self::$out !== null) {
            self::$out->writeLine($value, ...$args);

            return;
        }
        echo self::text($value, array_values($args)), PHP_EOL;
    }

    /**
     * Console.Write(value) or Console.Write("{0} + {1}", a, b). The overloads are .NET's, in its order.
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
     * @sharp-overload fn(single $value)
     * @sharp-overload fn(string|null $value)
     * @sharp-overload fn(ReadOnlySpan<char> $value)
     * @sharp-overload fn(string $format, object|null $arg0)
     * @sharp-overload fn(string $format, object|null $arg0, object|null $arg1)
     * @sharp-overload fn(string $format, object|null $arg0, object|null $arg1, object|null $arg2)
     * @sharp-overload fn(string $format, list<object|null>|null ...$arg)
     * @sharp-overload fn(uint $value)
     * @sharp-overload fn(ulong $value)
     * @sharp-typed-numbers $value
     * @sharp-typed-numbers $args
     * @sharp-null-params [null, null]
     */
    public static function write(mixed $value, mixed ...$args): void
    {
        if (self::$out !== null) {
            self::$out->write($value, ...$args);

            return;
        }
        echo self::text($value, array_values($args));
    }

    /**
     * Console.Write(buffer, index, count): the chars of buffer from index on, which .NET checks as StreamWriter does.
     *
     * @param Array_<string>|null $buffer the chars, as one-character strings
     *
     * @internal
     */
    public static function charRange(?Array_ $buffer, int $index, int $count): string
    {
        if ($buffer === null) {
            throw new ArgumentNullException('buffer');
        }
        ArgumentOutOfRangeException::throwIfNegative($index, 'index');
        ArgumentOutOfRangeException::throwIfNegative($count, 'count');
        if (count($buffer->items) - $index < $count) {
            throw new ArgumentException('Offset and length were out of bounds for the array or count is greater than the number of elements from index to the end of the source collection.');
        }

        return implode('', array_slice($buffer->items, $index, $count));
    }

    /** The next line of input, without its line break; null at the end of input, and in a web request. */
    public static function readLine(): ?string
    {
        if (self::$in !== null) {
            return self::$in->readLine();
        }
        $stream = self::stdin();
        $line = $stream === null ? false : fgets($stream);

        return $line === false ? null : rtrim($line, "\r\n");
    }

    /** The next character of input as its code, or -1 at the end of input. */
    public static function read(): int
    {
        return self::$in !== null ? self::$in->read() : self::readChar();
    }

    /**
     * The next key pressed, shown unless $intercept. InvalidOperationException when input is not a terminal (it is
     * redirected, or the program serves a web request), as in .NET.
     */
    public static function readKey(bool $intercept = false): ConsoleKeyInfo
    {
        if (self::$in !== null || !self::isTerminal(0)) {
            throw new InvalidOperationException('Cannot read keys when either application does not have a console or when console input has been redirected. Try Console.Read.');
        }
        $saved = self::stty('-g');
        self::stty(self::$TreatControlCAsInput ? 'raw -echo' : '-icanon -echo min 1 time 0');
        try {
            $bytes = self::readKeyBytes();
        } finally {
            if ($saved !== null) {
                self::stty($saved);
            }
        }
        $key = self::keyInfo($bytes);
        if (!$intercept && $key->KeyChar !== "\0") {
            self::write($key->KeyChar === "\r" ? "\n" : $key->KeyChar);
        }

        return $key;
    }

    /**
     * Whether a key has been pressed that ReadKey() would read now (without waiting).
     *
     * @sharp-property
     */
    public static function getKeyAvailable(): bool
    {
        if (self::$in !== null || !self::isTerminal(0)) {
            throw new InvalidOperationException('Cannot see if a key has been pressed when either application does not have a console or when console input has been redirected from a file. Try Console.In.Peek.');
        }
        $saved = self::stty('-g');
        self::stty('-icanon -echo min 0 time 0');
        try {
            $read = [self::stdin() ?? STDIN];
            $none = null;

            return @stream_select($read, $none, $none, 0) > 0;
        } finally {
            if ($saved !== null) {
                self::stty($saved);
            }
        }
    }

    /**
     * Console.Out: where Write and WriteLine write (the standard output, or what SetOut set).
     *
     * @sharp-property
     */
    public static function getOut(): TextWriter
    {
        return self::$out ?? new ConsoleWriter(false);
    }

    /**
     * Console.Error: the standard error stream, or what SetError set.
     *
     * @sharp-property
     */
    public static function getError(): TextWriter
    {
        return self::$error ?? new ConsoleWriter(true);
    }

    /**
     * Console.In: the standard input, or what SetIn set.
     *
     * @sharp-property
     */
    public static function getIn(): TextReader
    {
        return self::$in ?? new ConsoleReader();
    }

    /** Write and WriteLine write to $newOut from now on: Console.SetOut(new StringWriter()) captures the output. */
    public static function setOut(TextWriter $newOut): void
    {
        self::$out = $newOut instanceof ConsoleWriter && !$newOut->toError ? null : $newOut;
    }

    /** Console.Error writes to $newError from now on. */
    public static function setError(TextWriter $newError): void
    {
        self::$error = $newError instanceof ConsoleWriter && $newError->toError ? null : $newError;
    }

    /** ReadLine and Read read from $newIn from now on: Console.SetIn(new StringReader("1\n2")). */
    public static function setIn(TextReader $newIn): void
    {
        self::$in = $newIn instanceof ConsoleReader ? null : $newIn;
    }

    /** The standard output as a Stream of bytes. */
    public static function openStandardOutput(int $bufferSize = 0): Stream
    {
        return new ConsoleStream('php://stdout', true);
    }

    /** The standard error stream as a Stream of bytes. */
    public static function openStandardError(int $bufferSize = 0): Stream
    {
        return new ConsoleStream('php://stderr', true);
    }

    /** The standard input as a Stream of bytes. */
    public static function openStandardInput(int $bufferSize = 0): Stream
    {
        return new ConsoleStream('php://stdin', false);
    }

    /** @sharp-property */
    public static function getIsOutputRedirected(): bool
    {
        return !self::isTerminal(1);
    }

    /** @sharp-property */
    public static function getIsErrorRedirected(): bool
    {
        return !self::isTerminal(2);
    }

    /** @sharp-property */
    public static function getIsInputRedirected(): bool
    {
        return !self::isTerminal(0);
    }

    /** @sharp-property */
    public static function getOutputEncoding(): Encoding
    {
        return self::$outputEncoding ?? Encoding::$UTF8;
    }

    /** @sharp-property */
    public static function setOutputEncoding(Encoding $value): void
    {
        self::$outputEncoding = $value;
    }

    /** @sharp-property */
    public static function getInputEncoding(): Encoding
    {
        return self::$inputEncoding ?? Encoding::$UTF8;
    }

    /** @sharp-property */
    public static function setInputEncoding(Encoding $value): void
    {
        self::$inputEncoding = $value;
    }

    // ---- the terminal ------------------------------------------------------------------------------------------

    /**
     * The color of the text that is written; Gray until set (the terminal's own color).
     *
     * @sharp-property
     */
    public static function getForegroundColor(): ConsoleColor
    {
        return self::$foreground ?? ConsoleColor::Gray;
    }

    /** @sharp-property */
    public static function setForegroundColor(ConsoleColor $value): void
    {
        self::$foreground = $value;
        self::terminal("\e[" . self::ANSI[$value->value] . 'm');
    }

    /**
     * The color behind the text that is written; Black until set.
     *
     * @sharp-property
     */
    public static function getBackgroundColor(): ConsoleColor
    {
        return self::$background ?? ConsoleColor::Black;
    }

    /** @sharp-property */
    public static function setBackgroundColor(ConsoleColor $value): void
    {
        self::$background = $value;
        self::terminal("\e[" . (self::ANSI[$value->value] + 10) . 'm');
    }

    /** The terminal's own colors again. */
    public static function resetColor(): void
    {
        self::$foreground = self::$background = null;
        self::terminal("\e[0m");
    }

    /** Clears the terminal and puts the cursor at its top left. */
    public static function clear(): void
    {
        self::terminal("\e[H\e[2J\e[3J");
    }

    /**
     * The terminal's bell; Beep(frequency, duration) is Windows' only, as in .NET.
     *
     * @sharp-overload fn()
     * @sharp-overload fn(int $frequency, int $duration)
     */
    public static function beep(?int $frequency = null, ?int $duration = null): void
    {
        if ($frequency !== null || $duration !== null) {
            throw new PlatformNotSupportedException();
        }
        self::terminal("\x07");
    }

    /**
     * The cursor's column and row; (0, 0) when output is redirected.
     *
     * @return ValueTuple<int, int>
     * @sharp-return object{Left: int, Top: int}
     */
    public static function getCursorPosition(): ValueTuple
    {
        [$left, $top] = self::cursor();

        return new ValueTuple([$left, $top]);
    }

    /** Moves the cursor to column $left, row $top (from 0). */
    public static function setCursorPosition(int $left, int $top): void
    {
        foreach (['left' => $left, 'top' => $top] as $name => $value) {
            if ($value < 0 || $value >= 32767) {
                throw new ArgumentOutOfRangeException($name, $value, "The value must be greater than or equal to zero and less than the console's buffer size in that dimension.");
            }
        }
        self::terminal("\e[" . ($top + 1) . ';' . ($left + 1) . 'H');
    }

    /** @sharp-property */
    public static function getCursorLeft(): int
    {
        return self::cursor()[0];
    }

    /** @sharp-property */
    public static function setCursorLeft(int $value): void
    {
        self::setCursorPosition($value, self::cursor()[1]);
    }

    /** @sharp-property */
    public static function getCursorTop(): int
    {
        return self::cursor()[1];
    }

    /** @sharp-property */
    public static function setCursorTop(int $value): void
    {
        self::setCursorPosition(self::cursor()[0], $value);
    }

    /**
     * Shows or hides the cursor; reading whether it is visible is Windows' only, as in .NET.
     *
     * @sharp-property
     */
    public static function getCursorVisible(): bool
    {
        throw new PlatformNotSupportedException();
    }

    /** @sharp-property */
    public static function setCursorVisible(bool $value): void
    {
        self::terminal($value ? "\e[?25h" : "\e[?25l");
    }

    /**
     * The cursor's height in percent of a character cell: 100, as on Linux and macOS.
     *
     * @sharp-property
     */
    public static function getCursorSize(): int
    {
        return 100;
    }

    /** @sharp-property */
    public static function setCursorSize(int $value): void
    {
        throw new PlatformNotSupportedException();
    }

    /**
     * Sets the terminal window's title; reading it is Windows' only, as in .NET.
     *
     * @sharp-property
     */
    public static function getTitle(): string
    {
        throw new PlatformNotSupportedException();
    }

    /** @sharp-property */
    public static function setTitle(string $value): void
    {
        self::terminal("\e]0;$value\x07");
    }

    /**
     * The window's width in columns: the terminal's, else $COLUMNS, else 80.
     *
     * @sharp-property
     */
    public static function getWindowWidth(): int
    {
        return self::size()[1];
    }

    /**
     * The window's height in rows: the terminal's, else $LINES, else 24.
     *
     * @sharp-property
     */
    public static function getWindowHeight(): int
    {
        return self::size()[0];
    }

    /** @sharp-property */
    public static function getBufferWidth(): int
    {
        return self::size()[1];
    }

    /** @sharp-property */
    public static function getBufferHeight(): int
    {
        return self::size()[0];
    }

    /** @sharp-property */
    public static function getLargestWindowWidth(): int
    {
        return self::size()[1];
    }

    /** @sharp-property */
    public static function getLargestWindowHeight(): int
    {
        return self::size()[0];
    }

    /** @sharp-property */
    public static function getWindowLeft(): int
    {
        return 0;
    }

    /** @sharp-property */
    public static function getWindowTop(): int
    {
        return 0;
    }

    /** @sharp-property */
    public static function setWindowWidth(int $value): void
    {
        throw new PlatformNotSupportedException();
    }

    /** @sharp-property */
    public static function setWindowHeight(int $value): void
    {
        throw new PlatformNotSupportedException();
    }

    /** @sharp-property */
    public static function setBufferWidth(int $value): void
    {
        throw new PlatformNotSupportedException();
    }

    /** @sharp-property */
    public static function setBufferHeight(int $value): void
    {
        throw new PlatformNotSupportedException();
    }

    /** @sharp-property */
    public static function setWindowLeft(int $value): void
    {
        throw new PlatformNotSupportedException();
    }

    /** @sharp-property */
    public static function setWindowTop(int $value): void
    {
        throw new PlatformNotSupportedException();
    }

    /** Windows' only, as in .NET. */
    public static function setWindowSize(int $width, int $height): void
    {
        throw new PlatformNotSupportedException();
    }

    /** Windows' only, as in .NET. */
    public static function setBufferSize(int $width, int $height): void
    {
        throw new PlatformNotSupportedException();
    }

    /** Windows' only, as in .NET. */
    public static function setWindowPosition(int $left, int $top): void
    {
        throw new PlatformNotSupportedException();
    }

    /**
     * Windows' only, as in .NET.
     *
     * @sharp-overload fn(int $sourceLeft, int $sourceTop, int $sourceWidth, int $sourceHeight, int $targetLeft, int $targetTop)
     * @sharp-overload fn(int $sourceLeft, int $sourceTop, int $sourceWidth, int $sourceHeight, int $targetLeft, int $targetTop, string $sourceChar, ConsoleColor $sourceForeColor, ConsoleColor $sourceBackColor)
     */
    public static function moveBufferArea(int $sourceLeft, int $sourceTop, int $sourceWidth, int $sourceHeight, int $targetLeft, int $targetTop, mixed ...$fill): void
    {
        throw new PlatformNotSupportedException();
    }

    /**
     * Windows' only, as in .NET.
     *
     * @sharp-property
     */
    public static function getCapsLock(): bool
    {
        throw new PlatformNotSupportedException();
    }

    /**
     * Windows' only, as in .NET.
     *
     * @sharp-property
     */
    public static function getNumberLock(): bool
    {
        throw new PlatformNotSupportedException();
    }

    /**
     * Raises CancelKeyPress for Ctrl+C; whether a handler cancelled the stop.
     *
     * @internal Host::run() calls it from PHP's handler of SIGINT
     */
    public static function cancelKeyPressed(): bool
    {
        $handler = self::$CancelKeyPress;
        if ($handler === null) {
            return false;
        }
        $args = new ConsoleCancelEventArgs(ConsoleSpecialKey::ControlC);
        $handler(null, $args);

        return $args->Cancel;
    }

    // ---- internals ---------------------------------------------------------------------------------------------

    /** @param list<mixed> $args */
    private static function text(mixed $value, array $args): string
    {
        // Console.WriteLine(x) gives an IFormattable Console.Out's FormatProvider, the current culture;
        // Console.WriteLine(format, args) none, as .NET's StreamWriter.
        return $args !== [] && is_string($value) ? String_::compose(null, $value, $args) : Op::written($value, Globalization\CultureInfo::getCurrentCulture());
    }

    /** @return resource|null */
    private static function stdin()
    {
        if (Host::isWebRequest()) {
            return null;
        }

        return self::$input ??= defined('STDIN') ? STDIN : (fopen('php://stdin', 'r') ?: null);
    }

    /** One character of the standard input, as its code; -1 at the end. */
    private static function readChar(): int
    {
        $stream = self::stdin();
        $first = $stream === null ? false : fgetc($stream);
        if ($stream === null || $first === false) {
            return -1;
        }
        $length = match (true) {
            ord($first) >= 0xF0 => 4,
            ord($first) >= 0xE0 => 3,
            ord($first) >= 0xC0 => 2,
            default => 1,
        };
        $char = $first . ($length > 1 ? (string) fread($stream, $length - 1) : '');

        return mb_ord($char) ?: ord($first);
    }

    /** Whether the standard input (0), output (1) or error (2) is a terminal. */
    private static function isTerminal(int $fd): bool
    {
        if (Host::isWebRequest() || PHP_SAPI !== 'cli') {
            return false;
        }
        $stream = match ($fd) {
            0 => defined('STDIN') ? STDIN : null,
            1 => defined('STDOUT') ? STDOUT : null,
            default => defined('STDERR') ? STDERR : null,
        };

        return $stream !== null && @stream_isatty($stream);
    }

    /** Writes an escape sequence to the terminal; nothing when output is redirected, as in .NET. */
    private static function terminal(string $sequence): void
    {
        if (self::$out === null && self::isTerminal(1)) {
            echo $sequence;
        }
    }

    /** Runs stty on the terminal; its output, or null when it cannot. */
    private static function stty(string $arguments): ?string
    {
        if (!function_exists('shell_exec') || DIRECTORY_SEPARATOR === '\\') {
            return null;
        }
        $result = @shell_exec('stty ' . $arguments . ' < /dev/tty 2>/dev/null');

        return is_string($result) ? trim($result) : null;
    }

    /** @return array{0: int, 1: int} rows and columns */
    private static function size(): array
    {
        if (self::isTerminal(1) || self::isTerminal(0)) {
            $size = self::stty('size');
            if ($size !== null && preg_match('/^(\d+)\s+(\d+)$/', $size, $m) === 1 && (int) $m[1] > 0) {
                return [(int) $m[1], (int) $m[2]];
            }
        }
        $lines = getenv('LINES');
        $columns = getenv('COLUMNS');

        return [is_numeric($lines) ? (int) $lines : 24, is_numeric($columns) ? (int) $columns : 80];
    }

    /** @return array{0: int, 1: int} the cursor's column and row; (0, 0) when they cannot be asked */
    private static function cursor(): array
    {
        $stream = self::stdin();
        if ($stream === null || !self::isTerminal(1) || !self::isTerminal(0)) {
            return [0, 0];
        }
        $saved = self::stty('-g');
        self::stty('-icanon -echo min 0 time 1');
        $answer = '';
        try {
            echo "\e[6n";
            $deadline = microtime(true) + 0.5;
            while (!str_ends_with($answer, 'R') && microtime(true) < $deadline) {
                $char = fgetc($stream);
                if ($char !== false) {
                    $answer .= $char;
                }
            }
        } finally {
            if ($saved !== null) {
                self::stty($saved);
            }
        }

        return preg_match('/\[(\d+);(\d+)R$/', $answer, $m) === 1 ? [(int) $m[2] - 1, (int) $m[1] - 1] : [0, 0];
    }

    /** The bytes of one key: a character, or an escape sequence (arrows, function keys). */
    private static function readKeyBytes(): string
    {
        $stream = self::stdin() ?? STDIN;
        $bytes = (string) fread($stream, 1);
        if ($bytes === "\e") {
            // An escape sequence arrives at once; Escape alone is not followed by anything.
            $read = [$stream];
            $none = null;
            while (@stream_select($read, $none, $none, 0, 30000) > 0) {
                $next = (string) fread($stream, 1);
                if ($next === '') {
                    break;
                }
                $bytes .= $next;
                if (strlen($bytes) > 2 && preg_match('/[A-Za-z~]/', $next) === 1) {
                    break;
                }
                $read = [$stream];
            }
        } elseif ($bytes !== '' && ord($bytes) >= 0xC0) {
            $bytes .= (string) fread($stream, ord($bytes) >= 0xF0 ? 3 : (ord($bytes) >= 0xE0 ? 2 : 1));
        }

        return $bytes;
    }

    /** What .NET reports for the bytes of a key. */
    private static function keyInfo(string $bytes): ConsoleKeyInfo
    {
        $sequences = [
            'A' => ConsoleKey::UpArrow, 'B' => ConsoleKey::DownArrow, 'C' => ConsoleKey::RightArrow, 'D' => ConsoleKey::LeftArrow,
            'H' => ConsoleKey::Home, 'F' => ConsoleKey::End, 'P' => ConsoleKey::F1, 'Q' => ConsoleKey::F2, 'R' => ConsoleKey::F3,
            'S' => ConsoleKey::F4, '1~' => ConsoleKey::Home, '2~' => ConsoleKey::Insert, '3~' => ConsoleKey::Delete, '4~' => ConsoleKey::End,
            '5~' => ConsoleKey::PageUp, '6~' => ConsoleKey::PageDown, '15~' => ConsoleKey::F5, '17~' => ConsoleKey::F6, '18~' => ConsoleKey::F7,
            '19~' => ConsoleKey::F8, '20~' => ConsoleKey::F9, '21~' => ConsoleKey::F10, '23~' => ConsoleKey::F11, '24~' => ConsoleKey::F12,
        ];
        if (preg_match('/^\e[\[O](?:(\d+)(?:;(\d+))?)?([A-Za-z~])$/', $bytes, $m) === 1) {
            $code = $m[3] === '~' ? $m[1] . '~' : $m[3];
            $modifier = (int) ($m[2] !== '' ? $m[2] : 1) - 1;

            return new ConsoleKeyInfo("\0", $sequences[$code] ?? ConsoleKey::None, ($modifier & 1) !== 0, ($modifier & 2) !== 0, ($modifier & 4) !== 0);
        }
        if (strlen($bytes) === 2 && $bytes[0] === "\e") {
            $inner = self::keyInfo($bytes[1]);

            return new ConsoleKeyInfo($inner->KeyChar, $inner->Key, ($inner->Modifiers->value & ConsoleModifiers::Shift) !== 0, true, ($inner->Modifiers->value & ConsoleModifiers::Control) !== 0);
        }
        $code = $bytes === '' ? 0 : (mb_ord($bytes) ?: ord($bytes));
        $single = strlen($bytes) === 1;

        return match (true) {
            $bytes === "\r" || $bytes === "\n" => new ConsoleKeyInfo("\r", ConsoleKey::Enter),
            $bytes === "\t" => new ConsoleKeyInfo("\t", ConsoleKey::Tab),
            $bytes === "\x7f" || $bytes === "\x08" => new ConsoleKeyInfo("\x08", ConsoleKey::Backspace),
            $bytes === "\e" => new ConsoleKeyInfo("\e", ConsoleKey::Escape),
            $bytes === ' ' => new ConsoleKeyInfo(' ', ConsoleKey::Spacebar),
            $code >= 1 && $code <= 26 => new ConsoleKeyInfo($bytes, ConsoleKey::from(64 + $code), control: true),
            $single && $bytes >= 'a' && $bytes <= 'z' => new ConsoleKeyInfo($bytes, ConsoleKey::from(ord($bytes) - 32)),
            $single && $bytes >= 'A' && $bytes <= 'Z' => new ConsoleKeyInfo($bytes, ConsoleKey::from(ord($bytes)), shift: true),
            $single && $bytes >= '0' && $bytes <= '9' => new ConsoleKeyInfo($bytes, ConsoleKey::from(ord($bytes))),
            default => new ConsoleKeyInfo($bytes === '' ? "\0" : $bytes, match ($bytes) {
                '+', '=' => ConsoleKey::OemPlus,
                ',', '<' => ConsoleKey::OemComma,
                '-', '_' => ConsoleKey::OemMinus,
                '.', '>' => ConsoleKey::OemPeriod,
                ';', ':' => ConsoleKey::Oem1,
                '/', '?' => ConsoleKey::Oem2,
                '`', '~' => ConsoleKey::Oem3,
                '[', '{' => ConsoleKey::Oem4,
                '\\', '|' => ConsoleKey::Oem5,
                ']', '}' => ConsoleKey::Oem6,
                "'", '"' => ConsoleKey::Oem7,
                default => ConsoleKey::None,
            }),
        };
    }
}
