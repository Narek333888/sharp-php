<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\System\IAsyncDisposable;
use SharpPhp\Runtime\System\Threading\Tasks\Task;

/**
 * IAsyncEnumerator<T>: goes through the elements of an asynchronous sequence.
 *
 * @template T
 */
interface IAsyncEnumerator extends IAsyncDisposable
{
    /**
     * The element the enumerator is at.
     *
     * @var T
     */
    public mixed $Current { get; }

    /**
     * Goes to the next element; the task's result is false after the last one.
     *
     * @return Task<bool>
     */
    public function moveNextAsync(): Task;
}
