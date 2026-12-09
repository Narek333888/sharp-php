<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

/**
 * System.IO.Path: file and directory names.
 *
 *   Path.Combine("logs", "app.log")          Path.GetFileName("/a/b.txt")   // "b.txt"
 *   Path.GetExtension("b.txt")   // ".txt"   Path.GetTempPath()
 */
final class Path
{
    public const string DirectorySeparatorChar = DIRECTORY_SEPARATOR;

    public const string PathSeparator = PATH_SEPARATOR;

    /**
     * Joins the parts with the directory separator; a rooted part ("/etc") starts over from it.
     *
     * @sharp-null-params paths
     */
    public static function combine(string ...$paths): string
    {
        $result = '';
        foreach ($paths as $path) {
            if ($path === '') {
                continue;
            }
            if (self::isPathRooted($path) || $result === '') {
                $result = $path;
            } elseif (str_ends_with($result, '/') || str_ends_with($result, DIRECTORY_SEPARATOR)) {
                $result .= $path;
            } else {
                $result .= DIRECTORY_SEPARATOR . $path;
            }
        }

        return $result;
    }

    /**
     * Joins the parts with a separator between them (unlike Combine, a rooted part does not start over).
     *
     * @sharp-null-params paths
     */
    public static function join(?string ...$paths): string
    {
        $result = '';
        foreach ($paths as $path) {
            if ($path === null || $path === '') {
                continue;
            }
            $result .= $result === '' || self::endsInDirectorySeparator($result) || str_starts_with($path, '/') || str_starts_with($path, DIRECTORY_SEPARATOR)
                ? $path
                : DIRECTORY_SEPARATOR . $path;
        }

        return $result;
    }

    /**
     * Path.EndsInDirectorySeparator(path): whether the path ends with "/" (or the platform's
     * separator); false for null and "".
     */
    public static function endsInDirectorySeparator(?string $path): bool
    {
        return $path !== null && $path !== '' && (str_ends_with($path, '/') || str_ends_with($path, DIRECTORY_SEPARATOR));
    }

    /** "/a/b" for "/a/b/" (a root keeps its separator). */
    public static function trimEndingDirectorySeparator(string $path): string
    {
        $trimmed = rtrim($path, '/' . DIRECTORY_SEPARATOR);

        return $trimmed === '' && $path !== '' ? substr($path, 0, 1) : $trimmed;
    }

    /** "/" for an absolute path ("C:\\" on Windows), "" for a relative one. */
    public static function getPathRoot(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }
        if (preg_match('#^[A-Za-z]:[\\\\/]?#', $path, $m) === 1) {
            return $m[0];
        }

        return self::isPathRooted($path) ? substr($path, 0, 1) : '';
    }

    /** The path of $path from $relativeTo: GetRelativePath("/a/b", "/a/c/d.txt") is "../c/d.txt". */
    public static function getRelativePath(string $relativeTo, string $path): string
    {
        $from = array_values(array_filter(explode('/', str_replace('\\', '/', self::getFullPath($relativeTo))), static fn(string $p): bool => $p !== ''));
        $to = array_values(array_filter(explode('/', str_replace('\\', '/', self::getFullPath($path))), static fn(string $p): bool => $p !== ''));
        $common = 0;
        while ($common < count($from) && $common < count($to) && $from[$common] === $to[$common]) {
            $common++;
        }
        $parts = [...array_fill(0, count($from) - $common, '..'), ...array_slice($to, $common)];

        return $parts === [] ? '.' : implode(DIRECTORY_SEPARATOR, $parts);
    }

    /** Creates an empty file with a unique name in the temporary directory and returns its path. */
    public static function getTempFileName(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'tmp');
        if ($file === false) {
            throw new IOException('The temporary file could not be created.');
        }

        return $file;
    }

    /**
     * Characters a file name may not contain (on Linux and macOS: "/" and NUL).
     *
     * @return list<string>
     * @sharp-return char[]
     */
    public static function getInvalidFileNameChars(): array
    {
        return DIRECTORY_SEPARATOR === '\\' ? ['"', '<', '>', '|', "\0", ':', '*', '?', '\\', '/'] : ["\0", '/'];
    }

    /** "b.txt" for "/a/b.txt"; "" for a path that ends with a separator. */
    public static function getFileName(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }
        $position = max((int) strrpos($path, '/'), (int) strrpos($path, DIRECTORY_SEPARATOR));

        return str_contains($path, '/') || str_contains($path, DIRECTORY_SEPARATOR) ? substr($path, $position + 1) : $path;
    }

    /**
     * Path.GetFileNameWithoutExtension(path): "b" for "/a/b.txt", "archive.tar" for
     * "archive.tar.gz" (only the last extension goes); null for null.
     */
    public static function getFileNameWithoutExtension(?string $path): ?string
    {
        $name = self::getFileName($path);
        if ($name === null) {
            return null;
        }
        $dot = strrpos($name, '.');

        return $dot === false ? $name : substr($name, 0, $dot);
    }

    /** ".txt" (with the dot), or "" when the file name has none. */
    public static function getExtension(?string $path): ?string
    {
        $name = self::getFileName($path);
        if ($name === null) {
            return null;
        }
        $dot = strrpos($name, '.');

        return $dot === false || $dot === strlen($name) - 1 ? '' : substr($name, $dot);
    }

    /**
     * Path.HasExtension(path): whether the file name ends in an extension, a dot and at least one
     * character ("b." has none); false for null.
     */
    public static function hasExtension(?string $path): bool
    {
        return ($path !== null) && self::getExtension($path) !== '';
    }

    /** "/a" for "/a/b.txt"; "" for a bare file name; null for a root or null. */
    public static function getDirectoryName(?string $path): ?string
    {
        if ($path === null || $path === '' || $path === '/' || $path === DIRECTORY_SEPARATOR) {
            return null;
        }
        $name = self::getFileName($path);
        $directory = substr($path, 0, strlen($path) - strlen((string) $name));
        $trimmed = rtrim($directory, '/' . DIRECTORY_SEPARATOR);

        return $trimmed === '' && $directory !== '' ? substr($directory, 0, 1) : $trimmed;
    }

    /**
     * Path.ChangeExtension(path, ".md") (or "md"): "/a/b.md" for "/a/b.txt" and for "/a/b"; a null
     * or "" extension removes the extension, dot included. null for a null path.
     */
    public static function changeExtension(?string $path, ?string $extension): ?string
    {
        if ($path === null) {
            return null;
        }
        if ($path === '') {
            return '';
        }
        $slash = max((int) strrpos('/' . $path, '/'), (int) strrpos('/' . $path, DIRECTORY_SEPARATOR)) - 1; // -1: none
        $dot = strrpos($path, '.');
        $base = $dot === false || $dot < $slash ? $path : substr($path, 0, $dot);
        if ($extension === null) {
            return $base;
        }

        return $base . (str_starts_with($extension, '.') ? '' : '.') . $extension;
    }

    /** The absolute path: relative to the current directory, with "." and ".." resolved. */
    public static function getFullPath(string $path): string
    {
        $absolute = self::isPathRooted($path) ? $path : getcwd() . DIRECTORY_SEPARATOR . $path;
        $parts = [];
        foreach (preg_split('#[/\\\\]+#', $absolute) ?: [] as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }
        $root = preg_match('#^[A-Za-z]:#', $absolute) === 1 ? '' : DIRECTORY_SEPARATOR;

        return $root . implode(DIRECTORY_SEPARATOR, $parts);
    }

    /**
     * Path.IsPathRooted(path): whether the path starts with "/" or "\" or a drive letter ("C:"), on
     * every platform; false for null and "".
     */
    public static function isPathRooted(?string $path): bool
    {
        return $path !== null && $path !== '' && ($path[0] === '/'
            || (DIRECTORY_SEPARATOR === '\\' && ($path[0] === '\\' || preg_match('#^[A-Za-z]:#', $path) === 1)));
    }

    /** The temporary directory, ending with a separator ("/tmp/"). */
    public static function getTempPath(): string
    {
        return rtrim(sys_get_temp_dir(), '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    }

    /** A random file name (8.3), not created. */
    public static function getRandomFileName(): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $name = '';
        for ($i = 0; $i < 11; $i++) {
            $name .= $chars[random_int(0, 35)];
        }

        return substr($name, 0, 8) . '.' . substr($name, 8);
    }
}
