<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Dyn;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Linq\Enumerable;
use SharpPhp\Runtime\System\NotSupportedException;

/**
 * The members of ICollection<T> and IList<T> for a value of those types: a List, HashSet or Dictionary
 * (their own methods), an array (fixed size, as a C# array behind an IList: Add and Remove throw
 * NotSupportedException) or a PHP collection.
 *
 *   ICollection<Order> orders = new List<Order>();   orders.Add(order)  =>  CollectionMethods::Add($orders, $order)
 *
 * @internal
 */
final class CollectionMethods
{
    /**
     * @template T
     * @param iterable<T> $collection
     * @param T $item
     */
    public static function add(iterable $collection, mixed $item): void
    {
        if ($collection instanceof IDictionary && $item instanceof KeyValuePair) {
            $collection->add($item->Key, $item->Value);

            return;
        }
        self::call($collection, 'add', $item);
    }

    /**
     * @template T
     * @param iterable<T> $collection
     * @param T $item
     */
    public static function remove(iterable $collection, mixed $item): bool
    {
        if ($collection instanceof IDictionary && $item instanceof KeyValuePair) {
            return self::contains($collection, $item) && $collection->remove($item->Key);
        }

        return (bool) self::call($collection, 'remove', $item);
    }

    /**
     * @template T
     * @param iterable<T> $collection
     */
    public static function clear(iterable $collection): void
    {
        if (is_array($collection) || $collection instanceof Array_) {
            throw new NotSupportedException('Collection is read-only.');
        }
        self::call($collection, 'clear');
    }

    /**
     * @template T
     * @param iterable<T> $collection
     * @param T $item
     */
    public static function contains(iterable $collection, mixed $item): bool
    {
        if (($collection instanceof IDictionary || $collection instanceof IReadOnlyDictionary) && $item instanceof KeyValuePair) {
            return $collection->tryGetValue($item->Key, $value) && Op::equals($value, $item->Value);
        }
        if (self::has($collection, 'contains')) {
            return (bool) $collection->contains($item); // @phpstan-ignore method.notFound (has() looked)
        }
        foreach ($collection as $element) {
            if (Op::equals($element, $item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @template T
     * @param iterable<T> $collection
     * @param Array_<T>|null $array
     * @sharp-overload fn(iterable<T> $collection, T[] $array, int $arrayIndex)
     */
    public static function copyTo(iterable $collection, ?Array_ $array, int $arrayIndex): void
    {
        if (self::has($collection, 'copyTo')) {
            $collection->copyTo($array, $arrayIndex); // @phpstan-ignore method.notFound (has() looked)

            return;
        }
        Bounds::copyTo(Enumerable::toArray($collection), $array, $arrayIndex);
    }

    /**
     * collection.IsReadOnly
     *
     * @internal
     * @param iterable<mixed> $collection
     */
    public static function isReadOnly(iterable $collection): bool
    {
        if (is_array($collection) || $collection instanceof Array_) {
            return true;
        }

        return property_exists($collection, 'IsReadOnly') && (bool) Dyn::get($collection, 'IsReadOnly');
    }

    /**
     * list[index]
     *
     * @internal
     * @template T
     * @param iterable<T> $list
     * @return T
     */
    public static function get(iterable $list, int $index): mixed
    {
        if (is_array($list) || $list instanceof Array_) {
            $items = is_array($list) ? array_values($list) : $list->items;
            Bounds::index($index, count($items));

            return $items[$index];
        }

        return $list instanceof \ArrayAccess ? $list[$index] : Enumerable::elementAt($list, $index);
    }

    /**
     * list[index] = item
     *
     * @internal
     * @template T
     * @param iterable<T> $list
     * @param T $item
     */
    public static function set(iterable $list, int $index, mixed $item): void
    {
        if (!$list instanceof \ArrayAccess) {
            throw new NotSupportedException();
        }
        $list[$index] = $item;
    }

    /**
     * @template T
     * @param iterable<T> $list
     * @param T $item
     */
    public static function indexOf(iterable $list, mixed $item): int
    {
        if (self::has($list, 'indexOf')) {
            $index = $list->indexOf($item); // @phpstan-ignore method.notFound (has() looked)

            return is_int($index) ? $index : -1;
        }
        $i = 0;
        foreach ($list as $element) {
            if (Op::equals($element, $item)) {
                return $i;
            }
            $i++;
        }

        return -1;
    }

    /**
     * @template T
     * @param iterable<T> $list
     * @param T $item
     */
    public static function insert(iterable $list, int $index, mixed $item): void
    {
        self::call($list, 'insert', $index, $item);
    }

    /**
     * @template T
     * @param iterable<T> $list
     */
    public static function removeAt(iterable $list, int $index): void
    {
        self::call($list, 'removeAt', $index);
    }

    /**
     * Calls the collection's $method; an array has a fixed size, other collections are read-only.
     *
     * @param iterable<mixed> $collection
     */
    private static function call(iterable $collection, string $method, mixed ...$args): mixed
    {
        // (What changes an immutable collection gives another one: not what an ICollection<T> asks for.)
        $runtime = is_object($collection) && str_starts_with($collection::class, 'SharpPhp\\Runtime\\');
        if (self::has($collection, $method) && !($runtime && self::isReadOnly($collection) && !$collection instanceof SortedListView)) {
            return $collection->{$method}(...$args);
        }

        throw new NotSupportedException(match (true) {
            is_array($collection), $collection instanceof Array_ => 'Collection was of a fixed size.',
            $collection instanceof KeyView => 'Mutating a key collection derived from a dictionary is not allowed.',
            $collection instanceof ValueView => 'Mutating a value collection derived from a dictionary is not allowed.',
            preg_match('/Collections.(?:Immutable|Frozen)/', $collection::class) === 1 => null,
            default => 'Collection is read-only.',
        });
    }

    /**
     * Whether the collection has the method itself (arrays do not).
     *
     * @param iterable<mixed> $collection
     * @phpstan-assert-if-true object $collection
     */
    private static function has(iterable $collection, string $method): bool
    {
        return is_object($collection) && !$collection instanceof Array_ && method_exists($collection, $method);
    }
}
