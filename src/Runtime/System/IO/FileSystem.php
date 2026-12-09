<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Text\Encoding;
use SharpPhp\Runtime\System\UnauthorizedAccessException;

/**
 * What File, Directory, FileInfo, the streams, readers and writers share: full paths, the exceptions .NET throws
 * for what the operating system reports, the patterns of Directory.GetFiles, byte order marks.
 *
 * @internal
 */
final class FileSystem
{
    /** The UTF-32 big endian encoding a byte order mark can name (.NET's new UTF32Encoding(bigEndian: true, ...)). */
    private static ?Encoding $utf32BigEndian = null;

    /**
     * The full path of an argument, as .NET puts it in its messages ("Could not find file '/app/data.txt'." for
     * "data.txt"): ArgumentNullException for null, ArgumentException for "" and a NUL character.
     */
    public static function fullPath(?string $path, string $paramName = 'path'): string
    {
        $path = self::checkPath($path, $paramName);
        if (DIRECTORY_SEPARATOR === '\\') {
            return Path::getFullPath($path);
        }
        // As .NET on Linux and macOS: "/" is the only separator ("a\b" is one name), "." and ".." are resolved, a
        // trailing "/" stays.
        $absolute = str_starts_with($path, '/') ? $path : rtrim((string) getcwd(), '/') . '/' . $path;
        $parts = [];
        foreach (explode('/', $absolute) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }

        return '/' . implode('/', $parts) . ($parts !== [] && str_ends_with($path, '/') ? '/' : '');
    }

    /** ArgumentNullException for null, ArgumentException for "" and a NUL character; the path otherwise. */
    public static function checkPath(?string $path, string $paramName = 'path'): string
    {
        if ($path === null) {
            throw new ArgumentNullException($paramName);
        }
        if ($path === '') {
            throw new ArgumentException('The value cannot be an empty string.', $paramName);
        }
        if (str_contains($path, "\0")) {
            throw new ArgumentException('Null character in path.', $paramName);
        }

        return $path;
    }

    /**
     * The reason of the last PHP warning ("No such file or directory"), which @fopen() and the like leave behind.
     */
    public static function lastReason(): string
    {
        $message = error_get_last()['message'] ?? '';
        error_clear_last();
        // PHP on Windows ends the reason of a rename(), unlink() or rmdir() with Windows' error code:
        // "rename(C:\\a,C:\\b): Access is denied (code: 5)"
        $message = preg_replace('/\s*\(code: \d+\)$/', '', $message) ?? $message;

        return preg_match('/: ([^:]+)$/', $message, $m) === 1 ? trim($m[1]) : $message;
    }

    /**
     * The exception .NET throws for what failed with a path: FileNotFoundException ("Could not find file '/a/b'.")
     * when the directory is there, DirectoryNotFoundException when it is not, UnauthorizedAccessException when access
     * is denied, IOException otherwise.
     */
    public static function error(string $fullPath, ?string $reason = null, bool $isDirectory = false): \Throwable
    {
        $reason ??= self::lastReason();

        // The reasons of POSIX (and of the C library on Windows), then those of Windows itself
        return match (true) {
            str_contains($reason, 'No such file'), str_contains($reason, 'cannot find the file specified')
                => $isDirectory || !is_dir((string) Path::getDirectoryName($fullPath))
                ? self::directoryNotFound($fullPath)
                : self::fileNotFound($fullPath),
            str_contains($reason, 'Not a directory'), str_contains($reason, 'cannot find the path specified'),
            str_contains($reason, 'directory name is invalid') => self::directoryNotFound($fullPath),
            str_contains($reason, 'Permission denied'), str_contains($reason, 'Is a directory'), str_contains($reason, 'Operation not permitted'),
            str_contains($reason, 'Read-only file system'), str_contains($reason, 'Access is denied') => self::accessDenied($fullPath),
            str_contains($reason, 'File exists'), str_contains($reason, 'that file already exists') => new IOException("The file '$fullPath' already exists."),
            str_contains($reason, 'Directory not empty'), str_contains($reason, 'directory is not empty') => new IOException("Directory not empty : '$fullPath'"),
            default => new IOException(($reason === '' ? 'I/O error occurred.' : $reason) . " : '$fullPath'"),
        };
    }

    /** FileNotFoundException, or DirectoryNotFoundException when the directory of the file is not there either. */
    public static function notFound(string $fullPath): IOException
    {
        return is_dir((string) Path::getDirectoryName($fullPath)) ? self::fileNotFound($fullPath) : self::directoryNotFound($fullPath);
    }

    public static function fileNotFound(string $fullPath): FileNotFoundException
    {
        return new FileNotFoundException("Could not find file '$fullPath'.", $fullPath);
    }

    public static function directoryNotFound(string $fullPath): DirectoryNotFoundException
    {
        return new DirectoryNotFoundException("Could not find a part of the path '$fullPath'.");
    }

    public static function accessDenied(string $fullPath): UnauthorizedAccessException
    {
        return new UnauthorizedAccessException("Access to the path '$fullPath' is denied.");
    }

    /**
     * Checks that a file can be read, as .NET does when it opens one: UnauthorizedAccessException for a directory
     * or a file without read permission, FileNotFoundException or DirectoryNotFoundException when it is not there.
     */
    public static function requireReadableFile(string $fullPath): void
    {
        clearstatcache(true, $fullPath);
        if (is_dir($fullPath)) {
            throw self::accessDenied($fullPath);
        }
        if (!is_file($fullPath)) {
            throw self::notFound($fullPath);
        }
        if (!is_readable($fullPath)) {
            throw self::accessDenied($fullPath);
        }
    }

    /**
     * Whether a name matches a pattern of Directory.GetFiles: "*" any characters, "?" one; with $win32, DOS's rules
     * as .NET keeps them ("*.*" is "*", "?" at the end matches no character too, "*." names without an extension).
     * Case-insensitive on macOS and Windows, as .NET there; case-sensitive on Linux.
     */
    public static function matches(string $expression, string $name, bool $win32, ?bool $ignoreCase = null): bool
    {
        $ignoreCase ??= PHP_OS_FAMILY === 'Darwin' || PHP_OS_FAMILY === 'Windows';
        if ($win32) {
            $expression = self::translateWin32($expression);
        }

        return self::matchPattern(mb_str_split($expression), mb_str_split($name), $ignoreCase, $win32);
    }

    /** .NET's FileSystemName.TranslateWin32Expression: DOS's "*." and "?" as the special characters <, > and ". */
    private static function translateWin32(string $expression): string
    {
        if ($expression === '' || $expression === '*' || $expression === '*.*' || $expression === '.') {
            return '*';
        }
        // \ " < > have their special meaning only from the translation: escape them in a name (Unix allows them).
        $expression = (string) preg_replace('/[\\\\"<>]/', '\\\\$0', $expression);
        $chars = mb_str_split($expression);
        $n = count($chars);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $c = $chars[$i];
            if ($c === '\\' && $i + 1 < $n) {
                $out[] = $c;
                $out[] = $chars[++$i];
            } elseif ($c === '.') {
                if ($i >= 1 && $i === $n - 1 && $chars[$i - 1] === '*') {
                    $out[count($out) - 1] = '<';
                } elseif ($i < $n - 1 && ($chars[$i + 1] === '?' || $chars[$i + 1] === '*')) {
                    $out[] = '"';
                } else {
                    $out[] = '.';
                }
            } elseif ($c === '?') {
                $out[] = '>';
            } else {
                $out[] = $c;
            }
        }

        return implode('', $out);
    }

    /**
     * .NET's FileSystemName.MatchPattern (the algorithm of Windows' FsRtlIsNameInExpression): the states of the
     * expression that match the name so far, one name character at a time.
     *
     * @param list<string> $expression
     * @param list<string> $name
     */
    private static function matchPattern(array $expression, array $name, bool $ignoreCase, bool $extended): bool
    {
        $expressionLength = count($expression);
        $nameLength = count($name);
        if ($expressionLength === 0 || $nameLength === 0) {
            return false;
        }
        $same = $ignoreCase
            ? static fn(string $a, string $b): bool => mb_strtoupper($a) === mb_strtoupper($b)
            : static fn(string $a, string $b): bool => $a === $b;
        if ($expression[0] === '*') {
            if ($expressionLength === 1) {
                return true;
            }
            // "*" and then plain characters: the end of the name.
            $end = array_slice($expression, 1);
            $wild = $extended ? ['"', '<', '>', '*', '?', '\\'] : ['*', '?', '\\'];
            if (array_intersect($end, $wild) === []) {
                if ($nameLength < count($end)) {
                    return false;
                }
                $tail = array_slice($name, $nameLength - count($end));
                foreach ($end as $i => $c) {
                    if (!$same($c, $tail[$i])) {
                        return false;
                    }
                }

                return true;
            }
        }
        $nameOffset = 0;
        $matchCount = 1;
        $nameChar = "\0";
        $prior = [0];
        $maxState = $expressionLength * 2;
        $nameFinished = false;
        while (!$nameFinished) {
            if ($nameOffset < $nameLength) {
                $nameChar = $name[$nameOffset++];
            } else {
                if ($prior[$matchCount - 1] === $maxState) {
                    break;
                }
                $nameFinished = true;
            }
            $current = [];
            $priorMatch = 0;
            $priorMatchCount = 0;
            while ($priorMatch < $matchCount) {
                $expressionOffset = intdiv($prior[$priorMatch++] + 1, 2);
                while ($expressionOffset < $expressionLength) {
                    $state = $expressionOffset * 2;
                    $c = $expression[$expressionOffset];
                    $zeroOrMore = false;
                    $zero = false;
                    if ($c === '*') {
                        $zeroOrMore = true;
                    } elseif ($extended && $c === '<') {
                        // "*." of DOS: any characters up to the last period of the name.
                        $notLastPeriod = false;
                        if (!$nameFinished && $nameChar === '.') {
                            for ($o = $nameOffset; $o < $nameLength; $o++) {
                                if ($name[$o] === '.') {
                                    $notLastPeriod = true;
                                    break;
                                }
                            }
                        }
                        if ($nameFinished || $nameChar !== '.' || $notLastPeriod) {
                            $zeroOrMore = true;
                        } else {
                            $zero = true;
                        }
                    } else {
                        $state += 2;
                        if ($extended && $c === '>') {
                            // DOS's "?": one character, or none at a period or at the end of the name.
                            if (!$nameFinished && $nameChar !== '.') {
                                $current[] = $state;
                                break;
                            }
                        } elseif ($extended && $c === '"') {
                            // DOS's ".": a period, or nothing at the end of the name.
                            if (!$nameFinished) {
                                if ($nameChar === '.') {
                                    $current[] = $state;
                                }
                                break;
                            }
                        } else {
                            if ($c === '\\') {
                                if (++$expressionOffset === $expressionLength) {
                                    $current[] = $maxState;
                                    break;
                                }
                                $state = $expressionOffset * 2 + 2;
                                $c = $expression[$expressionOffset];
                            }
                            if ($nameFinished) {
                                break;
                            }
                            if ($c === '?' || $same($c, $nameChar)) {
                                $current[] = $state;
                            }
                            break;
                        }
                        if (++$expressionOffset === $expressionLength) {
                            $current[] = $maxState;
                        }
                        continue;
                    }
                    if ($zeroOrMore) {
                        $current[] = $state;
                    }
                    $current[] = $state + 1;
                    if (++$expressionOffset === $expressionLength) {
                        $current[] = $maxState;
                    }
                }
                // Skip the prior states that the states just added already cover (both lists only grow).
                $currentMatch = count($current);
                if ($priorMatch < $matchCount && $priorMatchCount < $currentMatch) {
                    while ($priorMatchCount < $currentMatch) {
                        // ($prior is a list of $matchCount states: set while $priorMatch < $matchCount.)
                        while (isset($prior[$priorMatch], $current[$priorMatchCount]) && $prior[$priorMatch] < $current[$priorMatchCount]) {
                            $priorMatch++;
                        }
                        $priorMatchCount++;
                    }
                }
            }
            if ($current === []) {
                return false;
            }
            $prior = $current;
            $matchCount = count($current);
        }

        return $prior[$matchCount - 1] === $maxState;
    }

    /**
     * The preamble an encoding writes first: the byte order mark of Encoding.UTF8 (not of the UTF-8 that readers and
     * writers use when they are given no encoding), UTF-16 and UTF-32; none for others.
     */
    public static function preamble(?Encoding $encoding): string
    {
        if ($encoding === null) {
            return '';
        }

        return match ($encoding->phpName()) {
            'UTF-8' => $encoding === Encoding::$UTF8 ? "\xEF\xBB\xBF" : '',
            'UTF-16LE' => "\xFF\xFE",
            'UTF-16BE' => "\xFE\xFF",
            'UTF-32LE' => "\xFF\xFE\x00\x00",
            'UTF-32BE' => "\x00\x00\xFE\xFF",
            default => '',
        };
    }

    /**
     * The encoding a byte order mark at the start of the bytes stands for, and its length; null when there is none.
     * As .NET's readers: UTF-8, UTF-32 little endian (before UTF-16 little endian, whose mark it starts with),
     * UTF-16 little and big endian, UTF-32 big endian.
     *
     * @return array{0: Encoding, 1: int}|null
     */
    public static function detectEncoding(string $bytes): ?array
    {
        return match (true) {
            str_starts_with($bytes, "\xEF\xBB\xBF") => [Encoding::$UTF8, 3],
            str_starts_with($bytes, "\xFF\xFE\x00\x00") => [Encoding::$UTF32, 4],
            str_starts_with($bytes, "\xFF\xFE") => [Encoding::$Unicode, 2],
            str_starts_with($bytes, "\xFE\xFF") => [Encoding::$BigEndianUnicode, 2],
            str_starts_with($bytes, "\x00\x00\xFE\xFF") => [self::$utf32BigEndian ??= new Encoding('UTF-32BE', 'utf-32BE', 'Unicode (UTF-32 Big-Endian)'), 4],
            default => null,
        };
    }

    /**
     * The text of a whole file as .NET's File.ReadAllText reads it: a byte order mark names the encoding (whatever
     * encoding is given) and is left out; otherwise the given encoding, or UTF-8.
     */
    public static function decodeText(string $bytes, ?Encoding $encoding): string
    {
        $detected = self::detectEncoding($bytes);
        if ($detected !== null) {
            [$encoding, $length] = $detected;
            $bytes = substr($bytes, $length);
        }

        return self::decode($bytes, $encoding);
    }

    /** Text in an encoding (UTF-8 when none is given) as PHP's UTF-8, as .NET decodes it (U+FFFD for invalid UTF-8). */
    public static function decode(string $bytes, ?Encoding $encoding): string
    {
        return ($encoding ?? Encoding::$UTF8)->decodeRaw($bytes);
    }

    /** PHP's UTF-8 text in an encoding (ASCII and Latin-1: "?" for what they cannot write). */
    public static function encode(string $text, ?Encoding $encoding): string
    {
        $name = $encoding?->phpName() ?? 'UTF-8';
        if ($name === 'UTF-8') {
            return $text;
        }
        if ($name === 'ASCII') {
            return (string) preg_replace('/[^\x00-\x7F]/u', '?', $text);
        }
        if ($name === 'ISO-8859-1') {
            return (string) mb_convert_encoding((string) preg_replace('/[^\x{0}-\x{FF}]/u', '?', $text), $name, 'UTF-8');
        }

        return (string) mb_convert_encoding($text, $name, 'UTF-8');
    }

    /** UTF-8 bytes with each invalid sequence replaced by U+FFFD, as .NET's UTF-8 decoder does. */
    public static function scrub(string $bytes): string
    {
        return Encoding::scrub($bytes);
    }
}
