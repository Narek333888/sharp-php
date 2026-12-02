<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.IFormattable: what ToString(format, provider) can write.
 */
interface IFormattable
{
    /** The text in a format and a culture. */
    public function toString(mixed $format = null, mixed $formatProvider = null): string;
}
