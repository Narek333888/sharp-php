<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

/**
 * System.Collections.IDictionaryEnumerator: the enumerator of an IDictionary, at an entry: its Key and Value, or both
 * as Entry (Current is the DictionaryEntry too).
 */
interface IDictionaryEnumerator extends IEnumerator
{
    /** The key of the entry the enumerator is at. */
    public mixed $Key { get; }

    /**
     * The value of the entry the enumerator is at.
     *
     * @sharp-var object|null
     */
    public mixed $Value { get; }

    /** The entry the enumerator is at. */
    public DictionaryEntry $Entry { get; }
}
