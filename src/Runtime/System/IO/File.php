<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\DateTime;
use SharpPhp\Runtime\System\Text\Encoding;
use SharpPhp\Runtime\System\Threading\Tasks\Task;

/**
 * System.IO.File: reading and writing whole files. Text is UTF-8 unless an Encoding is given.
 *
 *   File.WriteAllText(path, text)       var text = File.ReadAllText(path)      File.Exists(path)
 *   foreach (var line in File.ReadLines(path)) { ... }                         // one line at a time
 *   await File.WriteAllTextAsync(path, json)                                   byte[] data = File.ReadAllBytes(path)
 *   using var writer = File.AppendText(path)                                    File.Copy / Move / Delete
 */
final class File
{
    /**
     * File.Exists(path): whether a file is there; false (never an exception) for null, "", a
     * directory or a missing path.
     */
    public static function exists(?string $path): bool
    {
        return $path !== null && $path !== '' && is_file($path);
    }

    /** FileNotFoundException when the file does not exist. */
    public static function readAllText(string $path, ?Encoding $encoding = null): string
    {
        $text = self::decode(self::read($path), $encoding);

        return str_starts_with($text, "\u{FEFF}") ? substr($text, 3) : $text;
    }

    /**
     * The lines, without their line breaks (\n, \r\n or \r).
     *
     * @return list<string>
     */
    public static function readAllLines(string $path, ?Encoding $encoding = null): array
    {
        return self::lines(self::readAllText($path, $encoding));
    }

    /**
     * The lines one at a time, read while the loop goes on (for big files).
     *
     * @return \Generator<int, string>
     * @sharp-return IEnumerable<string>
     */
    public static function readLines(string $path): \Generator
    {
        $reader = new StreamReader($path);
        try {
            while (($line = $reader->readLine()) !== null) {
                yield $line;
            }
        } finally {
            $reader->dispose();
        }
    }

    /**
     * @return list<int>
     * @sharp-return byte[]
     */
    public static function readAllBytes(string $path): array
    {
        return Encoding::bytesOf(self::read($path));
    }

    /** Creates or replaces the file. DirectoryNotFoundException when its directory does not exist. */
    public static function writeAllText(string $path, ?string $contents, ?Encoding $encoding = null): void
    {
        self::write($path, self::encode($contents ?? '', $encoding), 0);
    }

    /** @param iterable<string> $contents each line is followed by a line break */
    public static function writeAllLines(string $path, iterable $contents, ?Encoding $encoding = null): void
    {
        self::write($path, self::encode(self::joinLines($contents), $encoding), 0);
    }

    /** @param array<int> $bytes */
    public static function writeAllBytes(string $path, array $bytes): void
    {
        self::write($path, pack('C*', ...$bytes), 0);
    }

    /**
     * File.AppendAllText(path, text): adds the text to the end of the file, creating it, in UTF-8
     * unless an Encoding is given; DirectoryNotFoundException when its directory does not exist.
     */
    public static function appendAllText(string $path, ?string $contents, ?Encoding $encoding = null): void
    {
        self::write($path, self::encode($contents ?? '', $encoding), FILE_APPEND);
    }

    /** @param iterable<string> $contents */
    public static function appendAllLines(string $path, iterable $contents, ?Encoding $encoding = null): void
    {
        self::write($path, self::encode(self::joinLines($contents), $encoding), FILE_APPEND);
    }

    /**
     * File.OpenText(path): a StreamReader over the file (UTF-8, a byte order mark is skipped);
     * FileNotFoundException when the file does not exist.
     */
    public static function openText(string $path): StreamReader
    {
        return new StreamReader($path);
    }

    /** A writer to a new (or emptied) file. */
    public static function createText(string $path): StreamWriter
    {
        return new StreamWriter($path);
    }

    /** A writer that adds to the end of the file (creating it). */
    public static function appendText(string $path): StreamWriter
    {
        return new StreamWriter($path, append: true);
    }

    /** Deletes the file; nothing happens when it does not exist, as in .NET. */
    public static function delete(string $path): void
    {
        if (is_file($path) && !@unlink($path)) {
            throw new IOException("Access to the path '$path' is denied.");
        }
    }

    /** IOException when $destination exists and $overwrite is false. */
    public static function copy(string $source, string $destination, bool $overwrite = false): void
    {
        self::requireFile($source);
        if (!$overwrite && file_exists($destination)) {
            throw new IOException("The file '$destination' already exists.");
        }
        if (!@copy($source, $destination)) {
            throw new IOException("Could not copy '$source' to '$destination'.");
        }
    }

    /**
     * File.Move(source, dest) or Move(source, dest, overwrite: true): moves or renames the file;
     * IOException when dest exists (unless overwrite), FileNotFoundException when source does not.
     */
    public static function move(string $source, string $destination, bool $overwrite = false): void
    {
        self::requireFile($source);
        if (!$overwrite && file_exists($destination)) {
            throw new IOException('Cannot create a file when that file already exists.');
        }
        if (!@rename($source, $destination)) {
            throw new IOException("Could not move '$source' to '$destination'.");
        }
    }

    /** When the file was last changed (local time); FileNotFoundException when it does not exist. */
    public static function getLastWriteTime(string $path): DateTime
    {
        self::requireFile($path);

        return DateTime::$UnixEpoch->addSeconds((float) filemtime($path))->toLocalTime();
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<string>
     */
    public static function readAllTextAsync(string $path, ?Encoding $encoding = null): Task
    {
        return self::now(static fn (): string => self::readAllText($path, $encoding));
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<string[]>
     */
    public static function readAllLinesAsync(string $path, ?Encoding $encoding = null): Task
    {
        return self::now(static fn (): Array_ => new Array_(self::readAllLines($path, $encoding), 'string'));
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<byte[]>
     */
    public static function readAllBytesAsync(string $path): Task
    {
        return self::now(static fn (): Array_ => new Array_(self::readAllBytes($path), 'byte'));
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task
     */
    public static function writeAllTextAsync(string $path, ?string $contents, ?Encoding $encoding = null): Task
    {
        return self::now(static fn () => self::writeAllText($path, $contents, $encoding));
    }

    /**
     * @param iterable<string> $contents
     * @return Task<mixed>
     * @sharp-return Task
     */
    public static function writeAllLinesAsync(string $path, iterable $contents, ?Encoding $encoding = null): Task
    {
        return self::now(static fn () => self::writeAllLines($path, $contents, $encoding));
    }

    /**
     * @param array<int> $bytes
     * @return Task<mixed>
     * @sharp-return Task
     */
    public static function writeAllBytesAsync(string $path, array $bytes): Task
    {
        return self::now(static fn () => self::writeAllBytes($path, $bytes));
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task
     */
    public static function appendAllTextAsync(string $path, ?string $contents, ?Encoding $encoding = null): Task
    {
        return self::now(static fn () => self::appendAllText($path, $contents, $encoding));
    }

    /**
     * The async methods read and write right away (PHP's file functions block) and return a completed
     * task, which carries an exception the way .NET's does: await throws it.
     *
     * @param \Closure(): mixed $work
     * @return Task<mixed>
     */
    private static function now(\Closure $work): Task
    {
        try {
            return Task::fromResult($work());
        } catch (\Throwable $e) {
            return Task::fromException($e);
        }
    }

    private static function read(string $path): string
    {
        self::requireFile($path);
        $text = @file_get_contents($path);
        if ($text === false) {
            throw new IOException("Access to the path '$path' is denied.");
        }

        return $text;
    }

    private static function write(string $path, string $contents, int $flags): void
    {
        $directory = dirname($path);
        if ($directory !== '' && !is_dir($directory)) {
            throw new DirectoryNotFoundException("Could not find a part of the path '$path'.");
        }
        if (@file_put_contents($path, $contents, $flags) === false) {
            throw new IOException("Access to the path '$path' is denied.");
        }
    }

    private static function requireFile(string $path): void
    {
        if (!is_file($path)) {
            throw is_dir(dirname($path)) || dirname($path) === '.'
                ? new FileNotFoundException("Could not find file '$path'.")
                : new DirectoryNotFoundException("Could not find a part of the path '$path'.");
        }
    }

    private static function encode(string $text, ?Encoding $encoding): string
    {
        return $encoding === null || $encoding === Encoding::$UTF8 ? $text : pack('C*', ...$encoding->getBytes($text));
    }

    private static function decode(string $bytes, ?Encoding $encoding): string
    {
        return $encoding === null || $encoding === Encoding::$UTF8 ? $bytes : $encoding->getString(Encoding::bytesOf($bytes));
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $lines = preg_split('/\r\n|\n|\r/', $text) ?: [];
        if (end($lines) === '') {
            array_pop($lines); // the line break after the last line ends it; it starts no new line
        }

        return $lines;
    }

    /** @param iterable<string> $lines */
    private static function joinLines(iterable $lines): string
    {
        $text = '';
        foreach ($lines as $line) {
            $text .= $line . "\n";
        }

        return $text;
    }

    /** The file, to read its bytes. */
    public static function openRead(string $path): FileStream
    {
        return new FileStream($path, FileMode::Open, FileAccess::Read);
    }

    /** A new, empty file, to write bytes. */
    public static function create(string $path): FileStream
    {
        return new FileStream($path, FileMode::Create, FileAccess::ReadWrite);
    }

    /** The file, to write bytes. */
    public static function openWrite(string $path): FileStream
    {
        return new FileStream($path, FileMode::OpenOrCreate, FileAccess::Write);
    }

    /** The file, in a mode. */
    public static function open(string $path, FileMode $mode, ?FileAccess $access = null): FileStream
    {
        return new FileStream($path, $mode, $access);
    }
}
