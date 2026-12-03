<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

/**
 * System.IO.FileInfo: a file and what to do with it.
 *
 *   var info = new FileInfo("report.csv");
 *   if (info.Exists) Console.WriteLine($"{info.Name}: {info.Length} bytes");
 */
class FileInfo extends FileSystemInfo
{
    public bool $Exists {
        get => is_file($this->originalPath);
    }

    /** The size in bytes; FileNotFoundException when the file does not exist. */
    public int $Length {
        get => is_file($this->originalPath) ? (int) filesize($this->originalPath) : throw new FileNotFoundException("Could not find file '{$this->FullName}'.");
    }

    /** The directory's path. */
    public ?string $DirectoryName {
        get => Path::getDirectoryName($this->FullName);
    }

    public ?DirectoryInfo $Directory {
        get => $this->DirectoryName === null ? null : new DirectoryInfo($this->DirectoryName);
    }

    /**
     * Whether the file is read-only as .NET on Linux and macOS sees it: the permission bits of the owner (when the
     * process owns the file), else of the group, else of everyone, allow reading but not writing (root too); true for
     * a file that is not there. Setting it takes the write permission away from everyone, or gives it back to the
     * owner; ArgumentException for a missing file.
     */
    public bool $IsReadOnly {
        get {
            $full = FileSystem::fullPath($this->originalPath);
            clearstatcache(true, $full);
            $status = @stat($full);
            if ($status === false) {
                error_clear_last();

                return true;
            }
            if (!function_exists('posix_geteuid')) {
                return !is_writable($full);
            }
            $shift = match (true) {
                $status['uid'] === posix_geteuid() => 6,
                $status['gid'] === posix_getegid() || in_array($status['gid'], posix_getgroups() ?: [], true) => 3,
                default => 0,
            };
            $bits = ($status['mode'] >> $shift) & 07;

            return ($bits & 04) !== 0 && ($bits & 02) === 0;
        }
        set(bool $value) {
            $full = FileSystem::fullPath($this->originalPath);
            clearstatcache(true, $full);
            if (!file_exists($full)) {
                throw new \SharpPhp\Runtime\System\ArgumentException('Invalid File or Directory attributes value.', 'Attributes');
            }
            $mode = fileperms($full) & 07777;
            $changed = $value ? $mode & ~0222 : ($mode & 0200 ? $mode : $mode | 0200);
            if ($changed !== $mode && !@chmod($full, $changed)) {
                throw FileSystem::error($full);
            }
            clearstatcache(true, $full);
        }
    }

    /**
     * file.Delete(): deletes the file; nothing happens when it does not exist, as in .NET
     * (IOException when it cannot be deleted).
     */
    public function delete(): void
    {
        File::delete($this->originalPath);
    }

    /**
     * file.CopyTo(dest) or CopyTo(dest, overwrite: true): copies the file and returns a FileInfo for the
     * copy; IOException when dest exists (unless overwrite), FileNotFoundException when this file does not.
     */
    public function copyTo(string $destFileName, bool $overwrite = false): FileInfo
    {
        File::copy($this->originalPath, $destFileName, $overwrite);

        return new FileInfo($destFileName);
    }

    /** Moves the file; this FileInfo then stands for the new path. */
    public function moveTo(string $destFileName, bool $overwrite = false): void
    {
        File::move($this->originalPath, $destFileName, $overwrite);
        $this->originalPath = $destFileName;
    }

    /**
     * file.OpenText(): a StreamReader over the file (UTF-8, a byte order mark is skipped);
     * FileNotFoundException when it does not exist.
     */
    public function openText(): StreamReader
    {
        return new StreamReader($this->originalPath);
    }

    /**
     * file.CreateText(): a StreamWriter to the file, created or emptied (UTF-8);
     * DirectoryNotFoundException when its directory does not exist.
     */
    public function createText(): StreamWriter
    {
        return new StreamWriter($this->originalPath);
    }

    /** file.AppendText(): a StreamWriter that adds to the end of the file, creating it (UTF-8). */
    public function appendText(): StreamWriter
    {
        return new StreamWriter($this->originalPath, append: true);
    }
}
