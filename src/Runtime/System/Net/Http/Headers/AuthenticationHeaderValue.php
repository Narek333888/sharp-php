<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http\Headers;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\FormatException;

/**
 * System.Net.Http.Headers.AuthenticationHeaderValue: an Authorization header, a scheme and its credentials:
 *
 *   http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", token);
 */
final class AuthenticationHeaderValue implements HeaderValue
{
    /** "Bearer", "Basic" */
    public readonly string $Scheme;

    /** The credentials, or null. */
    public readonly ?string $Parameter;

    /**
     * @sharp-overload fn(string $scheme)
     * @sharp-overload fn(string $scheme, string|null $parameter)
     */
    public function __construct(?string $scheme, ?string $parameter = null)
    {
        if ($scheme === null || $scheme === '') {
            throw new ArgumentException('The value cannot be null or empty.', 'scheme');
        }
        if (preg_match('/^' . HttpHeaders::TOKEN . '$/', $scheme) !== 1) {
            throw new FormatException("The format of value '$scheme' is invalid.");
        }
        $this->Scheme = $scheme;
        $this->Parameter = $parameter;
    }

    /** AuthenticationHeaderValue.Parse("Bearer token"): FormatException when it is not one. */
    public static function parse(?string $input): self
    {
        return self::parseOrNull($input) ?? throw new FormatException("The format of value '$input' is invalid.");
    }

    /** @param-out self|null $parsedValue */
    public static function tryParse(?string $input, mixed &$parsedValue): bool
    {
        $parsedValue = self::parseOrNull($input);

        return $parsedValue !== null;
    }

    /**
     * The value a text is, or null.
     *
     * @internal
     */
    public static function parseOrNull(?string $input): ?self
    {
        if (preg_match('/^\s*(' . HttpHeaders::TOKEN . ')(?:\s+(.*?))?\s*$/s', (string) $input, $m) !== 1) {
            return null;
        }

        return new self($m[1], ($m[2] ?? '') === '' ? null : $m[2]);
    }

    /** "Bearer token", or the scheme alone. */
    public function toString(): string
    {
        return $this->Parameter === null || $this->Parameter === '' ? $this->Scheme : "{$this->Scheme} {$this->Parameter}";
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /** The same scheme (ignoring case) and credentials. */
    public function equals(mixed $obj): bool
    {
        return $obj instanceof self && strcasecmp($this->Scheme, $obj->Scheme) === 0 && (string) $this->Parameter === (string) $obj->Parameter;
    }

    public function getHashCode(): int
    {
        return \SharpPhp\Runtime\Op::hashCode(strtolower($this->Scheme) . ' ' . $this->Parameter);
    }
}
