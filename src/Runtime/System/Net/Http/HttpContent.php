<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\System\IO\MemoryStream;
use SharpPhp\Runtime\System\Net\Http\Headers\HttpContentHeaders;
use SharpPhp\Runtime\System\Text\Encoding;
use SharpPhp\Runtime\System\Threading\CancellationToken;
use SharpPhp\Runtime\System\Threading\Tasks\Task;

/**
 * System.Net.Http.HttpContent: the body of a request (StringContent, ByteArrayContent, FormUrlEncodedContent) or of a
 * response, with its headers (Content-Type).
 */
abstract class HttpContent implements \SharpPhp\Runtime\System\IDisposable
{
    /** Content-Type, Content-Length, ... */
    public HttpContentHeaders $Headers {
        get => $this->headers ??= new HttpContentHeaders(fn(): int => strlen($this->body));
    }

    private ?HttpContentHeaders $headers = null;

    protected function __construct(
        /** The bytes. */
        private readonly string $body = '',
    ) {}

    /**
     * The body as text, decoded as its Content-Type's charset says (UTF-8 without one; a byte order mark decides too).
     *
     * @return Task<mixed>
     * @sharp-return Task<string>
     */
    public function readAsStringAsync(?CancellationToken $cancellationToken = null): Task
    {
        return Task::fromResult($this->text());
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<byte[]>
     */
    public function readAsByteArrayAsync(?CancellationToken $cancellationToken = null): Task
    {
        return Task::fromResult(Array_::bytes($this->body));
    }

    /**
     * The body as a read-only stream.
     *
     * @return Task<mixed>
     * @sharp-return Task<Stream>
     */
    public function readAsStreamAsync(?CancellationToken $cancellationToken = null): Task
    {
        return Task::fromResult(new MemoryStream(Array_::bytes($this->body), false));
    }

    /** As .NET's: nothing to release in PHP. */
    public function dispose(): void {}

    /** @internal the bytes, as they are sent */
    public function bytes(): string
    {
        return $this->body;
    }

    /** @internal the body as text, as ReadAsStringAsync gives it */
    public function text(): string
    {
        $boms = ["\u{FEFF}" => Encoding::$UTF8, "\xFF\xFE\x00\x00" => Encoding::$UTF32, "\xFF\xFE" => Encoding::$Unicode, "\xFE\xFF" => Encoding::$BigEndianUnicode];
        $charset = $this->Headers->ContentType?->CharSet;
        $charset = $charset === null ? null : trim($charset, '"');
        foreach ($boms as $bom => $encoding) {
            if (str_starts_with($this->body, $bom) && ($charset === null || strcasecmp($charset, $encoding->WebName) === 0)) {
                return $encoding->decodeRaw(substr($this->body, strlen($bom)));
            }
        }
        if ($charset === null || $charset === '' || in_array(strtolower($charset), ['utf-8', 'utf8'], true)) {
            return Encoding::$UTF8->decodeRaw($this->body);
        }
        try {
            return (string) mb_convert_encoding($this->body, 'UTF-8', $charset);
        } catch (\ValueError $e) {
            throw new InvalidOperationException('The character set provided in ContentType is invalid. Cannot read content as string using an invalid character set.', $e);
        }
    }
}
