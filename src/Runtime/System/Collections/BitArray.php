<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\InvalidOperationException;

/**
 * System.Collections.BitArray: an array of bits.
 *
 * @sharp-element bool
 * @sharp-nongeneric ICollection
 *
 * @implements \ArrayAccess<int, bool>
 * @implements \IteratorAggregate<int, bool>
 */
final class BitArray implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable, \SharpPhp\Runtime\System\ICloneable
{
    /** @use CollectionMembers<bool> */
    use CollectionMembers;

    /** @var list<bool> */
    private array $bits = [];

    private int $version = 0;

    /** The number of bits. */
    public int $Count {
        get => count($this->bits);
    }

    /** The number of bits; new ones are false. */
    public int $Length {
        get => count($this->bits);
        set {
            Bounds::zeroOrMore($value, 'value');
            $this->bits = array_slice(array_pad($this->bits, $value, false), 0, $value);
            $this->version++;
        }
    }

    public bool $IsReadOnly {
        get => false;
    }

    public bool $IsSynchronized {
        get => false;
    }

    /**
     * @param Array_<mixed>|self|int|null $length a number of bits; or bools, bytes or ints that give them
     * @sharp-overload fn(int $length)
     * @sharp-overload fn(int $length, bool $defaultValue)
     * @sharp-overload fn(bool[] $values)
     * @sharp-overload fn(byte[] $bytes)
     * @sharp-overload fn(int[] $values)
     * @sharp-overload fn(BitArray $bits)
     */
    public function __construct(Array_|self|int|null $length, bool $defaultValue = false)
    {
        if (is_int($length)) {
            Bounds::zeroOrMore($length, 'length');
            $this->bits = array_fill(0, $length, $defaultValue);
        } elseif ($length instanceof self) {
            $this->bits = $length->bits;
        } else {
            $size = $length?->of === 'byte' ? 8 : 32;
            foreach ($length->items ?? throw new ArgumentNullException('values') as $value) {
                if (is_int($value)) {
                    for ($i = 0; $i < $size; $i++) {
                        $this->bits[] = (($value >> $i) & 1) === 1;
                    }
                } else {
                    $this->bits[] = (bool) $value;
                }
            }
        }
    }

    /** The bit at an index. */
    public function get(int $index): bool
    {
        return $this->bits[$this->checked($index)];
    }

    /** Sets the bit at an index. */
    public function set(int $index, bool $value): void
    {
        $this->bits[$this->checked($index)] = $value; // @phpstan-ignore assign.propertyType
        $this->version++;
    }

    /** Sets every bit. */
    public function setAll(bool $value): void
    {
        $this->bits = array_fill(0, count($this->bits), $value);
        $this->version++;
    }

    /** Whether every bit is set. */
    public function hasAllSet(): bool
    {
        return !in_array(false, $this->bits, true);
    }

    /** Whether any bit is set. */
    public function hasAnySet(): bool
    {
        return in_array(true, $this->bits, true);
    }

    /** Keeps the bits that the other has too; returns this array. */
    public function and(?self $value): self
    {
        return $this->combine($value, static fn(bool $a, bool $b): bool => $a && $b);
    }

    /** Sets the bits that the other has; returns this array. */
    public function or(?self $value): self
    {
        return $this->combine($value, static fn(bool $a, bool $b): bool => $a || $b);
    }

    /** Sets the bits that only one of the two has; returns this array. */
    public function xor(?self $value): self
    {
        return $this->combine($value, static fn(bool $a, bool $b): bool => $a !== $b);
    }

    /** Inverts every bit; returns this array. */
    public function not(): self
    {
        return $this->combine($this, static fn(bool $a): bool => !$a);
    }

    /** Moves the bits to higher indexes, false ones following; returns this array. */
    public function leftShift(int $count): self
    {
        Bounds::zeroOrMore($count, 'count');
        $this->bits = array_slice([...array_fill(0, min($count, count($this->bits)), false), ...$this->bits], 0, count($this->bits));
        $this->version++;

        return $this;
    }

    /** Moves the bits to lower indexes, false ones following; returns this array. */
    public function rightShift(int $count): self
    {
        Bounds::zeroOrMore($count, 'count');
        $this->bits = array_pad(array_slice($this->bits, $count), count($this->bits), false);
        $this->version++;

        return $this;
    }

    /** @param \Closure(bool, bool): bool $operation */
    private function combine(?self $other, \Closure $operation): self
    {
        $other ??= throw new ArgumentNullException('value');
        if (count($other->bits) !== count($this->bits)) {
            throw new ArgumentException('Array lengths must be the same.');
        }
        $this->bits = array_map($operation, $this->bits, $other->bits);
        $this->version++;

        return $this;
    }

    private function checked(int $index): int
    {
        if ($index < 0 || $index >= count($this->bits)) {
            throw new ArgumentOutOfRangeException('index', $index, 'Index was out of range. Must be non-negative and less than the size of the collection.');
        }

        return $index;
    }

    /**
     * Copies the bits into an array of bools, bytes or ints, at an index of it.
     *
     * @param Array_<mixed>|null $array
     * @sharp-overload fn(mixed[] $array, int $index)
     */
    public function copyTo(?Array_ $array, int $index): void
    {
        $array ??= throw new ArgumentNullException('array');
        $size = ['byte' => 8, 'int' => 32][$array->of] ?? 1;
        $values = $this->bits;
        if ($size > 1) {
            $values = [];
            foreach (array_chunk($this->bits, $size) as $chunk) {
                $value = 0;
                foreach ($chunk as $i => $bit) {
                    $value |= ($bit ? 1 : 0) << $i;
                }
                $values[] = $value > 0x7FFFFFFF ? $value - 0x100000000 : $value;
            }
        }
        Bounds::copyTo($values, $array, $index, 'index');
    }

    /** A new array of the same bits. */
    public function clone(): mixed
    {
        return new self($this);
    }

    /** @return \Iterator<int, bool> */
    public function getIterator(): \Iterator
    {
        $version = $this->version;
        foreach ($this->bits as $bit) {
            yield $bit;
            if ($version !== $this->version) {
                throw new InvalidOperationException('Collection was modified; enumeration operation may not execute.');
            }
        }
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->bits[$offset]);
    }

    /** @param int $offset */
    public function offsetGet(mixed $offset): bool
    {
        return $this->get($offset);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->set($offset ?? -1, (bool) $value);
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \SharpPhp\Runtime\System\NotSupportedException();
    }

    /** The type name System.Collections.BitArray. */
    public function toString(): string
    {
        return 'System.Collections.BitArray';
    }
}
