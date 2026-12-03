<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

/**
 * System.IO.FileStream: the bytes of a file.
 */
final class FileStream extends Stream
{
    public readonly string $Name;

    /**
     * new FileStream(path, mode[, access]); Name is the full path. FileNotFoundException when Open or Truncate finds
     * no file, IOException when CreateNew finds one, UnauthorizedAccessException for a directory or a file that may
     * not be opened so, DirectoryNotFoundException when the directory is missing, as in .NET.
     */
    public function __construct(string $path, FileMode $mode = FileMode::OpenOrCreate, ?FileAccess $access = null)
    {
        $full = FileSystem::fullPath($path);
        $access ??= $mode === FileMode::Append ? FileAccess::Write : FileAccess::ReadWrite;
        clearstatcache(true, $full);
        if (is_dir($full)) {
            throw FileSystem::accessDenied($full);
        }
        if (in_array($mode, [FileMode::Open, FileMode::Truncate], true) && !is_file($full)) {
            throw FileSystem::notFound($full);
        }
        if ($mode === FileMode::CreateNew && file_exists($full)) {
            throw new IOException("The file '$full' already exists.");
        }
        $php = match ($mode) {
            FileMode::Append => 'ab',
            FileMode::Create, FileMode::Truncate, FileMode::CreateNew => $access === FileAccess::Write ? 'wb' : 'w+b',
            default => $access === FileAccess::Read ? 'rb' : (is_file($full) ? 'r+b' : 'w+b'),
        };
        $handle = @fopen($full, $php);
        if ($handle === false) {
            throw FileSystem::error($full);
        }
        $this->Name = $full;
        parent::__construct($handle, $access !== FileAccess::Read);
    }
}
