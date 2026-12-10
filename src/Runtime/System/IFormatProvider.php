<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.IFormatProvider: how numbers and dates are written: CultureInfo, NumberFormatInfo, DateTimeFormatInfo, or a
 * class of the program whose GetFormat gives one of them, or an ICustomFormatter.
 */
interface IFormatProvider
{
    /**
     * The object of the type that writes values (a NumberFormatInfo, a DateTimeFormatInfo, an ICustomFormatter), or null.
     *
     * @sharp-param Type|null $formatType
     * @sharp-return object|null
     */
    public function getFormat(mixed $formatType): mixed;
}
