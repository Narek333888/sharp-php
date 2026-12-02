<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

/**
 * Text that JSON needs no escapes for.
 *
 * @internal
 */
final readonly class JsonText
{
    public function __construct(public string $text)
    {
    }
}
