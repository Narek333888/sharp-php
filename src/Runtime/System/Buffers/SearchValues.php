<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Buffers;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Memory;
use SharpPhp\Runtime\System\ReadOnlyMemory;
use SharpPhp\Runtime\System\ReadOnlySpan;
use SharpPhp\Runtime\System\Span;
use SharpPhp\Runtime\System\StringComparison;

/**
 * System.Buffers.SearchValues and SearchValues<T>: a set of values to search for, made once with
 * SearchValues.Create("aeiou") and passed to span.IndexOfAny(values), ContainsAny, ReplaceAny...
 *
 * @template T
 */
final class SearchValues
{
    /** @param list<mixed> $values */
    private function __construct(private readonly array $values, private readonly ?StringComparison $comparison = null)
    {
    }

    /**
     * SearchValues.Create("abc"), SearchValues.Create(new[] { 1, 2 }), SearchValues.Create(["cat", "dog"],
     * StringComparison.OrdinalIgnoreCase).
     *
     * @sharp-template TItem
     * @sharp-param ReadOnlySpan<TItem> $values
     * @return self<mixed>
     * @sharp-return SearchValues<TItem>
     */
    public static function create(mixed $values, ?StringComparison $comparisonType = null): self
    {
        $list = match (true) {
            is_string($values) => mb_str_split($values),
            $values instanceof Array_ => array_values($values->items),
            $values instanceof Span, $values instanceof ReadOnlySpan => array_values($values->toArray()->items),
            $values instanceof Memory, $values instanceof ReadOnlyMemory => array_values($values->toArray()->items),
            default => [$values],
        };

        return new self($list, $comparisonType);
    }

    /** Whether $value is one of the values. */
    public function contains(mixed $value): bool
    {
        foreach ($this->values as $item) {
            if ($this->comparison === StringComparison::OrdinalIgnoreCase ? strcasecmp(Op::str($item), Op::str($value)) === 0 : Op::equals($item, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The values.
     *
     * @internal
     * @return list<mixed>
     */
    public function values(): array
    {
        return $this->values;
    }

    public function toString(): string
    {
        return 'System.Buffers.SearchValues`1';
    }
}
