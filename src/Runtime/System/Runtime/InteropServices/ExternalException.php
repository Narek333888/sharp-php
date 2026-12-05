<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Runtime\InteropServices;

use SharpPhp\Runtime\System\SystemException;

/**
 * System.Runtime.InteropServices.ExternalException: an error of something outside .NET (the operating system); the base
 * of Win32Exception and SocketException.
 */
class ExternalException extends SystemException
{
    protected const ?string DEFAULT_MESSAGE = 'External component has thrown an exception.';

    /** The error's HRESULT (E_FAIL, -2147467259, unless given). */
    public int $ErrorCode {
        get => $this->errorCode;
    }

    private int $errorCode = -2147467259;

    /**
     * @sharp-overload fn()
     * @sharp-overload fn(string|null $message)
     * @sharp-overload fn(string|null $message, Exception|null $inner)
     * @sharp-overload fn(string|null $message, int $errorCode)
     */
    public function __construct(?string $message = null, \Throwable|int|null $innerOrErrorCode = null)
    {
        if (is_int($innerOrErrorCode)) {
            $this->errorCode = $innerOrErrorCode;
        }
        parent::__construct($message, $innerOrErrorCode instanceof \Throwable ? $innerOrErrorCode : null);
    }
}
