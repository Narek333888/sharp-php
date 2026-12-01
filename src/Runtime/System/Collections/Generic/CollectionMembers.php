<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\System\Linq\Enumerable;

/**
 * What every collection of the runtime library is for PHP code: countable, and JSON.
 *
 * @internal
 * @template T
 */
trait CollectionMembers
{
    /** @use EnumerableMethods<T> */
    use EnumerableMethods;

    /**
     * LINQ's Count() and Count(x => ...), and Countable's count() (PHP method names ignore case,
     * so the two must be one method).
     *
     * @sharp-return int
     * @return int<0, max>
     */
    public function count(?\Closure $predicate = null): int
    {
        return $predicate === null ? max(0, $this->Count) : Enumerable::count($this, $predicate);
    }

    /**
     * json_encode() (and Laravel's JSON responses) write the items as a JSON array.
     *
     * @return list<mixed>
     */
    public function jsonSerialize(): array
    {
        return iterator_to_array($this, false);
    }
}
