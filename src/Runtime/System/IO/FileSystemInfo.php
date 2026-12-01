<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

use SharpPhp\Runtime\System\DateTime;

/**
 * System.IO.FileSystemInfo: what FileInfo and DirectoryInfo have in common.
 */
abstract class FileSystemInfo
{
    /** The path as given (new FileInfo("logs/app.log")). */
    protected string $originalPath;

    public function __construct(string $path)
    {
        $this->originalPath = $path;
    }

    /** "app.log" */
    public string $Name {
        get => (string) Path::getFileName(rtrim($this->originalPath, '/' . DIRECTORY_SEPARATOR));
    }

    /** The absolute path. */
    public string $FullName {
        get => Path::getFullPath($this->originalPath);
    }

    /** ".log" (with the dot), or "". */
    public string $Extension {
        get => (string) Path::getExtension($this->originalPath);
    }

    abstract public bool $Exists { get; }

    /** When the file or directory was last changed (local time). */
    public DateTime $LastWriteTime {
        get => file_exists($this->originalPath)
            ? DateTime::$UnixEpoch->addSeconds((float) filemtime($this->originalPath))->toLocalTime()
            : DateTime::$UnixEpoch->toLocalTime();
    }

    /** info.ToString(): the path as it was given (new FileInfo("logs/app.log") gives "logs/app.log"), as in .NET. */
    public function toString(): string
    {
        return $this->originalPath;
    }

    /** PHP's (string) info (echo, string functions): the path as given, as ToString(). */
    public function __toString(): string
    {
        return $this->originalPath;
    }
}
