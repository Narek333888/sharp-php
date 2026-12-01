<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable\ImmutableList;

use SharpPhp\Runtime\System\Collections\Generic\List_;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableList;

/**
 * ImmutableList<T>.Builder: a list that changes, until it is made immutable.
 *
 * @template T
 * @sharp-element T
 *
 * @extends List_<T>
 */
final class Builder extends List_
{
    /**
     * An immutable list of the elements it has now.
     *
     * @return ImmutableList<T>
     */
    public function toImmutable(): ImmutableList
    {
        return ImmutableList::createRange($this->toArray());
    }
}
