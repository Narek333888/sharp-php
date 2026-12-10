<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\ArrayCreationExpr;
use SharpPhp\Syntax\CollectionExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\SpreadExpr;

/**
 * Arrays and collection expressions: new T[n] and array initializers (also of several dimensions), C# arrays and
 * spans around PHP arrays, and collection expressions built as their target type.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsArrays
{
    /**
     * new T[n] and array initializers: a size gives `\array_fill(0, n, default)` (a size computed at run time is
     * checked by Op::arraySize(), a negative constant is SP0248); elements give a PHP list, converted to the element
     * type (or the target's), or for new[] to the best common type of the elements. SP0847 when a constant size and
     * the number of elements differ.
     */
    private function arrayCreation(ArrayCreationExpr $e, ?Type $expected): Emitted
    {
        if ($expected !== null && !$expected->isArray() && !$expected->isPhpArray()) {
            $expected = null;
        }
        $elementType = $e->elementType !== null ? $this->resolveType($e->elementType) : $expected?->element();
        $rank = $e->rank ?? $expected?->rank() ?? 1;

        $sizes = array_map(fn(Expr $size): Emitted => $this->convert($size, Type::int()), $e->sizes);
        foreach ($sizes as $i => $size) {
            if ($size->intValue !== null && $size->intValue < 0) {
                throw $this->error('SP0248', 'Cannot create an array with a negative size', $e->sizes[$i]);
            }
        }
        if ($e->elements === null) {
            if ($sizes === []) {
                throw $this->error('SP1586', 'Array creation must have array size or array initializer', $e);
            }
            $type = Type::multiArray($elementType ?? Type::mixed(), $rank);
            $default = $this->defaultValue($elementType);
            // Every element of an array of structs is a value of its own.
            $separate = $this->symbolForType($elementType ?? Type::mixed())?->isStruct === true && !str_contains($default->code, '::$');
            if ($rank > 1) {
                $spec = $this->arraySpec($elementType ?? Type::mixed());
                $code = $this->classRef(Type::ARRAY_CLASS) . '::multi([' . implode(', ', array_map(static fn(Emitted $s): string => $s->code, $sizes)) . '], '
                    . ($separate ? 'null' : $default->code) . ', ' . ($spec ?? 'null') . ($separate ? ", fn () => {$default->code}" : '') . ')';

                return Emitted::value($code, $type);
            }
            // .NET throws OverflowException for a negative size computed at run time.
            $count = $sizes[0]->intValue !== null ? $sizes[0]->code : $this->runtime('Op') . "::arraySize({$sizes[0]->code})";

            return $this->newArray($separate ? "\\array_map(fn () => {$default->code}, \\array_fill(0, $count, null))" : "\\array_fill(0, $count, {$default->code})", $elementType ?? Type::mixed());
        }
        // new string[2] { "a", "b", "c" }: C# requires as many elements as the size says.
        if ($rank > 1) {
            return $this->multiArrayInitializer($e, $elementType, $rank, $sizes);
        }
        if (isset($sizes[0]) && $sizes[0]->intValue !== null && $sizes[0]->intValue !== count($e->elements)) {
            throw $this->error('SP0847', "An array initializer of length '{$sizes[0]->intValue}' is expected", $this->braceOf($e));
        }
        [$elements, $type] = $this->arrayElements($e->elements, $elementType);

        return $this->newArray('[' . implode(', ', $elements) . ']', $type);
    }

    /**
     * The elements of an array initializer, converted to the array's element type or, without one, to their best
     * common type (new[] { 1, 2L }: long).
     *
     * @param list<Expr> $expressions
     * @return array{0: list<string>, 1: Type}
     */
    private function arrayElements(array $expressions, ?Type $elementType): array
    {
        $elements = [];
        if ($elementType === null && count($expressions) > 1) {
            $values = array_map(fn(Expr $element): Emitted => $this->expr($element), $expressions);
            $best = $this->bestCommonType(array_map(static fn(Emitted $v): Type => $v->type, $values));
            foreach ($values as $i => $value) {
                $elements[] = $best === null ? $this->copied($value)->code : $this->converted($value, $best, $expressions[$i])->code;
            }

            return [$elements, $best ?? $values[0]->type];
        }
        foreach ($expressions as $element) {
            $value = $elementType !== null ? $this->convert($element, $elementType) : $this->copied($this->expr($element));
            $elementType ??= $value->type;
            $elements[] = $value->code;
        }

        return [$elements, $elementType ?? Type::mixed()];
    }

    /** Where the "{" of an array's initializer is: new int[3] { ... } starts at "new", { ... } inside another at "{". */
    private function braceOf(ArrayCreationExpr $e): Node
    {
        if ($e->braceLine === 0) {
            return $e;
        }
        $brace = new \SharpPhp\Syntax\EmptyStmt();
        [$brace->line, $brace->column] = [$e->braceLine, $e->braceColumn];

        return $brace;
    }

    /**
     * { { 1, 2 }, { 3, 4 } } of an int[,]: its elements in one list, with the length of each dimension.
     *
     * @param list<Emitted> $sizes
     */
    private function multiArrayInitializer(ArrayCreationExpr $e, ?Type $elementType, int $rank, array $sizes): Emitted
    {
        // (The sizes given, else the first initializer of each dimension, say how long the others must be; C# reports
        // each that is not, at its "{".)
        $lengths = array_map(static fn(Emitted $size): ?int => $size->intValue, $sizes);
        $lengths = array_filter($lengths, static fn(?int $length): bool => $length !== null);
        $leaves = [];
        $collect = function (ArrayCreationExpr $level, int $depth) use (&$collect, &$lengths, &$leaves, $rank): void {
            $elements = $level->elements ?? [];
            $lengths[$depth] ??= count($elements);
            if ($lengths[$depth] !== count($elements)) {
                throw $this->error('SP0847', "An array initializer of length '{$lengths[$depth]}' is expected", $this->braceOf($level));
            }
            foreach ($elements as $element) {
                $nested = $element instanceof ArrayCreationExpr && $element->elementType === null && $element->sizes === [] && $element->isNested;
                if ($depth === $rank - 1) {
                    if ($nested) {
                        throw $this->error('SP0623', 'Array initializers can only be used in a variable or field initializer. Try using a new expression instead.', $element);
                    }
                    $leaves[] = $element;
                } elseif ($nested) {
                    $collect($element, $depth + 1);
                } else {
                    throw $this->error('SP0846', 'A nested array initializer is expected', $element);
                }
            }
        };
        $collect($e, 0);
        $lengths += array_fill(0, $rank, 0);
        ksort($lengths);
        foreach ($sizes as $i => $size) {
            if ($size->intValue !== null && $size->intValue !== $lengths[$i]) {
                throw $this->error('SP0847', "An array initializer of length '{$size->intValue}' is expected", $this->braceOf($e));
            }
        }
        [$elements, $type] = $this->arrayElements($leaves, $elementType);
        $spec = $this->arraySpec($type);

        return Emitted::value(
            'new ' . $this->classRef(Type::ARRAY_CLASS) . '([' . implode(', ', $elements) . '], ' . ($spec ?? 'null') . ', [' . implode(', ', $lengths) . '])',
            Type::multiArray($type, $rank),
        );
    }

    /** The second argument of new Array_(): the C# type of the elements. */
    private function arraySpec(Type $element): ?string
    {
        $spec = $element->elementSpec();

        return $spec !== null ? PhpLiteral::string($spec) : null;
    }

    /** A C# array around a PHP one. */
    private function newArray(string $items, Type $element): Emitted
    {
        $spec = $this->arraySpec($element);

        return new Emitted('new ' . $this->classRef(Type::ARRAY_CLASS) . "($items" . ($spec !== null ? ", $spec" : '') . ')', Type::array($element), items: $items);
    }

    /** The params array of a method from its variadic parameter's elements: Array_::params(). */
    private function paramsArray(string $elements, Type $element): string
    {
        $spec = $this->arraySpec($element);

        return $this->classRef(Type::ARRAY_CLASS) . "::params($elements" . ($spec !== null ? ", $spec" : '') . ')';
    }

    /** Span or ReadOnlySpan, of params Span<T> xs (C# 13); null for another type. */
    private function paramsSpan(Type $type): ?string
    {
        foreach (['Span', 'ReadOnlySpan'] as $class) {
            if ($type->isClass() && $type->class === Names::RUNTIME_NAMESPACE . '\\System\\' . $class && count($type->args) === 1) {
                return $class;
            }
        }

        return null;
    }

    /** A Span<T> (or ReadOnlySpan<T>) over an array, a string or another span. */
    private function spanOf(Emitted $value, string $class): Emitted
    {
        $element = $value->type->isString() ? Type::char() : $this->elementTypeOf($value->type);
        $fqn = Names::RUNTIME_NAMESPACE . '\\System\\' . $class;

        return Emitted::value($this->classRef($fqn) . "::of({$value->code})", Type::class($fqn, [$element]));
    }

    /** The PHP array in a C# array: $a->items. */
    private function itemsOf(Emitted $array): string
    {
        if (!$array->type->isArray()) {
            return $array->code;
        }

        return $array->items ?? $this->wrap($array, Prec::ATOM) . '->items';
    }

    /**
     * A collection expression `[1, 2, 3]`, built as its target type: a class (List<int>, HashSet<string>) is
     * `new List_([1, 2, 3], of: 'int')`, anything else (an array, no target) a PHP array. The elements take the
     * target's element type, or else the first element's type.
     */
    private function collectionExpr(CollectionExpr $e, ?Type $expected): Emitted
    {
        $symbol = $expected !== null ? $this->symbolForType($expected) : null;
        $elementType = $expected !== null ? $this->elementTypeOf($expected) : null;
        $elements = [];
        foreach ($e->elements as $element) {
            if ($element instanceof SpreadExpr) {
                $items = $this->expr($element->value);
                $this->requireEnumerable($items, $element->value);
                $type = $this->elementTypeOf($items->type);
                if ($elementType !== null && !$this->conversions->isImplicit($type, $elementType)) {
                    throw $this->startError('SP0029', "Cannot implicitly convert type '{$type->qualified()}' to '{$elementType->qualified()}'", $element->value);
                }
                $elementType ??= $type;
                $elements[] = '...' . match (true) {
                    $items->type->isString() => '\\mb_str_split(' . $items->code . ')',
                    $items->type->isArray() => $this->itemsOf($items),
                    default => $this->wrap($items, Prec::UNARY),
                };
                continue;
            }
            $value = $elementType !== null ? $this->convert($element, $elementType) : $this->copied($this->expr($element));
            $elementType ??= $value->type;
            $elements[] = $value->code;
        }
        $array = '[' . implode(', ', $elements) . ']';

        if ($symbol !== null && $expected->isClass()) {
            $of = $this->collectionElementSpec($expected, $symbol);
            $class = $this->classRef($symbol->fqn);
            if ($symbol->collectionBuilder !== null) {
                return Emitted::value("$class::{$symbol->collectionBuilder}($array)", $expected);
            }
            if (self::isRuntimeLibrary($symbol) && !self::isMadeOfElements($symbol) && $this->findMethod($symbol, 'Add') !== null) {
                return Emitted::value($this->runtime('Op') . "::collect(new $class(" . ($of !== null ? "of: $of" : '') . "), $array)", $expected);
            }

            return Emitted::value("new $class($array" . ($of !== null ? ", of: $of" : '') . ')', $expected);
        }
        // IList<int> and ICollection<int>: a List<int>, which can grow; the read-only ones, an array.
        if ($expected?->kind === 'iterable' && $expected->isCollection('ICollection')) {
            $list = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\Collections\\Generic\\List_');
            $type = Type::class((string) $list?->fqn, [$elementType]); // known, as $expected is
            $of = $list !== null ? $this->collectionElementSpec($type, $list) : null;

            return Emitted::value('new ' . $this->classRef((string) $type->class) . "($array" . ($of !== null ? ", of: $of" : '') . ')', $type);
        }

        if ($expected?->isArray() === true && $expected->rank() > 1) {
            throw $this->error('SP9174', "Cannot initialize type '{$expected->display()}' with a collection expression because the type is not constructible.", $e);
        }
        if ($expected !== null && ($expected->kind === 'iterable' || $expected->isPhpArray())) {
            return new Emitted($this->newArray($array, $elementType)->code, Type::array($elementType), items: $array);
        }

        return $this->newArray($array, $elementType ?? Type::mixed());
    }
}
