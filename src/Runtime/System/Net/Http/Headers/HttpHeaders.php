<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http\Headers;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\KeyValuePair;
use SharpPhp\Runtime\System\FormatException;
use SharpPhp\Runtime\System\InvalidOperationException;

/**
 * System.Net.Http.Headers.HttpHeaders: the headers of a request, a response or a body, by name (case-insensitive), in
 * the order they were added; a header has one or more values. As in .NET, each kind of headers holds its own names:
 * Content-Type is a header of the body (content.Headers), Authorization one of the request, and
 * request.Headers.Add("Content-Type", ...) throws InvalidOperationException.
 *
 * @sharp-element KeyValuePair<string, IEnumerable<string>>
 *
 * @implements \IteratorAggregate<int, KeyValuePair<string, Array_<string>>>
 */
abstract class HttpHeaders implements \IteratorAggregate
{
    /** One value at most (a second is a FormatException). */
    private const int SINGLE = 0;

    /** Values separated by commas: "Accept: a/b, c/d" is two values. */
    private const int LIST = 1;

    /** Values separated by spaces: "User-Agent: App/1.0 (comment)" is two values. */
    private const int SPACE = 2;

    /** Each value as it is given. */
    private const int RAW = 3;

    /**
     * The headers .NET knows: lowercase name => [the name as .NET writes it, the headers that hold it ('request',
     * 'response', 'general': both, 'content', 'custom': any), how its values are listed].
     */
    private const array KNOWN = [
        'accept' => ['Accept', 'request', self::LIST],
        'accept-charset' => ['Accept-Charset', 'request', self::LIST],
        'accept-encoding' => ['Accept-Encoding', 'request', self::LIST],
        'accept-language' => ['Accept-Language', 'request', self::LIST],
        'authorization' => ['Authorization', 'request', self::SINGLE],
        'expect' => ['Expect', 'request', self::LIST],
        'from' => ['From', 'request', self::SINGLE],
        'host' => ['Host', 'request', self::SINGLE],
        'if-match' => ['If-Match', 'request', self::LIST],
        'if-modified-since' => ['If-Modified-Since', 'request', self::SINGLE],
        'if-none-match' => ['If-None-Match', 'request', self::LIST],
        'if-range' => ['If-Range', 'request', self::SINGLE],
        'if-unmodified-since' => ['If-Unmodified-Since', 'request', self::SINGLE],
        'max-forwards' => ['Max-Forwards', 'request', self::SINGLE],
        'proxy-authorization' => ['Proxy-Authorization', 'request', self::SINGLE],
        'range' => ['Range', 'request', self::SINGLE],
        'referer' => ['Referer', 'request', self::SINGLE],
        'te' => ['TE', 'request', self::LIST],
        'user-agent' => ['User-Agent', 'request', self::SPACE],
        'accept-ranges' => ['Accept-Ranges', 'response', self::LIST],
        'age' => ['Age', 'response', self::SINGLE],
        'etag' => ['ETag', 'response', self::SINGLE],
        'location' => ['Location', 'response', self::SINGLE],
        'proxy-authenticate' => ['Proxy-Authenticate', 'response', self::RAW],
        'retry-after' => ['Retry-After', 'response', self::SINGLE],
        'server' => ['Server', 'response', self::SPACE],
        'vary' => ['Vary', 'response', self::LIST],
        'www-authenticate' => ['WWW-Authenticate', 'response', self::RAW],
        'cache-control' => ['Cache-Control', 'general', self::RAW],
        'connection' => ['Connection', 'general', self::LIST],
        'date' => ['Date', 'general', self::SINGLE],
        'pragma' => ['Pragma', 'general', self::LIST],
        'trailer' => ['Trailer', 'general', self::LIST],
        'transfer-encoding' => ['Transfer-Encoding', 'general', self::LIST],
        'upgrade' => ['Upgrade', 'general', self::LIST],
        'via' => ['Via', 'general', self::LIST],
        'warning' => ['Warning', 'general', self::RAW],
        'allow' => ['Allow', 'content', self::LIST],
        'content-disposition' => ['Content-Disposition', 'content', self::SINGLE],
        'content-encoding' => ['Content-Encoding', 'content', self::LIST],
        'content-language' => ['Content-Language', 'content', self::LIST],
        'content-length' => ['Content-Length', 'content', self::SINGLE],
        'content-location' => ['Content-Location', 'content', self::SINGLE],
        'content-md5' => ['Content-MD5', 'content', self::SINGLE],
        'content-range' => ['Content-Range', 'content', self::SINGLE],
        'content-type' => ['Content-Type', 'content', self::SINGLE],
        'expires' => ['Expires', 'content', self::SINGLE],
        'last-modified' => ['Last-Modified', 'content', self::SINGLE],
        'access-control-allow-credentials' => ['Access-Control-Allow-Credentials', 'custom', self::RAW],
        'access-control-allow-headers' => ['Access-Control-Allow-Headers', 'custom', self::RAW],
        'access-control-allow-methods' => ['Access-Control-Allow-Methods', 'custom', self::RAW],
        'access-control-allow-origin' => ['Access-Control-Allow-Origin', 'custom', self::RAW],
        'access-control-expose-headers' => ['Access-Control-Expose-Headers', 'custom', self::RAW],
        'access-control-max-age' => ['Access-Control-Max-Age', 'custom', self::RAW],
        'alt-svc' => ['Alt-Svc', 'custom', self::RAW],
        'content-security-policy' => ['Content-Security-Policy', 'custom', self::RAW],
        'cookie' => ['Cookie', 'custom', self::RAW],
        'keep-alive' => ['Keep-Alive', 'custom', self::RAW],
        'link' => ['Link', 'custom', self::RAW],
        'origin' => ['Origin', 'custom', self::RAW],
        'referrer-policy' => ['Referrer-Policy', 'custom', self::RAW],
        'set-cookie' => ['Set-Cookie', 'custom', self::RAW],
        'strict-transport-security' => ['Strict-Transport-Security', 'custom', self::RAW],
        'upgrade-insecure-requests' => ['Upgrade-Insecure-Requests', 'custom', self::RAW],
        'x-content-type-options' => ['X-Content-Type-Options', 'custom', self::RAW],
        'x-frame-options' => ['X-Frame-Options', 'custom', self::RAW],
        'x-powered-by' => ['X-Powered-By', 'custom', self::RAW],
        'x-request-id' => ['X-Request-ID', 'custom', self::RAW],
        'x-ua-compatible' => ['X-UA-Compatible', 'custom', self::RAW],
        'x-xss-protection' => ['X-XSS-Protection', 'custom', self::RAW],
    ];

    /**
     * The headers whose values are objects (headers.Accept, content.Headers.ContentType): lowercase name => class.
     *
     * @var array<string, class-string<HeaderValue>>
     */
    private const array TYPED = [
        'accept' => MediaTypeWithQualityHeaderValue::class,
        'content-type' => MediaTypeHeaderValue::class,
        'authorization' => AuthenticationHeaderValue::class,
        'proxy-authorization' => AuthenticationHeaderValue::class,
        'user-agent' => ProductInfoHeaderValue::class,
        'server' => ProductInfoHeaderValue::class,
    ];

    /** A header name, or a token of a value: RFC 9110's tchar. */
    public const string TOKEN = "[!#$%&'*+\\-.^_`|~0-9A-Za-z]+";

    /**
     * lowercase name => [the name, the values: strings, or the objects of a typed header (headers.Accept.Add(value)
     * keeps the object, so a change to it is a change to the header, as in .NET)]
     *
     * @var array<string, array{0: string, 1: list<string|HeaderValue>}>
     */
    private array $headers = [];

    /** Whether it holds the headers of a kind: 'request', 'response', 'general' or 'content'. */
    abstract protected function holds(string $kind): bool;

    /**
     * headers.Add(name, value), headers.Add(name, values): FormatException for a value the header cannot have (Accept
     * "bad"), or a second value of a header that has one (Authorization).
     *
     * @param iterable<string|null>|string|null $value
     * @sharp-overload fn(string $name, string|null $value)
     * @sharp-overload fn(string $name, iterable<string|null> $values)
     */
    public function add(?string $name, iterable|string|null $value): void
    {
        $key = $this->descriptor($name);
        $values = [];
        foreach (is_iterable($value) ? $value : [$value] as $one) {
            array_push($values, ...$this->parse($key, (string) $one));
        }
        $this->append($key, (string) $name, $values);
    }

    /**
     * headers.TryAddWithoutValidation(name, value): adds the value as it is, unchecked; false for a name these headers
     * do not hold (Content-Type in request.Headers).
     *
     * @param iterable<string|null>|string|null $value
     * @sharp-overload fn(string $name, string|null $value)
     * @sharp-overload fn(string $name, iterable<string|null> $values)
     */
    public function tryAddWithoutValidation(?string $name, iterable|string|null $value): bool
    {
        $key = $this->tryDescriptor($name);
        if ($key === null) {
            return false;
        }
        foreach (is_iterable($value) ? $value : [$value] as $one) {
            $this->headers[$key] ??= [$this->displayName($key, (string) $name), []];
            $this->headers[$key][1][] = (string) $one;
        }

        return true;
    }

    /** headers.Remove(name): whether the header was there. */
    public function remove(?string $name): bool
    {
        $key = $this->descriptor($name);
        $had = isset($this->headers[$key]);
        unset($this->headers[$key]);

        return $had;
    }

    /** headers.Contains(name) */
    public function contains(?string $name): bool
    {
        return isset($this->headers[$this->descriptor($name)]);
    }

    /** headers.Clear() */
    public function clear(): void
    {
        $this->headers = [];
    }

    /**
     * headers.GetValues(name): InvalidOperationException when the header is not there.
     *
     * @return Array_<string>
     * @sharp-return IEnumerable<string>
     */
    public function getValues(?string $name): Array_
    {
        $key = $this->descriptor($name);
        if (!isset($this->headers[$key])) {
            throw new InvalidOperationException('The given header was not found.');
        }

        return new Array_($this->values($key), 'string');
    }

    /**
     * headers.TryGetValues(name, out var values): false (values null) when the header is not there, or is not one of
     * these headers.
     *
     * @param-out Array_<string>|null $values
     * @sharp-param-out IEnumerable<string> $values
     */
    public function tryGetValues(?string $name, mixed &$values): bool
    {
        $name ?? throw new ArgumentNullException('name');
        $key = $this->tryDescriptor($name);
        $values = $key !== null && isset($this->headers[$key]) ? new Array_($this->values($key), 'string') : null;

        return $values !== null;
    }

    /** @return \Generator<int, KeyValuePair<string, Array_<string>>> */
    public function getIterator(): \Generator
    {
        foreach ($this->headers as $key => [$name]) {
            yield new KeyValuePair($name, new Array_($this->values($key), 'string'));
        }
    }

    /** Each header on a line, "Name: value, value", as .NET writes them. */
    public function toString(): string
    {
        $text = '';
        foreach ($this->lines() as $line) {
            $text .= $line . PHP_EOL;
        }

        return $text;
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /**
     * The headers as they are sent: "Name: value, value".
     *
     * @internal
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = [];
        foreach ($this->headers as $key => [$name]) {
            $lines[] = "$name: " . $this->joined($key);
        }

        return $lines;
    }

    /**
     * A header's values joined as .NET writes them: with ", " (with " " for User-Agent and Server).
     *
     * @internal
     */
    public function joined(string $name): string
    {
        $key = strtolower($name);

        return implode((self::KNOWN[$key][2] ?? self::RAW) === self::SPACE ? ' ' : ', ', $this->values($key));
    }

    /**
     * The values of a typed header as objects (the ones that are valid), each kept: a change to one changes the header.
     *
     * @internal
     * @template T of HeaderValue
     * @param class-string<T> $class
     * @return list<T>
     */
    public function objects(string $name, string $class): array
    {
        $key = strtolower($name);
        if (!isset($this->headers[$key])) {
            return [];
        }
        $objects = [];
        $kept = [];
        foreach ($this->headers[$key][1] as $value) {
            if (is_string($value)) {
                $parsed = array_map(static fn(string $piece): ?HeaderValue => $class::parseOrNull($piece), $this->pieces($key, $value));
                $parsed = array_values(array_filter($parsed, static fn(?HeaderValue $o): bool => $o instanceof $class));
                // A text of one valid value is kept as the object, which then is the header's value.
                $kept[] = count($parsed) === 1 && count($this->pieces($key, $value)) === 1 ? $parsed[0] : $value;
                array_push($objects, ...$parsed);
            } else {
                $kept[] = $value;
                if ($value instanceof $class) {
                    $objects[] = $value;
                }
            }
        }
        $this->headers[$key] = [$this->headers[$key][0], $kept];

        return $objects;
    }

    /**
     * Adds an object to a typed header (headers.Accept.Add(value)).
     *
     * @internal
     */
    public function addObject(string $name, HeaderValue $value): void
    {
        $this->append(strtolower($name), $name, [$value]);
    }

    /**
     * Removes the value equal to an object from a typed header: whether there was one.
     *
     * @internal
     */
    public function removeObject(string $name, HeaderValue $value): bool
    {
        $key = strtolower($name);
        foreach ($this->objects($name, $value::class) as $object) {
            $values = $this->headers[$key][1];
            $index = array_search($object, $values, true);
            if ($index === false || !self::same($object, $value)) {
                continue; // not equal, or one of several values in a text: not taken apart
            }
            array_splice($values, $index, 1);
            if ($values === []) {
                unset($this->headers[$key]);
            } else {
                $this->headers[$key] = [$this->headers[$key][0], $values];
            }

            return true;
        }

        return false;
    }

    /**
     * Whether a typed header has a value equal to an object.
     *
     * @internal
     */
    public function containsObject(string $name, HeaderValue $value): bool
    {
        foreach ($this->objects($name, $value::class) as $object) {
            if (self::same($object, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A header's values as text (none when it is not there).
     *
     * @internal
     * @return list<string>
     */
    public function texts(string $name): array
    {
        return $this->values(strtolower($name));
    }

    /**
     * Removes a value of a header given as text: whether it was there.
     *
     * @internal
     */
    public function removeText(string $name, string $value): bool
    {
        $key = strtolower($name);
        $values = $this->values($key);
        $index = array_search($value, $values, true);
        if ($index === false) {
            return false;
        }
        array_splice($values, $index, 1);
        if ($values === []) {
            unset($this->headers[$key]);
        } else {
            $this->headers[$key] = [$this->headers[$key][0] ?? $name, $values];
        }

        return true;
    }

    /**
     * Removes a header, whatever these headers hold.
     *
     * @internal
     */
    public function removeHeader(string $name): void
    {
        unset($this->headers[strtolower($name)]);
    }

    /**
     * A header as a response gave it: added as it is.
     *
     * @internal
     */
    public function received(string $name, string $value): void
    {
        $key = strtolower($name);
        $this->headers[$key] ??= [$this->displayName($key, $name), []];
        $this->headers[$key][1][] = $value;
    }

    /**
     * Adds the headers of another that it does not have (the client's DefaultRequestHeaders to a request's).
     *
     * @internal
     */
    public function addMissing(self $other): void
    {
        foreach ($other->headers as $key => $header) {
            $this->headers[$key] ??= $header;
        }
    }

    /**
     * Whether a header is one of a body's (Content-Type).
     *
     * @internal
     */
    public static function isContentHeader(string $name): bool
    {
        return (self::KNOWN[strtolower($name)][1] ?? null) === 'content';
    }

    /**
     * The first value of a typed header, as an object; null when there is none, or it is not valid.
     *
     * @template T of HeaderValue
     * @param class-string<T> $class
     * @return T|null
     */
    protected function first(string $name, string $class): ?HeaderValue
    {
        return $this->objects($name, $class)[0] ?? null;
    }

    /** The first value of a header, as text. */
    protected function firstText(string $name): ?string
    {
        return $this->values(strtolower($name))[0] ?? null;
    }

    /** Sets a header to one value (null removes it). */
    protected function replace(string $name, string|HeaderValue|null $value): void
    {
        $key = strtolower($name);
        if ($value === null) {
            unset($this->headers[$key]);

            return;
        }
        $this->headers[$key] = [$this->displayName($key, $name), [$value]];
    }

    /**
     * The values of a header, as text: a value added as it is, or as a response gave it, is taken apart and written as
     * .NET writes it ("text/plain;charset=UTF-8" is "text/plain; charset=UTF-8").
     *
     * @return list<string>
     */
    private function values(string $key): array
    {
        $values = [];
        foreach ($this->headers[$key][1] ?? [] as $value) {
            if (!is_string($value)) {
                $values[] = (string) $value;
                continue;
            }
            $class = self::TYPED[$key] ?? null;
            foreach ($this->pieces($key, $value) as $piece) {
                $parsed = $class === null ? null : $class::parseOrNull($piece);
                $values[] = $parsed === null ? $piece : $parsed->toString();
            }
        }

        return $values;
    }

    /**
     * A header's text as its values: split at commas (Accept), or spaces (User-Agent), or whole.
     *
     * @return list<string>
     */
    private function pieces(string $key, string $text): array
    {
        $listing = self::KNOWN[$key][2] ?? self::RAW;
        if ($listing === self::LIST) {
            preg_match_all('/(?:"(?:[^"\\\\]|\\\\.)*"|[^,"])+/', $text, $m);
            $pieces = array_values(array_filter(array_map(trim(...), $m[0]), static fn(string $p): bool => $p !== ''));

            return $pieces === [] ? [trim($text)] : $pieces;
        }
        if ($listing === self::SPACE) {
            preg_match_all('/\((?:[^()\\\\]|\\\\.|\((?:[^()\\\\]|\\\\.)*\))*\)|[^\s(]+/', $text, $m);

            return $m[0] === [] ? [trim($text)] : $m[0];
        }

        return [$listing === self::SINGLE ? trim($text) : $text];
    }

    /**
     * The values of a header that is added (Add): checked as .NET checks them, and objects for a typed header.
     *
     * @return list<string|HeaderValue>
     */
    private function parse(string $key, string $text): array
    {
        if (strpbrk($text, "\r\n\0") !== false) {
            throw new FormatException('New-line or NUL characters are not allowed in header values.');
        }
        $class = self::TYPED[$key] ?? null;
        $pieces = $this->pieces($key, $text);
        if ($class !== null) {
            return array_map(static fn(string $piece): HeaderValue => $class::parseOrNull($piece) ?? throw new FormatException("The format of value '$text' is invalid."), $pieces);
        }
        if ($key === 'content-length' && preg_match('/^\d+$/', trim($text)) !== 1) {
            throw new FormatException("The format of value '$text' is invalid.");
        }

        return $pieces;
    }

    /** @param list<string|HeaderValue> $values */
    private function append(string $key, string $name, array $values): void
    {
        $existing = $this->headers[$key][1] ?? [];
        if ((self::KNOWN[$key][2] ?? self::RAW) === self::SINGLE && count($existing) + count($values) > 1) {
            throw new FormatException("Cannot add value because header '" . $this->displayName($key, $name) . "' does not support multiple values.");
        }
        $this->headers[$key] = [$this->headers[$key][0] ?? $this->displayName($key, $name), [...$existing, ...$values]];
    }

    /** The lowercase name of a header these headers hold; ArgumentException, FormatException or InvalidOperationException. */
    private function descriptor(?string $name): string
    {
        if ($name === null) {
            throw new ArgumentNullException('name');
        }
        if ($name === '') {
            throw new ArgumentException('The value cannot be an empty string.', 'name');
        }
        if (preg_match('/^' . self::TOKEN . '$/', $name) !== 1) {
            throw new FormatException("The header name '$name' has an invalid format.");
        }
        $key = strtolower($name);
        $kind = self::KNOWN[$key][1] ?? 'custom';
        if ($kind !== 'custom' && !$this->holds($kind)) {
            throw new InvalidOperationException("Misused header name, '$name'. Make sure request headers are used with HttpRequestMessage, response headers with HttpResponseMessage, and content headers with HttpContent objects.");
        }

        return $key;
    }

    private function tryDescriptor(?string $name): ?string
    {
        try {
            return $this->descriptor($name);
        } catch (FormatException|InvalidOperationException|ArgumentException) {
            return null;
        }
    }

    private function displayName(string $key, string $name): string
    {
        return self::KNOWN[$key][0] ?? $name;
    }

    private static function same(HeaderValue $a, HeaderValue $b): bool
    {
        return method_exists($a, 'equals') ? (bool) $a->equals($b) : $a == $b;
    }
}
