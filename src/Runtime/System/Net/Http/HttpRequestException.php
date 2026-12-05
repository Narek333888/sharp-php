<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http;

use SharpPhp\Runtime\System\Exception;
use SharpPhp\Runtime\System\Net\HttpStatusCode;

/**
 * System.Net.Http.HttpRequestException: a request failed: the server could not be reached (HttpRequestError says why),
 * or it answered with an unsuccessful status (GetStringAsync, EnsureSuccessStatusCode: StatusCode says which).
 */
class HttpRequestException extends Exception
{
    /** The HTTP status, when the server answered. */
    public readonly ?HttpStatusCode $StatusCode;

    /** Why the request failed: ConnectionError, NameResolutionError, ...; Unknown for a status. */
    public readonly HttpRequestError $HttpRequestError;

    /**
     * @sharp-overload fn()
     * @sharp-overload fn(string|null $message)
     * @sharp-overload fn(string|null $message, Exception|null $inner)
     * @sharp-overload fn(string|null $message, Exception|null $inner, HttpStatusCode|null $statusCode)
     * @sharp-overload fn(HttpRequestError $httpRequestError, string|null $message = null, Exception|null $inner = null, HttpStatusCode|null $statusCode = null)
     */
    public function __construct(HttpRequestError|string|null $message = null, \Throwable|string|null $inner = null, HttpStatusCode|\Throwable|null $statusCode = null, ?HttpStatusCode $status = null)
    {
        if ($message instanceof HttpRequestError) {
            $this->HttpRequestError = $message;
            $this->StatusCode = $status;
            parent::__construct(is_string($inner) ? $inner : null, $statusCode instanceof \Throwable ? $statusCode : null);

            return;
        }
        $this->HttpRequestError = HttpRequestError::Unknown;
        $this->StatusCode = $statusCode instanceof HttpStatusCode ? $statusCode : null;
        parent::__construct($message, $inner instanceof \Throwable ? $inner : null);
    }
}
