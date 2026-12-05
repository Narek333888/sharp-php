<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\System\IDisposable;

/**
 * IEnumerator<T>: goes through the elements of a collection one by one, as foreach does. It extends the non-generic
 * IEnumerator, whose Current is an object, and IDisposable.
 *
 * @template T
 */
interface IEnumerator extends \SharpPhp\Runtime\System\Collections\IEnumerator, IDisposable
{
    /**
     * The element the enumerator is at.
     *
     * @var T
     */
    public mixed $Current { get; }
}
