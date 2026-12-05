<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

/**
 * System.Collections.IEnumerator: goes through the elements of a collection one by one; Current is an object. It is
 * not IDisposable (IEnumerator<T> is).
 */
interface IEnumerator
{
    /** The element the enumerator is at. */
    public mixed $Current { get; }

    /** Goes to the next element; false after the last one. */
    public function moveNext(): bool;

    /** Goes back before the first element. */
    public function reset(): void;
}
