<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic\SortedDictionary;

use SharpPhp\Runtime\System\Collections\Generic\KeyView;

/**
 * SortedDictionary<TKey, TValue>.KeyCollection: the keys of a dictionary; they follow its changes.
 *
 * @template TKey
 * @template TValue
 * @sharp-element TKey
 *
 * @extends KeyView<TKey>
 */
final class KeyCollection extends KeyView
{
}
