<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http\Headers;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\FormatException;

/**
 * System.Net.Http.Headers.MediaTypeHeaderValue: a Content-Type, "application/json; charset=utf-8".
 *
 *   content.Headers.ContentType = new MediaTypeHeaderValue("application/json");
 *   string? charset = response.Content.Headers.ContentType?.CharSet;
 */
class MediaTypeHeaderValue implements HeaderValue
{
    private string $mediaType;

    /** @var list<array{0: string, 1: string|null}> the parameters ("charset", "utf-8"), as they were given */
    private array $parameters = [];

    /** "text/plain"; FormatException for a value that is not "type/subtype". */
    public string $MediaType {
        get => $this->mediaType;
        set(?string $value) {
            $this->mediaType = self::checkMediaType($value);
        }
    }

    /** The charset parameter ("utf-8"), as it was given (quotes too); null removes it. */
    public ?string $CharSet {
        get => $this->parameter('charset');
        set(?string $value) {
            $this->setParameter('charset', $value);
        }
    }

    /**
     * @sharp-overload fn(string $mediaType)
     * @sharp-overload fn(string $mediaType, string|null $charSet)
     */
    public function __construct(?string $mediaType, ?string $charSet = null)
    {
        $this->mediaType = self::checkMediaType($mediaType);
        if ($charSet !== null) {
            $this->setParameter('charset', $charSet);
        }
    }

    /** MediaTypeHeaderValue.Parse(text): FormatException when it is not a media type. */
    public static function parse(?string $input): static
    {
        return static::parseOrNull($input) ?? throw new FormatException("The format of value '$input' is invalid.");
    }

    /** @param-out static|null $parsedValue */
    public static function tryParse(?string $input, mixed &$parsedValue): bool
    {
        $parsedValue = static::parseOrNull($input);

        return $parsedValue !== null;
    }

    /**
     * The value a text is, or null.
     *
     * @internal
     */
    public static function parseOrNull(?string $input): ?static
    {
        preg_match_all('/(?:"(?:[^"\\\\]|\\\\.)*"|[^;"])+|(?<=;)(?=;|$)/', trim((string) $input), $m);
        $parts = $m[0];
        $type = trim((string) array_shift($parts));
        if (preg_match('/^' . HttpHeaders::TOKEN . '\/' . HttpHeaders::TOKEN . '$/', $type) !== 1) {
            return null;
        }
        // @phpstan-ignore new.static (MediaTypeWithQualityHeaderValue's constructor takes the media type first too)
        $value = new static($type);
        foreach ($parts as $part) {
            if (preg_match('/^\s*(' . HttpHeaders::TOKEN . ')\s*(?:=\s*(' . HttpHeaders::TOKEN . '|"(?:[^"\\\\]|\\\\.)*")\s*)?$/', $part, $p) !== 1) {
                return null;
            }
            $value->parameters[] = [$p[1], $p[2] ?? null];
        }

        return $value;
    }

    /** "type/subtype; name=value": as .NET writes it. */
    public function toString(): string
    {
        $text = $this->mediaType;
        foreach ($this->parameters as [$name, $value]) {
            $text .= $value === null ? "; $name" : "; $name=$value";
        }

        return $text;
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /** The same media type (ignoring case) and parameters. */
    public function equals(mixed $obj): bool
    {
        return $obj instanceof self && $obj::class === static::class && $this->key() === $obj->key();
    }

    public function getHashCode(): int
    {
        return \SharpPhp\Runtime\Op::hashCode($this->key());
    }

    /** The value of a parameter, by name (case-insensitive). */
    protected function parameter(string $name): ?string
    {
        foreach ($this->parameters as [$given, $value]) {
            if (strcasecmp($given, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /** Sets a parameter (null removes it): FormatException for a value that is neither a token nor a quoted string. */
    protected function setParameter(string $name, ?string $value): void
    {
        if ($value !== null && preg_match('/^(?:' . HttpHeaders::TOKEN . '|"(?:[^"\\\\]|\\\\.)*")$/', $value) !== 1) {
            throw new FormatException("The format of value '$value' is invalid.");
        }
        foreach ($this->parameters as $i => [$given]) {
            if (strcasecmp($given, $name) === 0) {
                if ($value === null) {
                    array_splice($this->parameters, $i, 1);
                } else {
                    $this->parameters[$i][1] = $value;
                }

                return;
            }
        }
        if ($value !== null) {
            $this->parameters[] = [$name, $value];
        }
    }

    private function key(): string
    {
        $parameters = array_map(static fn(array $p): string => strtolower($p[0]) . '=' . (str_starts_with((string) $p[1], '"') ? $p[1] : strtolower((string) $p[1])), $this->parameters);
        sort($parameters);

        return strtolower($this->mediaType) . ';' . implode(';', $parameters);
    }

    private static function checkMediaType(?string $mediaType): string
    {
        if ($mediaType === null) {
            throw new ArgumentNullException('mediaType');
        }
        if ($mediaType === '') {
            throw new ArgumentException('The value cannot be an empty string.', 'mediaType');
        }
        if (preg_match('/^' . HttpHeaders::TOKEN . '\/' . HttpHeaders::TOKEN . '$/', $mediaType) !== 1) {
            throw new FormatException("The format of value '$mediaType' is invalid.");
        }

        return $mediaType;
    }
}
