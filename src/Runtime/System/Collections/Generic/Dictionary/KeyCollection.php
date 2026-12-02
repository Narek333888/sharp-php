<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic\Dictionary;

use SharpPhp\Runtime\System\Collections\Generic\Dictionary;
use SharpPhp\Runtime\System\Collections\Generic\KeyView;

/**
 * Dictionary<TKey, TValue>.KeyCollection: the keys of a dictionary; they follow its changes.
 *
 * @template TKey
 * @template TValue
 * @sharp-element TKey
 *
 * @extends KeyView<TKey>
 */
final class KeyCollection extends KeyView
{
    /** @return \Iterator<int, TKey> */
    public function getIterator(): \Iterator
    {
        /** @var \Iterator<int, TKey> */
        return $this->dictionary instanceof Dictionary ? $this->dictionary->iterate(true) : parent::getIterator();
    }
}
