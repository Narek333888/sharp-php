<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http;

/**
 * The body of a response that HttpClient received.
 *
 * @internal
 */
final class ReceivedContent extends HttpContent
{
    public function __construct(string $body)
    {
        parent::__construct($body);
    }
}
