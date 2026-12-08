<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\BaseExpr;
use SharpPhp\Syntax\ElementAccessExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\RangeExpr;
use SharpPhp\Syntax\UnaryExpr;

/**
 * Element access and indexers: elements of arrays (also of several dimensions), lists and strings, the indexers
 * of classes, indexes from the end (^1) and ranges (1..^1).
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsElementAccess
{
    /**
     * target[index]: a string's char (`s[i]` => `\mb_substr($s, $i, 1)`, read-only: SP0200), an array or list element
     * (`$a[$i]`), or a class's indexer through ArrayAccess, keyed by its offsetGet() parameter type. Writing ($write)
     * an array element checks the index first (Op::index()), as a C# array does not grow, and makes lambdas capture
     * the array by reference. SP0022 (several indexes), SP0021 (no indexer), SP0200 (read-only), SP0131 (?[] written).
     */
    private function elementAccess(ElementAccessExpr $e, bool $write = false): Emitted
    {
        if ($write && $e->nullConditional) {
            throw $this->error('SP0131', 'The left-hand side of an assignment must be a variable, property or indexer', $e);
        }
        if ($e->target instanceof BaseExpr && $this->class?->baseClass !== null && ($base = $this->symbols->find($this->class->baseClass)) !== null) {
            $inherited = $this->indexerAccess($e, Emitted::value('parent', Type::class($base->fqn, $this->class->supertypeArgs[strtolower($base->fqn)] ?? [])), $write);
            if ($inherited !== null) {
                return $inherited;
            }
        }
        $target = $this->expr($e->target);
        if ($this->hasObjectMembersOnly($target->type)) {
            throw $this->error('SP0021', "Cannot apply indexing with [] to an expression of type '{$target->type->withNullable(false)->display()}'", $e);
        }
        // System.Collections.IDictionary: object keys; a missing key reads null (a Dictionary<TKey, TValue> too).
        if ($target->type->kind === 'iterable' && $target->type->collectionInterface() === 'IDictionary') {
            if (count($e->indexes) !== 1) {
                throw $this->error('SP1501', "No overload for method 'this' takes " . count($e->indexes) . ' arguments', $e);
            }
            $key = $this->convert($e->indexes[0], Type::mixed()->withNullable());
            if ($write) {
                return Emitted::value($this->wrap($target, Prec::ATOM) . '[' . $key->code . ']', Type::mixed());
            }
            $helper = $this->runtime('System\\Collections\\DictionaryMethods');

            return $this->nullSafe($target, $e->nullConditional, static fn(string $c): string => "$helper::get($c, {$key->code})", Type::mixed());
        }
        if ($write && $target->type->isPhpArray()) {
            $this->captureWrittenArray($e);
        }
        if (count($e->indexes) === 1) {
            $part = $this->countedOrPartAccess($e, $target, $write);
            if ($part !== null) {
                return $part;
            }
        }
        $indexer = $this->indexerAccess($e, $target, $write);
        if ($indexer !== null) {
            return $indexer;
        }
        $t = $target->type;
        if ($t->isArray() && ($t->rank() > 1 || count($e->indexes) !== 1)) {
            if (count($e->indexes) !== $t->rank()) {
                throw $this->error('SP0022', 'Wrong number of indices inside []; expected ' . $t->rank(), $e);
            }

            return $this->arrayElement($e, $target, array_map(fn(Expr $i): Emitted => $this->convert($i, Type::int()), $e->indexes), $write);
        }
        if (count($e->indexes) !== 1) {
            throw $this->error('SP0022', 'Wrong number of indices inside []; expected 1', $e);
        }
        $symbol = $this->symbolForType($t);
        $offsetGet = $symbol !== null ? $this->findMethod($symbol, 'offsetGet') : null;
        $keyType = $offsetGet !== null && isset($offsetGet->params[0])
            ? $offsetGet->params[0]->type->substitute($this->symbols->typeArguments($offsetGet->owner, $t))
            : Type::int();
        if ($symbol !== null && $offsetGet === null && self::isRuntimeLibrary($symbol) && !$this->symbols->isSubtypeOf($symbol->fqn, \ArrayAccess::class)) {
            throw $this->error('SP0021', "Cannot apply indexing with [] to an expression of type '{$t->display()}'", $e);
        }
        $ending = $e->indexes[0];
        if ($ending instanceof RangeExpr) {
            return $this->rangeAccess($e, $ending, $target, $write);
        }
        if ($ending instanceof UnaryExpr && $ending->operator === '^') {
            // a[^1]: counted from the end.
            $from = $this->convert($ending->operand, Type::int());
            if (!$t->isString() && $t->kind !== 'array' && !$this->isList($t)) {
                throw $this->startError('SP1503', "Argument 1: cannot convert from 'System.Index' to '{$keyType->qualified()}'", $ending);
            }
            if (!$target->isRepeatablePath()) {
                if ($write) {
                    throw $this->error('SP1010', 'An element counted from the end (^1) can be assigned only in a variable, field or property', $e);
                }

                return Emitted::value($this->runtime('Op') . "::fromEnd({$target->code}, {$from->code})", $t->isString() ? Type::char() : $this->elementTypeOf($t));
            }
            $length = ($t->isString() ? '\\mb_strlen(' : '\\count(') . ($t->isArray() ? $this->itemsOf($target) : $target->code) . ')';
            $index = Emitted::value("$length - " . $this->wrap($from, Prec::ADD + 1), Type::int(), Prec::ADD);
        } else {
            $index = $symbol !== null && self::isRuntimeLibrary($symbol) ? $this->convert($ending, $keyType, 1, true) : $this->expr($ending, $keyType);
            // a[i + 1]: an index that overflowed is outside the array wrapped or not, so it is not wrapped.
            if ($index->lazy !== null && $index->lazy[2] === null && ($t->isString() || $t->kind === 'array')) {
                $index = $index->lazy[0];
            }
        }

        return $this->elementAt($e, $target, $index, $symbol, $offsetGet, $keyType, $write);
    }

    /**
     * target[index] of one index that is not a plain position: an Index (x[^1] of what has a length and no indexer
     * that takes one), a range (a[1..^1], also held in a variable), where the target has no indexer that takes a
     * Range. Null for the others.
     */
    private function countedOrPartAccess(ElementAccessExpr $e, Emitted $target, bool $write): ?Emitted
    {
        $counted = $this->countedIndex($e, $target);
        if ($counted !== null) {
            return $this->elementAccess($counted, $write);
        }
        $takesRange = array_filter($target->type->isClass() ? $this->indexersOf($this->symbolForType($target->type)) : [], static fn(array $i): bool => $i['member']->params[0]->type->class === Names::RUNTIME_NAMESPACE . '\\System\\Range') !== [];
        if ($e->indexes[0] instanceof RangeExpr && !$takesRange && !($target->type->isArray() && $target->type->rank() > 1)) {
            return $this->rangeAccess($e, $e->indexes[0], $target, $write);
        }
        if (!$write && !$takesRange && $this->mayBeRange($e->indexes[0])) {
            return $this->partOf($e, $target, $this->expr($e->indexes[0]));
        }

        return null;
    }

    /**
     * The element at an index already emitted: a string's char (read-only), an array's or a list's element (an
     * IReadOnlyList's read-only), or what a class's offsetGet() gives; SP0021 for a value that has no elements,
     * SP0200 for a read-only one written, SP8331 for a ReadOnlySpan's.
     */
    private function elementAt(ElementAccessExpr $e, Emitted $target, Emitted $index, ?TypeSymbol $symbol, ?MemberSymbol $offsetGet, Type $keyType, bool $write): Emitted
    {
        $t = $target->type;
        $this->elementReceiver = $t;
        // (A list's PHP offsetGet() takes any key; its C# indexer an int.)
        $this->elementIndexer = $t->display() . '.this[' . ($this->isList($t) ? 'int' : $keyType->display()) . ']';
        if ($write && $symbol !== null && $this->findMethod($symbol, 'offsetSet')?->isGetOnly === true) {
            throw $this->error('SP0200', "Property or indexer '{$t->display()}.this[{$keyType->display()}]' cannot be assigned to -- it is read only", $e);
        }

        if ($t->isString()) {
            if ($write) {
                throw $this->error('SP0200', "Property or indexer 'string.this[int]' cannot be assigned to -- it is read only", $e);
            }

            return $this->nullSafe($target, $e->nullConditional, fn(string $c): string => $this->runtime('System\\String_') . "::at($c, {$index->code})", Type::char());
        }
        if ($t->isNumeric() || $t->isBool() || $t->isChar() || $t->kind === 'closure') {
            throw $this->error('SP0021', "Cannot apply indexing with [] to an expression of type '{$t->display()}'", $e);
        }

        if ($t->kind === 'iterable') {
            // Only the lists have an indexer; IReadOnlyList's is read-only.
            if (!$t->isCollection('IList') && !$t->isCollection('IReadOnlyList')) {
                throw $this->error('SP0021', "Cannot apply indexing with [] to an expression of type '{$t->display()}'", $e);
            }
            if ($write && !$t->isCollection('IList')) {
                throw $this->error('SP0200', "Property or indexer '{$t->display()}.this[int]' cannot be assigned to -- it is read only", $e);
            }
        }

        if ($t->isArray()) {
            return $this->arrayElement($e, $target, [$index], $write);
        }
        if ($write && $t->isClass() && $t->class === Names::RUNTIME_NAMESPACE . '\\System\\ReadOnlySpan') {
            throw $this->error('SP8331', "Cannot assign to property 'this' or use it as the right hand side of a ref assignment because it is a readonly variable", $e);
        }
        $type = match (true) {
            $t->kind === 'array', $t->kind === 'iterable' => $t->element(),
            $offsetGet !== null => $offsetGet->type->substitute($this->symbols->typeArguments($offsetGet->owner, $t)),
            default => Type::mixed(),
        };

        return $this->nullSafe(
            $target,
            $e->nullConditional,
            fn(string $c): string => ($c === $target->code ? $this->wrap($target, Prec::ATOM) : $c) . '[' . $index->code . ']',
            $type,
        );
    }

    /**
     * Whether an index that is a variable, a member or a call holds a System.Range (a[range] takes a part of a), as
     * its type tells: it is emitted on trial.
     */
    private function mayBeRange(Expr $index): bool
    {
        $simple = $index instanceof NameExpr || $index instanceof MemberAccessExpr || $index instanceof InvocationExpr;

        return $simple && $this->trial(fn(): Emitted => $this->expr($index))->type->class === Names::RUNTIME_NAMESPACE . '\\System\\Range';
    }

    /**
     * Writing an element of a local array (names[0] = x, grid[i][j]++, out counts[i]) changes the
     * variable itself, as PHP arrays are values. A lambda that does it captures the variable by
     * reference, like one that assigns it; otherwise it would change its own copy, while a C# array
     * is one object that the lambda and the method share.
     */
    private function captureWrittenArray(ElementAccessExpr $e): void
    {
        $root = $e->target;
        while ($root instanceof ElementAccessExpr) {
            $root = $root->target;
        }
        if (!$root instanceof NameExpr) {
            return; // an element of a property or of a call result: an object holds it, nothing to capture
        }
        $local = $this->scope->lookup($root->name);
        if ($local === null || $local[0]->kind !== 'array') {
            return; // collections (List<T>, Dictionary) are objects, shared by the lambda already
        }
        foreach ($local[1] as $lambda) {
            $lambda->capture($root->name, true);
        }
    }

    private function isList(Type $type): bool
    {
        return ($type->kind === 'class' && strcasecmp((string) $type->class, Names::RUNTIME_NAMESPACE . '\\System\\Collections\\Generic\\List_') === 0)
            || ($type->kind === 'iterable' && $type->isCollection('IList'));
    }

    /**
     * An element of a C# array: $a->items[$i], grid[x, y] as $grid->items[$grid->at($x, $y)]. A C# array has a fixed
     * length, so writing outside it throws IndexOutOfRangeException, while PHP would add the element (a read outside
     * it already throws, through the error handler): the index is checked, $a->items[Op::index($a->items, $i)] = ...
     *
     * @param list<Emitted> $indexes
     */
    private function arrayElement(ElementAccessExpr $e, Emitted $target, array $indexes, bool $write): Emitted
    {
        $this->elementReceiver = $target->type;
        $this->elementIndexer = null;
        $type = $target->type->element();
        $multi = $target->type->rank() > 1;
        $codes = implode(', ', array_map(static fn(Emitted $i): string => $i->code, $indexes));
        if ($e->nullConditional) {
            return $this->nullSafe($target, true, fn(string $c): string => $multi ? "{$c}->items[{$c}->at($codes)]" : "{$c}->items[$codes]", $type);
        }
        if (!$multi && (!$write || isset($this->safeIndexes[$target->code . "[$codes]"]))) {
            return Emitted::value($this->itemsOf($target) . "[$codes]", $type);
        }
        $array = $this->wrap($target, Prec::ATOM);
        $again = $array;
        if (!$target->isRepeatablePath()) {
            $again = $this->temp($e);
            // (PHP writes through a call's result, not through an assignment's.)
            $array = $this->runtime('Op') . "::first($again = {$target->code})";
        }

        // object[] o = new string[1]; o[0] = 5: an ArrayTypeMismatchException, as an array of a reference type may be
        // one of a more derived type.
        $symbol = $type->isClass() ? $this->symbolForType($type) : null;
        $covariant = !$multi && ($type->kind === 'mixed' || ($symbol !== null && !$symbol->isSealed && !$symbol->isStruct && !$symbol->isEnum() && !$type->isTuple()));
        if ($covariant) {
            return new Emitted("{$array}->items[" . $this->runtime('Op') . "::index({$again}->items, $codes)]", $type, setter: "{$array}->store($codes, ");
        }

        return Emitted::value($multi ? "{$array}->items[{$again}->at($codes)]" : "{$array}->items[" . $this->runtime('Op') . "::index({$again}->items, $codes)]", $type);
    }

    /** grid[x, y] of a type with indexers: getItem($x, $y), and setItem($x, $y, value) for what is assigned. */
    private function indexerAccess(ElementAccessExpr $e, Emitted $target, bool $write): ?Emitted
    {
        $symbol = $this->symbolForType($target->type);
        $indexers = $this->indexersOf($symbol);
        if ($symbol === null || $indexers === []) {
            return null;
        }
        $args = array_map(static fn(Expr $index): Argument => (new Argument(null, null, $index))->at($index), $e->indexes);
        if (count($args) === 1 && $this->findMethod($symbol, 'offsetGet') !== null) {
            // class Names : List<string> with this[int, string] of its own: names[0] is the list's.
            $index = $this->trial(fn(): ?Emitted => $this->argumentValue($args[0]));
            if ($index !== null && array_filter($indexers, fn(array $i): bool => isset($i['member']->params[0]) && $this->conversions->isImplicit($index->type, $i['member']->params[0]->type)) === []) {
                return null;
            }
        }
        $member = count($indexers) > 1
            ? $this->bestOverload(array_column($indexers, 'member'), $args, 0, $symbol->substitutionFor($target->type), 'this', $e)
            : $indexers[0]['member'];
        $chosen = $indexers[(int) array_search($member, array_column($indexers, 'member'), true)];
        $subst = [];
        foreach ($this->symbols->supertypeArgs($symbol, $target->type->args, $member->owner->fqn) ?? [] as $i => $argument) {
            $subst[$member->owner->typeParams[$i] ?? ''] = $argument;
        }
        $shown = $member->owner->displayName() . '.this[' . ParameterSymbol::describeTypes($member->params) . ']';
        $this->checkArguments($args, $member->params, 'this', $shown, $e);
        [$code, $values] = $this->arguments($args, $member->params, $subst);
        $type = $member->type->substitute($subst);
        $this->elementReceiver = $target->type;
        $this->elementIndexer = $target->type->display() . '.this[' . ParameterSymbol::describeTypes($member->params, $subst) . ']';
        $receiver = $target->code === 'parent' ? 'parent' : $this->wrap($target, Prec::ATOM);
        $arrow = $target->code === 'parent' ? '::' : '->';
        if (!$write) {
            $get = $chosen['get'] ?? throw $this->error('SP0154', "The property or indexer '$shown' cannot be used in this context because it lacks the get accessor", $e);
            $this->requireAccessor($get, $chosen['set'], $shown, 'get', $e);

            return $this->nullSafe($target, $e->nullConditional, fn(string $c): string => ($c === $target->code ? $receiver : $c) . $arrow . $get->emittedName() . "($code)", $type);
        }
        $set = $chosen['set'] ?? throw $this->error('SP0200', "Property or indexer '$shown' cannot be assigned to -- it is read only", $e);
        $this->requireAccessor($set, $chosen['get'], $shown, 'set', $e);
        $read = $receiver;
        $readCode = $code;
        if ($this->compoundPlace) {
            // grid[F()] += 1: the setter's call comes first and evaluates the receiver and the indexes, once.
            if ($receiver !== 'parent' && !$target->isSimple()) {
                $read = $this->temp($e);
                $receiver = "($read = {$target->code})";
            }
            $once = [];
            $again = [];
            foreach ($values as $value) {
                $simple = $value->isSimple() || is_numeric($value->code) || preg_match('/^\'[^\'\\\\]*\'$/', $value->code) === 1;
                $temp = $simple ? $value->code : $this->temp($e);
                $once[] = $simple ? $value->code : "$temp = {$value->code}";
                $again[] = $temp;
            }
            $code = implode(', ', $once);
            $readCode = implode(', ', $again);
        }

        return new Emitted(
            $read . $arrow . ($chosen['get']?->emittedName() ?? 'getItem') . "($readCode)",
            $type,
            member: $set,
            setter: $receiver . $arrow . $set->emittedName() . "($code, ",
        );
    }

    /**
     * The indexers a type of the project declares (or inherits), as overloads: the getter and the setter of each.
     *
     * @return list<array{member: MemberSymbol, get: ?MemberSymbol, set: ?MemberSymbol}>
     */
    private function indexersOf(?TypeSymbol $symbol): array
    {
        if ($symbol === null) {
            return [];
        }
        $indexers = [];
        foreach (['get_Item', 'set_Item'] as $name) {
            foreach ($this->signatures->methods($symbol, $name) as $method) {
                $params = $name === 'get_Item' ? $method->params : array_slice($method->params, 0, -1);
                $type = $name === 'get_Item' ? $method->type : $method->params[count($method->params) - 1]->type;
                $member = new MemberSymbol('method', 'this[]', false, $type, $method->owner, $params);
                $key = $this->signatures->of($member);
                $indexers[$key] ??= ['member' => $member, 'get' => null, 'set' => null];
                $indexers[$key][$name === 'get_Item' ? 'get' : 'set'] = $method;
            }
        }

        return array_values($indexers);
    }

    /** a[range]: part of an array, a string, a list, a span, or of a class with a length and Slice(start, length). */
    private function partOf(ElementAccessExpr $e, Emitted $target, Emitted $range): Emitted
    {
        $t = $target->type;
        $symbol = $t->isClass() ? $this->symbolForType($t) : null;
        $slice = $symbol !== null ? $this->findMethod($symbol, 'Slice') ?? $this->findMethod($symbol, 'GetRange') : null;
        if (!$t->isString() && (!$t->isArray() || $t->rank() > 1) && ($slice === null || $this->lengthMember($symbol) === null)) {
            throw $this->startError('SP1503', "Argument 1: cannot convert from 'System.Range' to 'int'", $e);
        }
        $type = $slice === null ? $t->withNullable(false) : $slice->type->substitute($symbol->substitutionFor($t));

        return $this->nullSafe($target, $e->nullConditional, fn(string $c): string => $this->runtime('Op') . "::part($c, {$range->code})", $type);
    }

    /** The property that says how many elements objects of the class have: an index from the end is counted with it. */
    private function lengthMember(?TypeSymbol $symbol): ?MemberSymbol
    {
        if ($symbol === null) {
            return null;
        }
        foreach (['Length', 'Count'] as $name) {
            $member = $this->symbols->findMember($symbol, $name);
            if ($member !== null && !$member->isStatic && $member->kind !== 'method' && $member->type->isInt()) {
                return $member;
            }
        }

        return null;
    }

    /** x[^1] and x[i] of an Index: x[x.Length - 1] of what has a length, when no indexer takes an Index. */
    private function countedIndex(ElementAccessExpr $e, Emitted $target): ?ElementAccessExpr
    {
        $index = $e->indexes[0];
        $fromEnd = $index instanceof UnaryExpr && $index->operator === '^';
        $symbol = $target->type->isClass() ? $this->symbolForType($target->type) : null;
        $length = $this->lengthMember($symbol);
        $isIndex = static fn(Type $t): bool => $t->isClass() && $t->class === Names::RUNTIME_NAMESPACE . '\\System\\Index';
        if ($fromEnd && ($symbol === null || $length === null || $this->isList($target->type))) {
            return null;
        }
        foreach ($symbol !== null && $length !== null ? $this->indexersOf($symbol) : [] as $indexer) {
            if ($isIndex($indexer['member']->params[0]->type)) {
                return null;
            }
        }
        if (!$fromEnd && ($index instanceof \SharpPhp\Syntax\LiteralExpr || $index instanceof \SharpPhp\CodeGen\EmittedExpr || !$isIndex($this->trial(fn(): Emitted => $this->expr($index))->type))) {
            return null;
        }
        // arr.AsSpan()[^1]: the value is taken once, into a temporary, which the count reads.
        $taken = null;
        if (!$target->isRepeatablePath()) {
            if ($this->fn === null) {
                throw $this->error('SP1010', 'An element counted from the end (^1) is taken of a variable, field or property only', $e);
            }
            $temp = $this->fn->temp('end');
            $taken = Emitted::value("($temp = {$target->code})", $target->type);
            $target = Emitted::value($temp, $target->type);
        }
        if ($target->type->isString() || $target->type->kind === 'array' || $this->isList($target->type)) {
            $count = ($target->type->isString() ? '\\mb_strlen(' : '\\count(') . ($target->type->isArray() ? $this->itemsOf($target) : $target->code) . ')';
        } elseif ($length !== null) {
            $count = $this->wrap($target, Prec::ATOM) . '->' . $length->name;
        } else {
            return null;
        }
        $code = $fromEnd ? "$count - " . $this->wrap($this->convert($index->operand, Type::int()), Prec::ADD + 1) : $this->wrap($this->expr($index), Prec::ATOM) . "->getOffset($count)";
        $value = Emitted::value($code, Type::int(), $fromEnd ? Prec::ADD : Prec::ATOM);
        $source = $taken !== null ? (new \SharpPhp\CodeGen\EmittedExpr($taken))->at($e->target) : $e->target;

        return (new ElementAccessExpr($source, [(new \SharpPhp\CodeGen\EmittedExpr($value))->at($index)], $e->nullConditional))->at($e);
    }

    /** a[1..^1] of an array or a string (a copy of the part), as Op::slice(). */
    private function rangeAccess(ElementAccessExpr $e, RangeExpr $range, Emitted $target, bool $write): Emitted
    {
        $t = $target->type;
        $direct = !$write && ($t->isString() || $t->kind === 'array');
        foreach ($direct ? [$range->start, $range->end] : [] as $bound) {
            $isIndex = $bound !== null && !($bound instanceof UnaryExpr && $bound->operator === '^') && $this->trial(fn(): Emitted => $this->expr($bound))->type->class === Names::RUNTIME_NAMESPACE . '\\System\\Index';
            $direct = $direct && !$isIndex;
        }
        if (!$write && !$direct) {
            return $this->partOf($e, $target, $this->rangeValue($range));
        }
        if ($write || (!$t->isString() && $t->kind !== 'array')) {
            throw $this->error($write ? 'SP0131' : 'SP1503', $write ? 'The left-hand side of an assignment must be a variable, property or indexer' : "Argument 1: cannot convert from 'System.Range' to 'int'", $e);
        }
        $bounds = [];
        foreach ([$range->start, $range->end] as $bound) {
            $fromEnd = $bound instanceof UnaryExpr && $bound->operator === '^';
            $bounds[] = $bound === null ? 'null' : $this->convert($fromEnd ? $bound->operand : $bound, Type::int())->code;
            $bounds[] = $fromEnd ? 'true' : 'false';
        }
        if ($t->isArray() && $t->rank() > 1) {
            throw $this->error('SP0022', 'Wrong number of indices inside []; expected ' . $t->rank(), $e);
        }
        $code = fn(string $c): string => $this->runtime('Op') . '::slice(' . ($c === $target->code ? $this->itemsOf($target) : ($t->isArray() ? "{$c}->items" : $c)) . ', ' . implode(', ', $bounds) . ')';
        if ($t->isArray() && !$e->nullConditional) {
            return $this->newArray($code($target->code), $t->element());
        }
        if ($t->isArray()) {
            return $this->nullSafe($target, true, fn(string $c): string => $this->newArray($code($c), $t->element())->code, $t->withNullable(false));
        }

        return $this->nullSafe($target, $e->nullConditional, $code, $t->withNullable(false));
    }

    /** ^1 as a value: a System.Index. */
    private function indexValue(?Expr $e, bool $end = false): Emitted
    {
        $type = Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Index');
        $class = $this->classRef((string) $type->class);
        if ($e === null) {
            return Emitted::value("new $class(0" . ($end ? ', true' : '') . ')', $type);
        }
        if ($e instanceof UnaryExpr && $e->operator === '^') {
            return Emitted::value("new $class(" . $this->convert($e->operand, Type::int())->code . ', true)', $type);
        }

        return $this->convert($e, $type);
    }

    /** 1..^1 as a value: a System.Range. */
    private function rangeValue(\SharpPhp\Syntax\RangeExpr $e): Emitted
    {
        $type = Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Range');

        return Emitted::value('new ' . $this->classRef((string) $type->class) . '(' . $this->indexValue($e->start)->code . ', ' . $this->indexValue($e->end, true)->code . ')', $type);
    }
}
