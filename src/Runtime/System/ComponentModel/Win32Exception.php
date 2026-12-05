<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\ComponentModel;

use SharpPhp\Runtime\System\Runtime\InteropServices\ExternalException;

/**
 * System.ComponentModel.Win32Exception: an error of the operating system, with its number (NativeErrorCode); the base
 * of SocketException.
 */
class Win32Exception extends ExternalException
{
    /** The operating system's error number. */
    public int $NativeErrorCode {
        get => $this->native;
    }

    protected int $native = 0;

    /**
     * @sharp-overload fn()
     * @sharp-overload fn(int $error)
     * @sharp-overload fn(int $error, string|null $message)
     * @sharp-overload fn(string|null $message)
     * @sharp-overload fn(string|null $message, Exception|null $innerException)
     */
    public function __construct(int|string|null $errorOrMessage = null, \Throwable|string|null $messageOrInner = null)
    {
        if (is_int($errorOrMessage)) {
            $this->native = $errorOrMessage;
            $text = $errorOrMessage > 0 && function_exists('posix_strerror') ? posix_strerror($errorOrMessage) : "Unknown error ($errorOrMessage)";
            parent::__construct(is_string($messageOrInner) ? $messageOrInner : $text);

            return;
        }
        parent::__construct($errorOrMessage, $messageOrInner instanceof \Throwable ? $messageOrInner : null);
    }
}
