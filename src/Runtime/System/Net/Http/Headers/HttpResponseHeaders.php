<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http\Headers;

use SharpPhp\Runtime\System\Uri;
use SharpPhp\Runtime\System\UriKind;

/**
 * System.Net.Http.Headers.HttpResponseHeaders: the headers of a response (response.Headers), without the ones of its
 * body, which are response.Content.Headers (Content-Type):
 *
 *   IEnumerable<string> ids = response.Headers.GetValues("X-Request-ID");
 */
final class HttpResponseHeaders extends HttpHeaders
{
    /** The Location header (where a created resource is), or null; null removes it. */
    public ?Uri $Location {
        get => ($text = $this->firstText('Location')) !== null && Uri::tryCreate($text, UriKind::RelativeOrAbsolute, $uri) ? $uri : null;
        set(?Uri $value) {
            $this->replace('Location', $value?->OriginalString);
        }
    }

    /** @internal */
    public function __construct() {}

    protected function holds(string $kind): bool
    {
        return $kind === 'response' || $kind === 'general';
    }
}
