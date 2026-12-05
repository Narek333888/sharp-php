<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http;

use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Net\Http\Headers\MediaTypeHeaderValue;
use SharpPhp\Runtime\System\Text\Encoding;

/**
 * System.Net.Http.StringContent: a text body, "text/plain; charset=utf-8" unless told otherwise:
 *
 *   await http.PostAsync(url, new StringContent(json, Encoding.UTF8, "application/json"));
 */
class StringContent extends ByteArrayContent
{
    /**
     * @sharp-overload fn(string $content)
     * @sharp-overload fn(string $content, Encoding|null $encoding)
     * @sharp-overload fn(string $content, Encoding|null $encoding, string|null $mediaType)
     * @sharp-overload fn(string $content, MediaTypeHeaderValue $mediaType)
     * @sharp-overload fn(string $content, Encoding|null $encoding, MediaTypeHeaderValue $mediaType)
     */
    public function __construct(?string $content, Encoding|MediaTypeHeaderValue|null $encoding = null, MediaTypeHeaderValue|string|null $mediaType = null)
    {
        $content ?? throw new ArgumentNullException('content');
        if ($encoding instanceof MediaTypeHeaderValue) {
            [$encoding, $mediaType] = [null, $encoding];
        }
        if (!$mediaType instanceof MediaTypeHeaderValue) {
            // Checked before the body, as .NET does: "text/plain; charset=x" is not a media type.
            $mediaType = new MediaTypeHeaderValue($mediaType ?? 'text/plain');
            $mediaType->CharSet = $encoding->WebName ?? 'utf-8';
        }
        // The bytes as they are, not through a byte[] (ByteArrayContent's constructor).
        HttpContent::__construct($encoding === null || $encoding === Encoding::$UTF8 ? $content : pack('C*', ...$encoding->getBytes($content)));
        $this->Headers->ContentType = $mediaType;
    }
}
