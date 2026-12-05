<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http\Headers;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\FormatException;

/**
 * System.Net.Http.Headers.ProductHeaderValue: a product of a User-Agent header, "MyApp/1.0".
 */
final class ProductHeaderValue implements HeaderValue
{
    public readonly string $Name;

    public readonly ?string $Version;

    /**
     * @sharp-overload fn(string $name)
     * @sharp-overload fn(string $name, string|null $version)
     */
    public function __construct(?string $name, ?string $version = null)
    {
        if ($name === null || $name === '') {
            throw new ArgumentException('The value cannot be null or empty.', 'name');
        }
        foreach ([$name, $version] as $part) {
            if ($part !== null && $part !== '' && preg_match('/^' . HttpHeaders::TOKEN . '$/', $part) !== 1) {
                throw new FormatException("The format of value '$part' is invalid.");
            }
        }
        $this->Name = $name;
        $this->Version = $version === '' ? null : $version;
    }

    /** ProductHeaderValue.Parse("MyApp/1.0"): FormatException when it is not one. */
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
        $token = HttpHeaders::TOKEN;

        return preg_match("/^\\s*($token)(?:\\/($token))?\\s*$/", (string) $input, $m) === 1 ? new self($m[1], $m[2] ?? null) : null;
    }

    /** "Name/Version", or the name alone. */
    public function toString(): string
    {
        return $this->Version === null ? $this->Name : "{$this->Name}/{$this->Version}";
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /** The same name and version (ignoring case). */
    public function equals(mixed $obj): bool
    {
        return $obj instanceof self && strcasecmp($this->toString(), $obj->toString()) === 0;
    }

    public function getHashCode(): int
    {
        return \SharpPhp\Runtime\Op::hashCode(strtolower($this->toString()));
    }
}
