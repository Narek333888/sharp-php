<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.ICustomFormatter: what a format provider gives for typeof(ICustomFormatter) to write the arguments of
 * string.Format(provider, ...) itself; null from Format writes the argument as without it.
 */
interface ICustomFormatter
{
    /**
     * The argument's text in the format item's format (null without one).
     *
     * @sharp-param string|null $format
     * @sharp-param object|null $arg
     * @sharp-param IFormatProvider|null $formatProvider
     */
    public function format(mixed $format, mixed $arg, mixed $formatProvider): ?string;
}
