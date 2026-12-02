<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Uri: an address such as https://example.com:8080/a/b?x=1#top. Immutable.
 */
final class Uri implements \JsonSerializable, \Stringable
{
    private const array PORTS = ['http' => 80, 'https' => 443, 'ftp' => 21, 'ws' => 80, 'wss' => 443];

    public readonly string $OriginalString;

    public readonly bool $IsAbsoluteUri;

    /** @var array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string} */
    private readonly array $parts;

    public string $Scheme {
        get => $this->absolute()['scheme'] ?? '';
    }

    public string $Host {
        get => strtolower($this->absolute()['host'] ?? '');
    }

    public int $Port {
        get => $this->absolute()['port'] ?? self::PORTS[$this->Scheme] ?? -1;
    }

    public bool $IsDefaultPort {
        get => !isset($this->absolute()['port']) || $this->absolute()['port'] === (self::PORTS[$this->Scheme] ?? -1);
    }

    public string $AbsolutePath {
        get => self::escapePath(($this->absolute()['path'] ?? '') === '' ? '/' : (string) $this->absolute()['path']);
    }

    /** "?x=1", or empty. */
    public string $Query {
        get => isset($this->absolute()['query']) ? '?' . $this->absolute()['query'] : '';
    }

    /** "#top", or empty. */
    public string $Fragment {
        get => isset($this->absolute()['fragment']) ? '#' . $this->absolute()['fragment'] : '';
    }

    public string $PathAndQuery {
        get => $this->AbsolutePath . $this->Query;
    }

    /** "example.com:8080", the port only when it is not the scheme's. */
    public string $Authority {
        get => $this->Host . ($this->IsDefaultPort ? '' : ':' . $this->Port);
    }

    public string $UserInfo {
        get => ($this->absolute()['user'] ?? '') . (isset($this->absolute()['pass']) ? ':' . $this->absolute()['pass'] : '');
    }

    public string $AbsoluteUri {
        get => $this->Scheme . '://' . ($this->UserInfo !== '' ? $this->UserInfo . '@' : '') . $this->Authority . $this->PathAndQuery . $this->Fragment;
    }

    /**
     * "/a/", "b" of "/a/b".
     *
     * @var Array_<string>
     * @sharp-var string[]
     */
    public Array_ $Segments {
        get {
            /** @var list<string> $segments */
            $segments = preg_split('~(?<=/)~', $this->AbsolutePath, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            return new Array_($segments, 'string');
        }
    }

    public bool $IsFile {
        get => $this->Scheme === 'file';
    }

    public bool $IsLoopback {
        get => in_array($this->Host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /** (text[, kind]) or (base, relative) */
    public function __construct(Uri|string $uriString, UriKind|Uri|string $uriKind = UriKind::Absolute)
    {
        if ($uriString instanceof self) {
            $relative = $uriKind instanceof self ? $uriKind->OriginalString : (is_string($uriKind) ? $uriKind : '');
            $uriString = self::resolve($uriString, $relative);
            $uriKind = UriKind::Absolute;
        }
        $parts = self::parse($uriString);
        $absolute = $parts !== null && isset($parts['scheme'], $parts['host']) || ($parts !== null && ($parts['scheme'] ?? '') === 'file');
        if ($uriKind === UriKind::Absolute && !$absolute) {
            throw new UriFormatException('Invalid URI: The format of the URI could not be determined.');
        }
        if ($uriKind === UriKind::Relative && $absolute) {
            throw new UriFormatException('Invalid URI: A relative URI cannot be created because the \'uriString\' parameter represents an absolute URI.');
        }
        $this->OriginalString = $uriString;
        $this->IsAbsoluteUri = $absolute;
        $this->parts = $parts ?? [];
    }

    /** @param-out Uri|null $result */
    public static function tryCreate(Uri|string|null $uriString, UriKind|Uri|string $uriKind, ?Uri &$result): bool
    {
        try {
            $result = $uriString === null ? null : new self($uriString, $uriKind);
        } catch (UriFormatException) {
            $result = null;
        }

        return $result !== null;
    }

    /** Whether the text is an address of that kind. */
    public static function isWellFormedUriString(?string $uriString, UriKind $uriKind): bool
    {
        return $uriString !== null && !preg_match('/\s/', $uriString) && self::tryCreate($uriString, $uriKind, $uri);
    }

    /** "a b&c" is "a%20b%26c". */
    public static function escapeDataString(string $stringToEscape): string
    {
        return rawurlencode($stringToEscape);
    }

    /** "a%20b" is "a b". */
    public static function unescapeDataString(string $stringToUnescape): string
    {
        return rawurldecode($stringToUnescape);
    }

    /** Escapes what may not be in an address, keeping its / ? # and so on. */
    public static function escapeUriString(string $stringToEscape): string
    {
        return (string) preg_replace_callback('/[^A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]/', static fn (array $m): string => rawurlencode($m[0]), $stringToEscape);
    }

    /** Whether it is http or https. */
    public static function checkSchemeName(?string $schemeName): bool
    {
        return $schemeName !== null && preg_match('/^[a-z][a-z0-9+.-]*$/i', $schemeName) === 1;
    }

    /** The address relative to this one. */
    public function makeRelativeUri(Uri $uri): Uri
    {
        $base = $this->AbsolutePath;
        $path = $uri->AbsolutePath;
        $prefix = substr($base, 0, (int) strrpos($base, '/') + 1);

        return new self(str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) . $uri->Query . $uri->Fragment : $uri->AbsoluteUri, UriKind::RelativeOrAbsolute);
    }

    /** The address, unescaped: "https://example.com/a b". */
    public function toString(): string
    {
        return $this->IsAbsoluteUri ? rawurldecode($this->AbsoluteUri) : $this->OriginalString;
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    public function jsonSerialize(): string
    {
        return $this->OriginalString;
    }

    /** Whether the other is the same address. */
    public function equals(mixed $comparand): bool
    {
        return ($comparand instanceof self || is_string($comparand)) && (string) $this === (string) ($comparand instanceof self ? $comparand : new self($comparand, UriKind::RelativeOrAbsolute));
    }

    /** A hash code: equal addresses have equal ones. */
    public function getHashCode(): int
    {
        return \SharpPhp\Runtime\Op::hashCode($this->toString());
    }

    /**
     * @internal
     * @sharp-operator equality
     */
    public static function opEquality(?Uri $a, ?Uri $b): bool
    {
        return $a === null ? $b === null : $a->equals($b);
    }

    /** @return array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string} */
    private function absolute(): array
    {
        if (!$this->IsAbsoluteUri) {
            throw new InvalidOperationException('This operation is not supported for a relative URI.');
        }

        return $this->parts;
    }

    /** @return array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string}|null */
    private static function parse(string $text): ?array
    {
        $parts = parse_url(trim($text));
        if ($parts === false) {
            return null;
        }
        if (isset($parts['scheme'])) {
            $parts['scheme'] = strtolower($parts['scheme']);
        }

        return $parts;
    }

    private static function resolve(Uri $base, string $relative): string
    {
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $relative) === 1) {
            return $relative;
        }
        $root = $base->Scheme . '://' . ($base->UserInfo !== '' ? $base->UserInfo . '@' : '') . $base->Authority;
        if (str_starts_with($relative, '//')) {
            return $base->Scheme . ':' . $relative;
        }
        if (str_starts_with($relative, '/')) {
            return $root . $relative;
        }
        if (str_starts_with($relative, '?')) {
            return $root . $base->AbsolutePath . $relative;
        }
        if (str_starts_with($relative, '#') || $relative === '') {
            return $root . $base->PathAndQuery . $relative;
        }
        $path = substr($base->AbsolutePath, 0, (int) strrpos($base->AbsolutePath, '/') + 1) . $relative;
        [$path, $rest] = array_pad(preg_split('/(?=[?#])/', $path, 2) ?: [$path], 2, '');
        $segments = [];
        foreach (explode('/', $path) as $i => $segment) {
            if ($segment === '..') {
                if (count($segments) > 1) {
                    array_pop($segments);
                }
            } elseif ($segment !== '.' || $i === 0) {
                $segments[] = $segment;
            }
        }
        $joined = implode('/', $segments);
        if (str_ends_with($path, '/..') || str_ends_with($path, '/.')) {
            $joined .= '/';
        }

        return $root . $joined . $rest;
    }

    private static function escapePath(string $path): string
    {
        return (string) preg_replace_callback('/[^A-Za-z0-9\-._~:\/@!$&\'()*+,;=%]/', static fn (array $m): string => rawurlencode($m[0]), $path);
    }
}
