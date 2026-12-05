<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http\Headers;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;

/**
 * System.Net.Http.Headers.MediaTypeWithQualityHeaderValue: a media type an Accept header asks for, with its weight:
 *
 *   http.DefaultRequestHeaders.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
 *   new MediaTypeWithQualityHeaderValue("text/plain", 0.5)   // "text/plain; q=0.5"
 */
final class MediaTypeWithQualityHeaderValue extends MediaTypeHeaderValue
{
    /** The q parameter, 0 to 1; null when there is none. */
    public ?float $Quality {
        get => is_numeric($q = $this->parameter('q')) ? (float) $q : null;
        set(?float $value) {
            $this->setParameter('q', $value === null ? null : self::quality($value));
        }
    }

    /**
     * @sharp-overload fn(string $mediaType)
     * @sharp-overload fn(string $mediaType, double $quality)
     */
    public function __construct(?string $mediaType, ?float $quality = null)
    {
        parent::__construct($mediaType);
        if ($quality !== null) {
            $this->Quality = $quality;
        }
    }

    /** As .NET writes a quality: "0.5", "1.0", at most 3 decimals. */
    private static function quality(float $value): string
    {
        if ($value < 0) {
            throw new ArgumentOutOfRangeException('d', $value, "d ('" . Op::doubleText($value) . "') must be greater than or equal to '0'.");
        }
        if ($value > 1) {
            throw new ArgumentOutOfRangeException('d', $value, "d ('" . Op::doubleText($value) . "') must be less than or equal to '1'.");
        }
        $text = rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');

        return str_contains($text, '.') ? $text : "$text.0";
    }
}
