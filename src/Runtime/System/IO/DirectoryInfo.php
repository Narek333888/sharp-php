<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

/**
 * System.IO.DirectoryInfo: a directory and what to do with it.
 *
 *   var logs = new DirectoryInfo("logs");
 *   foreach (var file in logs.GetFiles("*.log")) Console.WriteLine($"{file.Name} {file.Length}");
 */
class DirectoryInfo extends FileSystemInfo
{
    public bool $Exists {
        get => is_dir($this->originalPath);
    }

    /** The parent directory, or null for a root. */
    public ?DirectoryInfo $Parent {
        get => ($parent = Path::getDirectoryName($this->FullName)) === null ? null : new DirectoryInfo($parent);
    }

    /** Creates the directory (and its parents); nothing happens when it exists. */
    public function create(): void
    {
        Directory::createDirectory($this->originalPath);
    }

    /**
     * dir.CreateSubdirectory("a/b"): creates the directory (and missing parents) inside this one and returns it;
     * nothing happens when it exists, IOException when it cannot be created. A rooted path is created as given.
     */
    public function createSubdirectory(string $path): DirectoryInfo
    {
        if (trim($path) === '') {
            throw new \SharpPhp\Runtime\System\ArgumentException('Path cannot be the empty string or all whitespace.', 'path');
        }
        if (Path::isPathRooted($path)) {
            throw new \SharpPhp\Runtime\System\ArgumentException('Second path fragment must not be a drive or UNC name.', 'path');
        }
        // Full paths are written with the platform's separator ("\\" on Windows, where case does not tell names apart)
        $root = rtrim(Path::getFullPath($this->originalPath), '/' . DIRECTORY_SEPARATOR);
        $full = Path::getFullPath(Path::combine($root, $path));
        $windows = DIRECTORY_SEPARATOR === '\\';
        $same = $windows ? strcasecmp($full, $root) === 0 : $full === $root;
        $under = $windows ? stripos($full, $root . DIRECTORY_SEPARATOR) === 0 : str_starts_with($full, $root . DIRECTORY_SEPARATOR);
        if (!$same && !$under) {
            throw new \SharpPhp\Runtime\System\ArgumentException("The directory specified, '$path', is not a subdirectory of '$root'.", 'path');
        }

        return Directory::createDirectory($full);
    }

    /**
     * dir.Delete() or dir.Delete(recursive: true): deletes the directory; IOException when it is
     * not empty (unless recursive), DirectoryNotFoundException when it does not exist.
     */
    public function delete(bool $recursive = false): void
    {
        Directory::delete($this->originalPath, $recursive);
    }

    /** @return list<FileInfo> */
    public function getFiles(string $searchPattern = '*', SearchOption $searchOption = SearchOption::TopDirectoryOnly): array
    {
        return array_map(static fn(string $f): FileInfo => new FileInfo($f), Directory::getFiles($this->originalPath, $searchPattern, $searchOption));
    }

    /** @return list<DirectoryInfo> */
    public function getDirectories(string $searchPattern = '*', SearchOption $searchOption = SearchOption::TopDirectoryOnly): array
    {
        return array_map(static fn(string $d): DirectoryInfo => new DirectoryInfo($d), Directory::getDirectories($this->originalPath, $searchPattern, $searchOption));
    }

    /** @return list<FileInfo> */
    public function enumerateFiles(string $searchPattern = '*', SearchOption $searchOption = SearchOption::TopDirectoryOnly): array
    {
        return $this->getFiles($searchPattern, $searchOption);
    }

    /**
     * dir.MoveTo(destDirName): moves (renames) the directory, which this DirectoryInfo then stands for;
     * IOException when the destination exists, DirectoryNotFoundException when the directory does not.
     */
    public function moveTo(string $destDirName): void
    {
        Directory::move($this->originalPath, $destDirName);
        $this->originalPath = $destDirName;
    }
}
