<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

/**
 * System.IO.FileNotFoundException: the file does not exist; FileName is its path.
 */
class FileNotFoundException extends IOException
{
    protected const ?string DEFAULT_MESSAGE = 'Unable to find the specified file.';

    /** The path of the file, when the exception names one. */
    public readonly ?string $FileName;

    /** (), (message), (message, fileName), (message, innerException), (message, fileName, innerException) */
    public function __construct(?string $message = null, string|\Throwable|null $fileName = null, ?\Throwable $innerException = null)
    {
        if ($fileName instanceof \Throwable) {
            [$fileName, $innerException] = [null, $fileName];
        }
        $this->FileName = $fileName;
        parent::__construct($message, $innerException);
    }
}
