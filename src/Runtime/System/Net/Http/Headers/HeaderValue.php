<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http\Headers;

/**
 * A value of a typed header (MediaTypeHeaderValue, AuthenticationHeaderValue, ...): it is read from the header's text,
 * and written as .NET writes it.
 *
 * @internal
 */
interface HeaderValue extends \Stringable
{
    /** The value a text is, or null. */
    public static function parseOrNull(?string $input): ?self;
}
