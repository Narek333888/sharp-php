<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

use SharpPhp\Runtime\Dyn;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMethods;

/**
 * The members of System.Collections' non-generic ICollection and IList for a value of those types: a List<T>, an
 * ArrayList, an array (fixed size) or a class of the program. Add gives the index of the new element, Remove nothing.
 *
 *   IList list = new List<int>();   list.Add(5)  =>  ListMethods::add($list, 5)
 *
 * @internal
 */
final class ListMethods
{
    /**
     * list.Add(value): the index of the new element.
     *
     * @param iterable<mixed> $list
     * @sharp-param IList $list
     */
    public static function add(iterable $list, mixed $value): int
    {
        if (self::isOwn($list) && method_exists($list, 'add')) {
            $index = $list->add($value);

            return is_int($index) ? $index : -1;
        }
        CollectionMethods::add($list, $value);

        return is_countable($list) ? \count($list) - 1 : -1;
    }

    /**
     * list.Remove(value)
     *
     * @param iterable<mixed> $list
     * @sharp-param IList $list
     */
    public static function remove(iterable $list, mixed $value): void
    {
        CollectionMethods::remove($list, $value);
    }

    /**
     * list.Clear()
     *
     * @param iterable<mixed> $list
     * @sharp-param IList $list
     */
    public static function clear(iterable $list): void
    {
        CollectionMethods::clear($list);
    }

    /**
     * list.Contains(value)
     *
     * @param iterable<mixed> $list
     * @sharp-param IList $list
     */
    public static function contains(iterable $list, mixed $value): bool
    {
        return CollectionMethods::contains($list, $value);
    }

    /**
     * list.IndexOf(value)
     *
     * @param iterable<mixed> $list
     * @sharp-param IList $list
     */
    public static function indexOf(iterable $list, mixed $value): int
    {
        return CollectionMethods::indexOf($list, $value);
    }

    /**
     * list.Insert(index, value)
     *
     * @param iterable<mixed> $list
     * @sharp-param IList $list
     */
    public static function insert(iterable $list, int $index, mixed $value): void
    {
        CollectionMethods::insert($list, $index, $value);
    }

    /**
     * list.RemoveAt(index)
     *
     * @param iterable<mixed> $list
     * @sharp-param IList $list
     */
    public static function removeAt(iterable $list, int $index): void
    {
        CollectionMethods::removeAt($list, $index);
    }

    /**
     * collection.CopyTo(array, index)
     *
     * @param iterable<mixed> $collection
     * @sharp-param ICollection $collection
     * @param Array_<mixed>|null $array
     */
    public static function copyTo(iterable $collection, ?Array_ $array, int $index): void
    {
        CollectionMethods::copyTo($collection, $array, $index);
    }

    /**
     * list.IsFixedSize: an array's size is fixed, a read-only collection's too.
     *
     * @param iterable<mixed> $list
     * @sharp-param IList $list
     */
    public static function isFixedSize(iterable $list): bool
    {
        if (is_array($list)) {
            return true;
        }

        return property_exists($list, 'IsFixedSize') ? (bool) Dyn::get($list, 'IsFixedSize') : CollectionMethods::isReadOnly($list);
    }

    /**
     * list.IsReadOnly: an array is not read-only (its elements can be set), as System.Array says.
     *
     * @param iterable<mixed> $list
     * @sharp-param IList $list
     */
    public static function isReadOnly(iterable $list): bool
    {
        if (self::isOwn($list) && property_exists($list, 'IsReadOnly')) {
            return (bool) Dyn::get($list, 'IsReadOnly');
        }

        return !is_array($list) && !$list instanceof Array_ && CollectionMethods::isReadOnly($list);
    }

    /**
     * collection.IsSynchronized
     *
     * @param iterable<mixed> $collection
     * @sharp-param ICollection $collection
     */
    public static function isSynchronized(iterable $collection): bool
    {
        return is_object($collection) && property_exists($collection, 'IsSynchronized') && (bool) Dyn::get($collection, 'IsSynchronized');
    }

    /**
     * collection.SyncRoot: the collection itself, unless it has another.
     *
     * @param iterable<mixed> $collection
     * @sharp-param ICollection $collection
     */
    public static function syncRoot(iterable $collection): mixed
    {
        return is_object($collection) && property_exists($collection, 'SyncRoot') ? Dyn::get($collection, 'SyncRoot') : $collection;
    }

    /**
     * Whether it is a class of the program, which has the members of IList itself.
     *
     * @param iterable<mixed> $list
     * @sharp-param IList $list
     * @phpstan-assert-if-true object $list
     */
    private static function isOwn(iterable $list): bool
    {
        return is_object($list) && !str_starts_with($list::class, 'SharpPhp\\Runtime\\');
    }
}
