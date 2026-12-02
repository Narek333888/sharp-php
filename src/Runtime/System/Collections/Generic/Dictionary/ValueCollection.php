<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic\Dictionary;

use SharpPhp\Runtime\System\Collections\Generic\Dictionary;
use SharpPhp\Runtime\System\Collections\Generic\ValueView;

/**
 * Dictionary<TKey, TValue>.ValueCollection: the values of a dictionary; they follow its changes.
 *
 * @template TKey
 * @template TValue
 * @sharp-element TValue
 *
 * @extends ValueView<TValue>
 */
final class ValueCollection extends ValueView
{
    /** @return \Iterator<int, TValue> */
    public function getIterator(): \Iterator
    {
        /** @var \Iterator<int, TValue> */
        return $this->dictionary instanceof Dictionary ? $this->dictionary->iterate(false) : parent::getIterator();
    }
}
