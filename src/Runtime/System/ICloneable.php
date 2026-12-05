<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.ICloneable: Clone() gives a copy of the object (arrays, ArrayList, Hashtable, BitArray and CultureInfo have
 * one).
 */
interface ICloneable
{
    /** A copy of the object. */
    public function clone(): mixed;
}
