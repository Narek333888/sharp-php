<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\FormatException;
use SharpPhp\Runtime\System\Net\Http\Headers\HttpHeaders;

/**
 * System.Net.Http.HttpMethod: the method of a request, HttpMethod.Get, HttpMethod.Post, ..., or new HttpMethod("PURGE").
 * Two methods are equal when their names are, ignoring case.
 */
final class HttpMethod implements \Stringable
{
    public static HttpMethod $Get;
    public static HttpMethod $Put;
    public static HttpMethod $Post;
    public static HttpMethod $Delete;
    public static HttpMethod $Head;
    public static HttpMethod $Options;
    public static HttpMethod $Trace;
    public static HttpMethod $Patch;
    public static HttpMethod $Connect;

    /** "GET", as it was given. */
    public readonly string $Method;

    public function __construct(?string $method)
    {
        if ($method === null) {
            throw new ArgumentNullException('method');
        }
        if (trim($method) === '') {
            throw new ArgumentException('The value cannot be an empty string or composed entirely of whitespace.', 'method');
        }
        if (preg_match('/^' . HttpHeaders::TOKEN . '$/', $method) !== 1) {
            throw new FormatException('The format of the HTTP method is invalid.');
        }
        $this->Method = $method;
    }

    /** HttpMethod.Parse("post"): the library's method of that name (HttpMethod.Post), or a new one. */
    public static function parse(?string $method): self
    {
        foreach ([self::$Get, self::$Put, self::$Post, self::$Delete, self::$Head, self::$Options, self::$Trace, self::$Patch, self::$Connect] as $known) {
            if (strcasecmp($known->Method, (string) $method) === 0) {
                return $known;
            }
        }

        return new self($method);
    }

    public function toString(): string
    {
        return $this->Method;
    }

    public function __toString(): string
    {
        return $this->Method;
    }

    public function equals(mixed $obj): bool
    {
        return $obj instanceof self && strcasecmp($this->Method, $obj->Method) === 0;
    }

    public function getHashCode(): int
    {
        return \SharpPhp\Runtime\Op::hashCode(strtoupper($this->Method));
    }

    /**
     * a == b, a != b: as a.Equals(b).
     *
     * @internal
     * @sharp-operator equality
     */
    public static function opEquality(?self $left, ?self $right): bool
    {
        return $left === null ? $right === null : $left->equals($right);
    }
}

HttpMethod::$Get = new HttpMethod('GET');
HttpMethod::$Put = new HttpMethod('PUT');
HttpMethod::$Post = new HttpMethod('POST');
HttpMethod::$Delete = new HttpMethod('DELETE');
HttpMethod::$Head = new HttpMethod('HEAD');
HttpMethod::$Options = new HttpMethod('OPTIONS');
HttpMethod::$Trace = new HttpMethod('TRACE');
HttpMethod::$Patch = new HttpMethod('PATCH');
HttpMethod::$Connect = new HttpMethod('CONNECT');
