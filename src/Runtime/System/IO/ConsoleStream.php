<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

/**
 * Console.OpenStandardOutput(), OpenStandardError() and OpenStandardInput(): the process's streams as bytes.
 *
 * @internal
 */
final class ConsoleStream extends Stream
{
    public function __construct(string $php, bool $writable)
    {
        $handle = fopen($php, $writable ? 'w' : 'r');
        if ($handle === false) {
            throw new IOException("Cannot open $php");
        }
        parent::__construct($handle, $writable);
    }
}
