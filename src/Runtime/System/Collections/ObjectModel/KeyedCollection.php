<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\ObjectModel;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Collections\Generic\Dictionary;
use SharpPhp\Runtime\System\Collections\Generic\EqualityComparer;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;
use SharpPhp\Runtime\System\Collections\Generic\KeyNotFoundException;

/**
 * System.Collections.ObjectModel.KeyedCollection<TKey, TItem>: a list whose elements have keys of their own, by which
 * they are found. A class derived from it says which, in GetKeyForItem.
 *
 * @template TKey
 * @template TItem
 * @sharp-element TItem
 * @sharp-inheritable
 *
 * @extends Collection<TItem>
 */
abstract class KeyedCollection extends Collection
{
    /** @var Dictionary<TKey, TItem> */
    private readonly Dictionary $byKey;

    /**
     * The elements by their keys.
     *
     * @var Dictionary<TKey, TItem>
     */
    protected Dictionary $Dictionary {
        get => $this->byKey;
    }

    /**
     * What decides which keys are equal.
     *
     * @var IEqualityComparer<TKey>
     */
    public IEqualityComparer $Comparer {
        get => $this->byKey->Comparer;
    }

    /** @param IEqualityComparer<TKey>|null $comparer */
    public function __construct(?IEqualityComparer $comparer = null)
    {
        parent::__construct();
        $this->byKey = new Dictionary($comparer ?? EqualityComparer::getDefault());
    }

    /**
     * The key of an element.
     *
     * @param TItem $item
     * @return TKey
     */
    abstract protected function getKeyForItem(mixed $item): mixed;

    /**
     * Whether an element with the key (or the element) is there.
     *
     * @param TKey $key
     * @sharp-overload fn(TKey $key)
     * @sharp-overload fn(TItem $item)
     */
    public function contains(mixed $key): bool
    {
        return ($key !== null && $this->byKey->containsKey($key)) || parent::contains($key);
    }

    /**
     * Removes the element with the key (or the element); false when it is not there.
     *
     * @param TKey $key
     * @sharp-overload fn(TKey $key)
     * @sharp-overload fn(TItem $item)
     */
    public function remove(mixed $key): bool
    {
        return parent::remove($this->byKey->tryGetValue($key ?? throw new ArgumentNullException('key'), $item) ? $item : $key);
    }

    /**
     * Gives the element with the key; false when it is not there.
     *
     * @param TKey $key
     * @param-out TItem|null $item
     */
    public function tryGetValue(mixed $key, mixed &$item): bool
    {
        return $this->byKey->tryGetValue($key, $item);
    }

    /**
     * Files an element, whose key changes, under its new key.
     *
     * @param TItem $item
     * @param TKey $newKey
     */
    protected function changeItemKey(mixed $item, mixed $newKey): void
    {
        $this->byKey->remove($this->getKeyForItem($item));
        $this->addKey($newKey, $item);
    }

    /** @param TItem $item */
    protected function insertItem(int $index, mixed $item): void
    {
        $this->addKey($this->getKeyForItem($item), $item);
        parent::insertItem($index, $item);
    }

    /** @param TItem $item */
    protected function setItem(int $index, mixed $item): void
    {
        $this->byKey->remove($this->getKeyForItem(parent::offsetGet($index)));
        $this->addKey($this->getKeyForItem($item), $item);
        parent::setItem($index, $item);
    }

    protected function removeItem(int $index): void
    {
        $this->byKey->remove($this->getKeyForItem(parent::offsetGet($index)));
        parent::removeItem($index);
    }

    protected function clearItems(): void
    {
        $this->byKey->clear();
        parent::clearItems();
    }

    private function addKey(mixed $key, mixed $item): void
    {
        if (!$this->byKey->tryAdd($key, $item)) {
            throw new ArgumentException('An item with the same key has already been added. Key: ' . Op::str($key));
        }
    }

    /**
     * The element with the key; or, for an int that is no key, at an index.
     *
     * @param TKey $offset
     * @return TItem
     */
    public function offsetGet(mixed $offset): mixed
    {
        if ($this->byKey->tryGetValue($offset, $item)) {
            return $item;
        }

        return is_int($offset) ? parent::offsetGet($offset) : throw new KeyNotFoundException("The given key '" . Op::str($offset) . "' was not present in the dictionary.");
    }
}
