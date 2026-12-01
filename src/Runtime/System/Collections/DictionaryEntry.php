<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

use SharpPhp\Runtime\Op;

/**
 * System.Collections.DictionaryEntry: an entry of a Hashtable.
 *
 * @sharp-struct
 */
final class DictionaryEntry
{
    /**
     * @param mixed $key
     * @param mixed $value
     */
    public function __construct(
        /** The key. */
        public mixed $Key = null,
        /** The value. */
        public mixed $Value = null,
    ) {
    }

    /** "[key, value]", as in .NET. */
    public function toString(): string
    {
        return '[' . Op::str($this->Key) . ', ' . Op::str($this->Value) . ']';
    }
}
