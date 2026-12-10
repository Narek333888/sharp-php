<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;

/**
 * System.Tuple<T1, T2>: an immutable tuple that is a class. C# code of today uses (1, "a").
 *
 * @template T1
 * @template T2
 * @template T3
 * @template T4
 * @template T5
 * @template T6
 * @template T7
 */
final class Tuple
{
    /** @sharp-var T1 */
    public mixed $Item1 {
        get => $this->items[0] ?? null;
    }

    /** @sharp-var T2 */
    public mixed $Item2 {
        get => $this->items[1] ?? null;
    }

    /** @sharp-var T3 */
    public mixed $Item3 {
        get => $this->items[2] ?? null;
    }

    /** @sharp-var T4 */
    public mixed $Item4 {
        get => $this->items[3] ?? null;
    }

    /** @sharp-var T5 */
    public mixed $Item5 {
        get => $this->items[4] ?? null;
    }

    /** @sharp-var T6 */
    public mixed $Item6 {
        get => $this->items[5] ?? null;
    }

    /** @sharp-var T7 */
    public mixed $Item7 {
        get => $this->items[6] ?? null;
    }

    /** @var list<mixed> */
    private readonly array $items;

    /**
     * @sharp-param T1 $item1
     * @sharp-param T2 $item2
     * @sharp-param T3 $item3
     * @sharp-param T4 $item4
     * @sharp-param T5 $item5
     * @sharp-param T6 $item6
     * @sharp-param T7 $item7
     */
    public function __construct(mixed $item1, mixed $item2 = null, mixed $item3 = null, mixed $item4 = null, mixed $item5 = null, mixed $item6 = null, mixed $item7 = null)
    {
        $this->items = array_slice([$item1, $item2, $item3, $item4, $item5, $item6, $item7], 0, func_num_args());
    }

    /**
     * Tuple.Create(1, "a")
     *
     * @sharp-template T1
     * @sharp-template T2
     * @sharp-template T3
     * @sharp-template T4
     * @sharp-template T5
     * @sharp-template T6
     * @sharp-template T7
     * @sharp-param T1 $item1
     * @sharp-param T2 $item2
     * @sharp-param T3 $item3
     * @sharp-param T4 $item4
     * @sharp-param T5 $item5
     * @sharp-param T6 $item6
     * @sharp-param T7 $item7
     * @return self<mixed, mixed, mixed, mixed, mixed, mixed, mixed>
     * @sharp-return Tuple<T1, T2, T3, T4, T5, T6, T7>
     */
    public static function create(mixed $item1, mixed $item2 = null, mixed $item3 = null, mixed $item4 = null, mixed $item5 = null, mixed $item6 = null, mixed $item7 = null): self
    {
        return new self(...array_slice([$item1, $item2, $item3, $item4, $item5, $item6, $item7], 0, func_num_args()));
    }

    /**
     * The elements, for JsonSerializer (Item1 to Item7 are always there).
     *
     * @sharp-hidden
     *
     * @internal
     *
     * @return list<mixed>
     */
    public function items(): array
    {
        return $this->items;
    }

    /** "(1, a)" */
    public function toString(): string
    {
        return '(' . implode(', ', array_map(Op::str(...), $this->items)) . ')';
    }

    /** Whether the other has equal elements. */
    public function equals(mixed $value): bool
    {
        if (!$value instanceof self || count($value->items) !== count($this->items)) {
            return false;
        }
        foreach ($this->items as $i => $item) {
            if (!Op::equals($item, $value->items[$i])) {
                return false;
            }
        }

        return true;
    }

    /** A hash code: tuples with equal elements have equal ones. */
    public function getHashCode(): int
    {
        return HashCode::combine(...$this->items);
    }
}
