<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Sockets;

use SharpPhp\Runtime\System\ComponentModel\Win32Exception;

/**
 * System.Net.Sockets.SocketException: the network failed; the inner exception of an HttpRequestException when the
 * server cannot be reached:
 *
 *   catch (HttpRequestException e) when (e.InnerException is SocketException { SocketErrorCode: SocketError.ConnectionRefused })
 */
class SocketException extends Win32Exception
{
    /** The operating system's error numbers of the errors .NET names, by PHP_OS_FAMILY (Windows' are SocketError's). */
    private const array ERRNO = [
        'Darwin' => [61 => SocketError::ConnectionRefused, 60 => SocketError::TimedOut, 65 => SocketError::HostUnreachable, 51 => SocketError::NetworkUnreachable, 54 => SocketError::ConnectionReset, 64 => SocketError::HostDown],
        'BSD' => [61 => SocketError::ConnectionRefused, 60 => SocketError::TimedOut, 65 => SocketError::HostUnreachable, 51 => SocketError::NetworkUnreachable, 54 => SocketError::ConnectionReset, 64 => SocketError::HostDown],
        'Linux' => [111 => SocketError::ConnectionRefused, 110 => SocketError::TimedOut, 113 => SocketError::HostUnreachable, 101 => SocketError::NetworkUnreachable, 104 => SocketError::ConnectionReset, 112 => SocketError::HostDown],
    ];

    /** Why it failed: ConnectionRefused, HostNotFound, ... */
    public SocketError $SocketErrorCode {
        get => SocketError::tryFrom($this->error) ?? SocketError::SocketError;
    }

    /** As NativeErrorCode: the operating system's error number (ECONNREFUSED: 61 on macOS, 111 on Linux). */
    public int $ErrorCode {
        get => $this->native;
    }

    /**
     * @sharp-overload fn()
     * @sharp-overload fn(int $errorCode)
     * @sharp-overload fn(int $errorCode, string|null $message)
     */
    public function __construct(private readonly int $error = 0, ?string $message = null)
    {
        parent::__construct($error, $message ?? self::describe(SocketError::tryFrom($error) ?? SocketError::SocketError));
    }

    /**
     * The exception of an operating system's error number (curl's CURLINFO_OS_ERRNO), with its text.
     *
     * @internal
     */
    public static function ofErrno(int $errno, string $fallback): self
    {
        $error = PHP_OS_FAMILY === 'Windows' ? SocketError::tryFrom($errno) : (self::ERRNO[PHP_OS_FAMILY][$errno] ?? null);
        $text = $errno > 0 && PHP_OS_FAMILY !== 'Windows' && function_exists('posix_strerror') ? posix_strerror($errno) : ($error === null ? $fallback : self::describe($error));

        return self::of($error ?? SocketError::SocketError, $errno, $text);
    }

    /**
     * The exception of a name the resolver does not know.
     *
     * @internal
     */
    public static function hostNotFound(): self
    {
        return self::of(SocketError::HostNotFound, PHP_OS_FAMILY === 'Darwin' ? -131073 : SocketError::HostNotFound->value, self::describe(SocketError::HostNotFound));
    }

    private static function of(SocketError $error, int $native, string $message): self
    {
        $exception = new self($error->value, $message);
        $exception->native = $native;

        return $exception;
    }

    /** The text of an error, as .NET's on this system. */
    private static function describe(SocketError $error): string
    {
        $windows = PHP_OS_FAMILY === 'Windows';

        return match ($error) {
            SocketError::Success => $windows ? 'The operation completed successfully.' : 'Success',
            SocketError::ConnectionRefused => $windows ? 'No connection could be made because the target machine actively refused it.' : 'Connection refused',
            SocketError::TimedOut => $windows ? 'A connection attempt failed because the connected party did not properly respond after a period of time, or established connection failed because connected host has failed to respond.' : (PHP_OS_FAMILY === 'Linux' ? 'Connection timed out' : 'Operation timed out'),
            SocketError::HostUnreachable => $windows ? 'A socket operation was attempted to an unreachable host.' : 'No route to host',
            SocketError::NetworkUnreachable => $windows ? 'A socket operation was attempted to an unreachable network.' : 'Network is unreachable',
            SocketError::ConnectionReset => $windows ? 'An existing connection was forcibly closed by the remote host.' : 'Connection reset by peer',
            SocketError::HostDown => $windows ? 'A socket operation failed because the destination host was down.' : 'Host is down',
            SocketError::HostNotFound => match (PHP_OS_FAMILY) {
                'Windows' => 'No such host is known.',
                'Darwin', 'BSD' => 'nodename nor servname provided, or not known',
                default => 'Name or service not known',
            },
            default => 'Unknown socket error',
        };
    }
}
