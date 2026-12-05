<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http;

use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Collections\Generic\KeyValuePair;
use SharpPhp\Runtime\System\Net\Http\Headers\MediaTypeHeaderValue;

/**
 * System.Net.Http.FormUrlEncodedContent: an HTML form's fields, "a=1+2&b=%26", application/x-www-form-urlencoded:
 *
 *   await http.PostAsync(url, new FormUrlEncodedContent(new Dictionary<string, string> { ["q"] = text }));
 */
class FormUrlEncodedContent extends ByteArrayContent
{
    /** @param iterable<mixed>|null $nameValueCollection KeyValuePairs of names and values */
    public function __construct(?iterable $nameValueCollection)
    {
        $nameValueCollection ?? throw new ArgumentNullException('nameValueCollection');
        $pairs = [];
        foreach ($nameValueCollection as $pair) {
            if ($pair instanceof KeyValuePair) {
                $pairs[] = self::encode($pair->Key) . '=' . self::encode($pair->Value);
            }
        }
        HttpContent::__construct(implode('&', $pairs));
        $this->Headers->ContentType = new MediaTypeHeaderValue('application/x-www-form-urlencoded');
    }

    /** As .NET encodes a field: Uri.EscapeDataString, with "+" for a space. */
    private static function encode(mixed $text): string
    {
        return str_replace('%20', '+', rawurlencode(is_string($text) ? $text : ''));
    }
}
