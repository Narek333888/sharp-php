<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

/**
 * IAsyncEnumerable<T>: a sequence whose next element may have to be awaited (await foreach).
 *
 * @template T
 * @sharp-element T
 */
interface IAsyncEnumerable
{
    /**
     * What "await foreach" goes through.
     *
     * @return IAsyncEnumerator<T>
     */
    public function getAsyncEnumerator(): IAsyncEnumerator;
}
