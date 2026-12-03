<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

use SharpPhp\Runtime\System\DateTime;

/**
 * System.IO.Directory: creating, listing, moving and deleting directories.
 *
 *   Directory.CreateDirectory("logs")                     Directory.Exists("logs")
 *   Directory.GetFiles("logs", "*.log")                   Directory.GetFiles("src", "*.sphp", SearchOption.AllDirectories)
 *   Directory.Delete("logs", recursive: true)
 */
final class Directory
{
    /**
     * Directory.Exists(path): whether a directory is there; false (never an exception) for null,
     * "", a file or a missing path.
     */
    public static function exists(?string $path): bool
    {
        return $path !== null && $path !== '' && is_dir($path);
    }

    /**
     * Creates the directory and any missing parents; nothing happens when it exists. IOException when a file is
     * there, DirectoryNotFoundException when a part of the path is a file, as in .NET.
     */
    public static function createDirectory(string $path): DirectoryInfo
    {
        $full = FileSystem::fullPath($path);
        clearstatcache(true, $full);
        if (!is_dir($full)) {
            if (file_exists($full)) {
                throw new IOException("The file '$full' already exists.");
            }
            if (!@mkdir($full, 0777, true) && !is_dir($full)) {
                throw FileSystem::error($full, isDirectory: true);
            }
        }

        return new DirectoryInfo($path);
    }

    /**
     * The files of the directory (paths starting with $path, sorted by name), matching a pattern with * and ? as .NET
     * matches it ("*.*" every name, "*." names without an extension; case-insensitive on macOS and Windows); with
     * SearchOption.AllDirectories also those of its subdirectories.
     *
     * @return list<string>
     */
    public static function getFiles(string $path, string $searchPattern = '*', SearchOption $searchOption = SearchOption::TopDirectoryOnly): array
    {
        return self::entries($path, $searchPattern, $searchOption, files: true, directories: false);
    }

    /** @return list<string> */
    public static function getDirectories(string $path, string $searchPattern = '*', SearchOption $searchOption = SearchOption::TopDirectoryOnly): array
    {
        return self::entries($path, $searchPattern, $searchOption, files: false, directories: true);
    }

    /** @return list<string> files and directories */
    public static function getFileSystemEntries(string $path, string $searchPattern = '*', SearchOption $searchOption = SearchOption::TopDirectoryOnly): array
    {
        return self::entries($path, $searchPattern, $searchOption, files: true, directories: true);
    }

    /** @return list<string> */
    public static function enumerateFiles(string $path, string $searchPattern = '*', SearchOption $searchOption = SearchOption::TopDirectoryOnly): array
    {
        return self::getFiles($path, $searchPattern, $searchOption);
    }

    /** @return list<string> */
    public static function enumerateDirectories(string $path, string $searchPattern = '*', SearchOption $searchOption = SearchOption::TopDirectoryOnly): array
    {
        return self::getDirectories($path, $searchPattern, $searchOption);
    }

    /** IOException when the directory is not empty, unless $recursive; DirectoryNotFoundException when it is not there. */
    public static function delete(string $path, bool $recursive = false): void
    {
        $full = FileSystem::fullPath($path);
        clearstatcache(true, $full);
        if (!is_dir($full)) {
            throw FileSystem::directoryNotFound($full);
        }
        self::deleteDirectory($full, $recursive);
    }

    private static function deleteDirectory(string $full, bool $recursive): void
    {
        $entries = array_diff(scandir($full) ?: [], ['.', '..']);
        if ($entries !== [] && !$recursive) {
            throw new IOException("Directory not empty : '$full'");
        }
        foreach ($entries as $entry) {
            $item = $full . DIRECTORY_SEPARATOR . $entry;
            is_dir($item) && !is_link($item) ? self::deleteDirectory($item, true) : @unlink($item);
        }
        if (!@rmdir($full)) {
            throw FileSystem::error($full, isDirectory: true);
        }
    }

    /**
     * Directory.Move(source, dest): moves or renames a directory (or a file). IOException when dest exists or is the
     * same path, DirectoryNotFoundException when source or dest's parent is not there (naming source, as .NET does).
     */
    public static function move(string $sourceDirName, string $destDirName): void
    {
        $from = FileSystem::fullPath($sourceDirName, 'sourceDirName');
        $to = FileSystem::fullPath($destDirName, 'destDirName');
        if (rtrim($from, '/') === rtrim($to, '/')) {
            throw new IOException('Source and destination path must be different.');
        }
        clearstatcache();
        if (!file_exists($from)) {
            throw FileSystem::directoryNotFound($from);
        }
        if (file_exists($to) || is_link($to)) {
            throw new IOException("Cannot create '$to' because a file or directory with the same name already exists.");
        }
        if (!is_dir((string) Path::getDirectoryName($to))) {
            throw FileSystem::directoryNotFound($from);
        }
        if (!@rename($from, $to)) {
            throw FileSystem::error($from, isDirectory: true);
        }
    }

    /**
     * Directory.GetParent(path): the directory that contains path (made absolute first, a trailing
     * separator dropped); null for a root.
     */
    public static function getParent(string $path): ?DirectoryInfo
    {
        if ($path === '') {
            throw new \SharpPhp\Runtime\System\ArgumentException('The value cannot be an empty string.', 'path');
        }
        $full = Path::getFullPath($path);
        // "/a/b/" names what is inside /a/b: its parent is /a/b, as in .NET.
        $parent = strlen($full) > 1 && (str_ends_with($full, '/') || str_ends_with($path, '/')) ? rtrim($full, '/') : Path::getDirectoryName($full);

        return $parent === null ? null : new DirectoryInfo($parent);
    }

    /** Directory.GetCurrentDirectory(): the working directory of the PHP process, as an absolute path. */
    public static function getCurrentDirectory(): string
    {
        return (string) getcwd();
    }

    /**
     * Directory.SetCurrentDirectory(path): changes the working directory of the PHP process, which
     * relative paths start from; DirectoryNotFoundException when it cannot.
     */
    public static function setCurrentDirectory(string $path): void
    {
        if (!@chdir($path)) {
            throw new DirectoryNotFoundException("Could not find a part of the path '$path'.");
        }
    }

    /**
     * Directory.GetLastWriteTime(path): when the directory was last changed, in local time (whole
     * seconds); 1601-01-01 UTC when there is no directory at path, as in .NET.
     */
    public static function getLastWriteTime(string $path): DateTime
    {
        $full = FileSystem::fullPath($path);
        clearstatcache(true, $full);
        if (!is_dir($full)) {
            return (new DateTime(1601, 1, 1, 0, 0, 0, \SharpPhp\Runtime\System\DateTimeKind::Utc))->toLocalTime();
        }

        return DateTime::$UnixEpoch->addSeconds((float) filemtime($full))->toLocalTime();
    }

    /** @return list<string> */
    private static function entries(string $path, string $pattern, SearchOption $option, bool $files, bool $directories): array
    {
        $full = FileSystem::fullPath($path);
        clearstatcache(true, $full);
        if (!is_dir($full)) {
            // .NET names the directory without a trailing separator here (Directory.Delete keeps it).
            throw FileSystem::directoryNotFound(rtrim($full, '/') === '' ? '/' : rtrim($full, '/'));
        }
        $result = [];
        $base = rtrim($path, '/' . DIRECTORY_SEPARATOR);
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $base . DIRECTORY_SEPARATOR . $entry;
            $isDir = is_dir($full);
            if (($isDir ? $directories : $files) && FileSystem::matches($pattern, $entry, win32: true)) {
                $result[] = $full;
            }
            if ($isDir && !is_link($full) && $option === SearchOption::AllDirectories) {
                array_push($result, ...self::entries($full, $pattern, $option, $files, $directories));
            }
        }

        return $result;
    }
}
