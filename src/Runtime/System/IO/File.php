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

    /**
     * File.ReadAllText(path[, encoding]): the text of the file. A byte order mark names its encoding (UTF-8, UTF-16,
     * UTF-32) and is left out; otherwise it is read as UTF-8, or in the given encoding. FileNotFoundException when it
     * does not exist, UnauthorizedAccessException for a directory or a file that may not be read.
     */
    public static function readAllText(string $path, ?Encoding $encoding = null): string
    {
        return FileSystem::decodeText(self::read($path), $encoding);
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
     * The lines one at a time, read while the loop goes on (for big files). The file is opened at once, so a
     * missing file throws here, as in .NET, not in the loop.
     *
     * @return \Generator<int, string>
     * @sharp-return IEnumerable<string>
     */
    public static function readLines(string $path, ?Encoding $encoding = null): \Generator
    {
        return self::linesOf(new StreamReader($path, $encoding));
    }

    /** @return \Generator<int, string> */
    private static function linesOf(StreamReader $reader): \Generator
    {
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

    /**
     * Creates or replaces the file: UTF-8 without a byte order mark, or the given encoding with its preamble (the
     * byte order mark of Encoding.UTF8, Unicode, UTF32), as .NET writes it. DirectoryNotFoundException when its
     * directory does not exist, UnauthorizedAccessException for a directory or a read-only file.
     */
    public static function writeAllText(string $path, ?string $contents, ?Encoding $encoding = null): void
    {
        self::write($path, FileSystem::encode($contents ?? '', $encoding), false, FileSystem::preamble($encoding));
    }

    /** @param iterable<string> $contents each line is followed by a line break */
    public static function writeAllLines(string $path, iterable $contents, ?Encoding $encoding = null): void
    {
        self::write($path, FileSystem::encode(self::joinLines($contents), $encoding), false, FileSystem::preamble($encoding));
    }

    /** @param array<int> $bytes */
    public static function writeAllBytes(string $path, array $bytes): void
    {
        self::write($path, pack('C*', ...$bytes), false);
    }

    /**
     * File.AppendAllText(path, text): adds the text to the end of the file, creating it, in UTF-8 unless an Encoding
     * is given (whose byte order mark starts a new or empty file only); DirectoryNotFoundException when its directory
     * does not exist.
     */
    public static function appendAllText(string $path, ?string $contents, ?Encoding $encoding = null): void
    {
        self::write($path, FileSystem::encode($contents ?? '', $encoding), true, FileSystem::preamble($encoding));
    }

    /** @param iterable<string> $contents */
    public static function appendAllLines(string $path, iterable $contents, ?Encoding $encoding = null): void
    {
        self::write($path, FileSystem::encode(self::joinLines($contents), $encoding), true, FileSystem::preamble($encoding));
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

    /**
     * Deletes the file (a read-only one too); nothing happens when it does not exist, as in .NET.
     * DirectoryNotFoundException when its directory does not exist, UnauthorizedAccessException for a directory.
     */
    public static function delete(string $path): void
    {
        $full = FileSystem::fullPath($path);
        clearstatcache(true, $full);
        if (is_dir($full) && !is_link($full)) {
            throw FileSystem::accessDenied($full);
        }
        if (!file_exists($full) && !is_link($full)) {
            if (!is_dir((string) Path::getDirectoryName($full))) {
                throw FileSystem::directoryNotFound($full);
            }

            return;
        }
        if (!@unlink($full)) {
            throw FileSystem::error($full);
        }
    }

    /**
     * File.Copy(source, dest[, overwrite]): IOException when dest exists and overwrite is false (or is a directory),
     * FileNotFoundException when source does not exist, DirectoryNotFoundException when a directory is missing.
     */
    public static function copy(string $source, string $destination, bool $overwrite = false): void
    {
        $from = FileSystem::fullPath($source, 'sourceFileName');
        $to = FileSystem::fullPath($destination, 'destFileName');
        FileSystem::requireReadableFile($from);
        clearstatcache(true, $to);
        if (is_dir($to)) {
            throw $overwrite ? FileSystem::accessDenied($to) : new IOException("The target file '$to' is a directory, not a file.");
        }
        if (!$overwrite && file_exists($to)) {
            throw new IOException("The file '$to' already exists.");
        }
        if (!@copy($from, $to)) {
            throw FileSystem::error($to);
        }
    }

    /**
     * File.Move(source, dest) or Move(source, dest, overwrite: true): moves or renames the file;
     * IOException when dest exists (unless overwrite), FileNotFoundException when source does not.
     */
    public static function move(string $source, string $destination, bool $overwrite = false): void
    {
        $from = FileSystem::fullPath($source, 'sourceFileName');
        $to = FileSystem::fullPath($destination, 'destFileName');
        clearstatcache();
        if (!is_file($from) && !is_link($from)) {
            throw is_dir($from) ? FileSystem::fileNotFound($from) : FileSystem::notFound($from);
        }
        if (is_dir($to)) {
            throw new IOException($overwrite ? "Is a directory : '$to'" : "The file '$to' already exists.");
        }
        if (!$overwrite && (file_exists($to) || is_link($to))) {
            throw new IOException("The file '$to' already exists.");
        }
        if (!is_dir((string) Path::getDirectoryName($to))) {
            throw FileSystem::directoryNotFound($to);
        }
        if (!@rename($from, $to)) {
            throw FileSystem::error($to);
        }
    }

    /**
     * When the file was last changed (local time, whole seconds); 1601-01-01 UTC (in local time) when there is no
     * file at the path, as in .NET.
     */
    public static function getLastWriteTime(string $path): DateTime
    {
        $full = FileSystem::fullPath($path);
        clearstatcache(true, $full);
        if (!file_exists($full)) {
            return (new DateTime(1601, 1, 1, 0, 0, 0, \SharpPhp\Runtime\System\DateTimeKind::Utc))->toLocalTime();
        }

        return DateTime::$UnixEpoch->addSeconds((float) filemtime($full))->toLocalTime();
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<string>
     */
    public static function readAllTextAsync(string $path, ?Encoding $encoding = null): Task
    {
        return self::now(static fn(): string => self::readAllText($path, $encoding));
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<string[]>
     */
    public static function readAllLinesAsync(string $path, ?Encoding $encoding = null): Task
    {
        return self::now(static fn(): Array_ => new Array_(self::readAllLines($path, $encoding), 'string'));
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<byte[]>
     */
    public static function readAllBytesAsync(string $path): Task
    {
        return self::now(static fn(): Array_ => new Array_(self::readAllBytes($path), 'byte'));
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task
     */
    public static function writeAllTextAsync(string $path, ?string $contents, ?Encoding $encoding = null): Task
    {
        return self::now(static fn() => self::writeAllText($path, $contents, $encoding));
    }

    /**
     * @param iterable<string> $contents
     * @return Task<mixed>
     * @sharp-return Task
     */
    public static function writeAllLinesAsync(string $path, iterable $contents, ?Encoding $encoding = null): Task
    {
        return self::now(static fn() => self::writeAllLines($path, $contents, $encoding));
    }

    /**
     * @param array<int> $bytes
     * @return Task<mixed>
     * @sharp-return Task
     */
    public static function writeAllBytesAsync(string $path, array $bytes): Task
    {
        return self::now(static fn() => self::writeAllBytes($path, $bytes));
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task
     */
    public static function appendAllTextAsync(string $path, ?string $contents, ?Encoding $encoding = null): Task
    {
        return self::now(static fn() => self::appendAllText($path, $contents, $encoding));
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

    /** The bytes of the file, with the exceptions .NET throws when it cannot be read. */
    private static function read(string $path): string
    {
        $full = FileSystem::fullPath($path);
        FileSystem::requireReadableFile($full);
        $bytes = @file_get_contents($full);
        if ($bytes === false) {
            throw FileSystem::error($full);
        }

        return $bytes;
    }

    /**
     * Writes (or appends) the bytes, after the preamble of their encoding when the file starts with them: always
     * when writing, only into a new or empty file when appending.
     */
    private static function write(string $path, string $contents, bool $append, string $preamble = ''): void
    {
        $full = FileSystem::fullPath($path);
        clearstatcache(true, $full);
        if (is_dir($full)) {
            throw FileSystem::accessDenied($full);
        }
        if ($append && $preamble !== '' && is_file($full) && filesize($full) > 0) {
            $preamble = '';
        }
        if (@file_put_contents($full, $preamble . $contents, $append ? FILE_APPEND : 0) === false) {
            throw FileSystem::error($full);
        }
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

    /** @param iterable<string> $lines each line ended with Environment.NewLine ("\r\n" on Windows), as .NET ends it */
    private static function joinLines(iterable $lines): string
    {
        $text = '';
        foreach ($lines as $line) {
            $text .= $line . PHP_EOL;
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
