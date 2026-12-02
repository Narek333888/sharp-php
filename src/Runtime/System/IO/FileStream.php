<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

/**
 * System.IO.FileStream: the bytes of a file.
 */
final class FileStream extends Stream
{
    public readonly string $Name;

    public function __construct(string $path, FileMode $mode = FileMode::OpenOrCreate, ?FileAccess $access = null)
    {
        $access ??= $mode === FileMode::Append ? FileAccess::Write : FileAccess::ReadWrite;
        if (in_array($mode, [FileMode::Open, FileMode::Truncate], true) && !is_file($path)) {
            throw new FileNotFoundException("Could not find file '$path'.");
        }
        if ($mode === FileMode::CreateNew && file_exists($path)) {
            throw new IOException("The file '$path' already exists.");
        }
        $php = match ($mode) {
            FileMode::Append => 'ab',
            FileMode::Create, FileMode::Truncate, FileMode::CreateNew => $access === FileAccess::Write ? 'wb' : 'w+b',
            default => $access === FileAccess::Read ? 'rb' : (is_file($path) ? 'r+b' : 'w+b'),
        };
        $handle = @fopen($path, $php);
        if ($handle === false) {
            throw new IOException("Access to the path '$path' is denied.");
        }
        $this->Name = (string) realpath($path);
        parent::__construct($handle, $access !== FileAccess::Read);
    }
}
