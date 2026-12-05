<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http\Headers;

use SharpPhp\Runtime\System\ArgumentOutOfRangeException;

/**
 * System.Net.Http.Headers.HttpContentHeaders: the headers of a body (content.Headers): Content-Type, Content-Length,
 * Content-Language, ...
 *
 *   string? type = response.Content.Headers.ContentType?.MediaType;
 */
final class HttpContentHeaders extends HttpHeaders
{
    /** The Content-Type header, or null; null removes it. */
    public ?MediaTypeHeaderValue $ContentType {
        get => $this->first('Content-Type', MediaTypeHeaderValue::class);
        set(?MediaTypeHeaderValue $value) {
            $this->replace('Content-Type', $value);
        }
    }

    /**
     * The Content-Length header; without one, the body's length (which is then the header, as in .NET).
     *
     * @sharp-var long?
     */
    public ?int $ContentLength {
        get {
            $stored = $this->firstText('Content-Length');
            if ($stored !== null || $this->lengthSet) {
                return $stored === null ? null : (int) $stored;
            }
            $length = ($this->length)();
            $this->replace('Content-Length', (string) $length);

            return $length;
        }
        set(?int $value) {
            if ($value !== null && $value < 0) {
                throw new ArgumentOutOfRangeException('value', $value, "value ('$value') must be greater than or equal to '0'.");
            }
            $this->replace('Content-Length', $value === null ? null : (string) $value);
            $this->lengthSet = true;
        }
    }

    /** @var HttpHeaderValueCollection<string> the Content-Language header's languages */
    public HttpHeaderValueCollection $ContentLanguage {
        get => $this->language ??= HttpHeaderValueCollection::ofTexts($this, 'Content-Language');
    }

    /** @var HttpHeaderValueCollection<string> the Content-Encoding header's codings ("gzip") */
    public HttpHeaderValueCollection $ContentEncoding {
        get => $this->encoding ??= HttpHeaderValueCollection::ofTexts($this, 'Content-Encoding');
    }

    /** @var HttpHeaderValueCollection<string>|null */
    private ?HttpHeaderValueCollection $language = null;

    /** @var HttpHeaderValueCollection<string>|null */
    private ?HttpHeaderValueCollection $encoding = null;

    private bool $lengthSet = false;

    /**
     * Stores the body's length as the Content-Length header (when it has none), as .NET does when it sends the body.
     *
     * @internal
     */
    public function storeLength(): void
    {
        $this->ContentLength ??= null;
    }

    /**
     * @internal
     * @param \Closure(): int $length the body's length
     */
    public function __construct(private readonly \Closure $length) {}

    protected function holds(string $kind): bool
    {
        return $kind === 'content';
    }
}
