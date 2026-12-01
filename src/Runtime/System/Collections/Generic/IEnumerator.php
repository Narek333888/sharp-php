<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\System\IDisposable;

/**
 * IEnumerator<T>: goes through the elements of a collection one by one, as foreach does.
 *
 * @template T
 */
interface IEnumerator extends IDisposable
{
    /**
     * The element the enumerator is at.
     *
     * @var T
     */
    public mixed $Current { get; }

    /** Goes to the next element; false after the last one. */
    public function moveNext(): bool;

    /** Goes back before the first element. */
    public function reset(): void;
}
