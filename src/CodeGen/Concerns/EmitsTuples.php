<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\DeclarationExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\TupleExpr;

/**
 * Tuples and deconstruction. A tuple is a ValueTuple object that is never changed while shared: assigning to an element
 * (t.x = 5) changes a copy, so that a tuple needs no copying when it is assigned or passed.
 */
trait EmitsTuples
{
    /** (1, "a") => new ValueTuple([1, 'a']); with a target type, each element converts to the target's. */
    private function tuple(TupleExpr $e, ?Type $expected): Emitted
    {
        $targets = $expected !== null && $expected->isTuple() && count($expected->args) === count($e->elements) ? $expected->args : [];
        $codes = [];
        $types = [];
        $names = [];
        foreach ($e->elements as $i => $element) {
            if ($element->value instanceof DeclarationExpr) {
                throw $this->error('SP8185', 'A declaration is not allowed in this context.', $element);
            }
            $target = $targets[$i] ?? null;
            $value = $target !== null && !$target->isUnknown() ? $this->convert($element->value, $target) : $this->copied($this->expr($element->value, $target));
            if ($target === null && $value->type->kind === 'void') {
                throw $this->error('SP8210', 'A tuple may not contain a value of type \'void\'.', $element);
            }
            $codes[] = $value->code;
            $types[] = $target ?? $value->type;
            $names[] = $element->name ?? self::inferredName($element->value);
        }
        // Inferred names that repeat (or that are ItemN) name nothing.
        foreach ($names as $i => $name) {
            if ($name !== null && ($e->elements[$i]->name === null) && (count(array_keys($names, $name, true)) > 1 || preg_match('/^Item\d+$|^Rest$|^ToString$|^Equals$|^GetHashCode$|^CompareTo$|^GetType$/', $name) === 1)) {
                $names[$i] = null;
            }
        }
        $seen = [];
        foreach ($e->elements as $element) {
            if ($element->name === null) {
                continue;
            }
            if (isset($seen[$element->name])) {
                // (At the name that repeats, as C# reports it.)
                throw $this->error('SP8127', 'Tuple element names must be unique.', $element);
            }
            $seen[$element->name] = true;
        }
        if ($targets !== []) {
            $names = $expected->tupleNames();
        }

        return $this->newTuple('[' . implode(', ', $codes) . ']', Type::tuple($types, $names));
    }

    /** point with { x = 5 } */
    private function tupleWith(Emitted $tuple, \SharpPhp\Syntax\WithExpr $e): Emitted
    {
        $changes = [];
        foreach ($e->initializer->items as $item) {
            $index = $tuple->type->tupleIndex((string) $item->name)
                ?? throw $this->error('SP0117', "'{$tuple->type->display()}' does not contain a definition for '{$item->name}'", $item);
            $changes[] = "$index => " . $this->convert($item->values[0], $tuple->type->args[$index])->code;
        }

        return $this->newTuple('\\array_replace(' . $this->tupleItems($tuple) . ', [' . implode(', ', $changes) . '])', $tuple->type);
    }

    private static function inferredName(Expr $e): ?string
    {
        return match (true) {
            $e instanceof NameExpr => $e->name,
            $e instanceof MemberAccessExpr => $e->name,
            default => null,
        };
    }

    private function newTuple(string $items, Type $type): Emitted
    {
        return new Emitted('new ' . $this->classRef(Type::TUPLE_CLASS) . "($items)", $type, items: $items);
    }

    /** The PHP array of a tuple's elements. */
    private function tupleItems(Emitted $tuple): string
    {
        return $tuple->items ?? $this->wrap($tuple, Prec::ATOM) . '->items';
    }

    /** The place t.x to assign to: an element of a copy that the variable holds from then on. */
    private function tuplePlace(MemberAccessExpr $e): ?Emitted
    {
        $target = $e->target instanceof NameExpr || $e->target instanceof MemberAccessExpr || $e->target instanceof \SharpPhp\Syntax\ElementAccessExpr
            ? $this->trial(function () use ($e): ?Emitted {
                try {
                    return $this->expr($e->target);
                } catch (\SharpPhp\Compiler\CompileError) {
                    return null;
                }
            })
            : null;
        if ($target === null || !$target->type->isTuple()) {
            return null;
        }
        $index = $target->type->tupleIndex($e->name);
        if ($index === null) {
            return null;
        }
        $variable = $e->target instanceof NameExpr || ($target->member !== null ? $target->member->kind === 'field' : $this->isStructVariable($e->target, $target));
        if ($e->target instanceof MemberAccessExpr && $target->member === null) {
            $variable = $this->tuplePlace($e->target) !== null; // t.a.b of a tuple in a tuple
        }
        if (!$variable) {
            throw $this->startError('SP1612', "Cannot modify the return value of '{$this->returnedBy($e->target, $target)}' because it is not a variable", $e->target);
        }
        $place = $this->place($e->target);
        if ($e->target instanceof NameExpr) {
            $this->requireAssigned($e->target->name, $e->target);
        }

        return Emitted::value($this->runtime('Op') . "::first({$place->code} = clone {$place->code})->items[$index]", $target->type->args[$index]);
    }

    /** (a, b) = (b, a), var (x, y) = point: the assignment as a PHP list assignment. */
    private function deconstruction(TupleExpr $targets, Expr $value, Node $at): Emitted
    {
        if ($value instanceof TupleExpr && count($value->elements) === count($targets->elements)) {
            $codes = $this->deconstructedLiteral($targets, $value, $at);
        } else {
            $codes = $this->deconstructed($targets, $this->expr($value), $at);
        }
        if ($this->discarded === $at) {
            return Emitted::value(count($codes) === 1 ? $codes[0] : '[' . implode(', ', $codes) . ']', Type::void());
        }
        // Used as a value: the tuple of what was assigned.
        $assigned = [];
        $types = [];
        foreach ($targets->elements as $element) {
            $read = $element->value instanceof DeclarationExpr ? (new NameExpr($element->value->name, []))->at($element) : $element->value;
            $part = $this->expr($read);
            $assigned[] = $part->code;
            $types[] = $part->type;
        }
        $tuple = $this->newTuple('[' . implode(', ', $assigned) . ']', Type::tuple($types));

        return Emitted::value('[' . implode(', ', $codes) . ", {$tuple->code}][" . count($codes) . ']', $tuple->type);
    }

    /**
     * Assigning a tuple literal: [$a, $b] = [$b, $a].
     *
     * @return list<string>
     */
    private function deconstructedLiteral(TupleExpr $targets, TupleExpr $value, Node $at): array
    {
        $slots = $this->slots($targets);
        $left = [];
        $right = [];
        $after = [];
        foreach ($slots as $i => $slot) {
            $source = $value->elements[$i]->value;
            if ($slot['tuple'] !== null) {
                $part = $this->expr($source);
                $temp = $this->temp($at);
                $left[] = $temp;
                $right[] = $part->code;
                array_push($after, ...$this->deconstructed($slot['tuple'], Emitted::value($temp, $part->type), $at));
                continue;
            }
            $part = $slot['type'] !== null ? $this->convert($source, $slot['type']) : $this->copied($this->expr($source));
            if ($slot['declares'] !== null && $slot['type'] === null && $part->type->isNull()) {
                throw $this->error('SP8130', "Cannot infer the type of implicitly-typed deconstruction variable '{$slot['declares']}'.", $targets->elements[$i]);
            }
            $left[] = $slot['code'] ?? $this->temp($at);
            $right[] = $part->code;
            if ($slot['setter'] !== null) {
                $temp = $this->temp($at);
                $left[count($left) - 1] = $temp;
                $after[] = "{$slot['setter']}$temp)";
            }
            $this->finishSlot($slot, $part->type, $targets->elements[$i], null);
        }
        // A discarded element is still evaluated.
        if (count($left) === 1) {
            return ["{$left[0]} = {$right[0]}", ...$after];
        }

        return ['[' . implode(', ', $left) . '] = [' . implode(', ', $right) . ']', ...$after];
    }

    /**
     * Assigning the parts of a value: a tuple's elements, a record's positional properties, a KeyValuePair's key and
     * value, or what Deconstruct() gives.
     *
     * @param 'foreach'|null $kind
     * @return list<string> PHP assignments
     */
    private function deconstructed(TupleExpr $targets, Emitted $value, Node $at, ?string $kind = null): array
    {
        $slots = $this->slots($targets);
        $count = count($slots);
        $codes = [];
        $type = $value->type;
        if (!$value->isSimple() && !$type->isTuple() && !$type->isUnknown() && !$type->isPhpArray() && !$this->isPair($type)) {
            $temp = $this->temp($at);
            $codes[] = "$temp = {$value->code}";
            $value = Emitted::value($temp, $type);
        }
        if ($type->isUnknown() || $type->isPhpArray()) {
            $source = $value->code;
            $types = array_fill(0, $count, $type->isPhpArray() ? $type->element() : Type::mixed());
        } elseif ($type->isTuple()) {
            if (count($type->args) !== $count) {
                throw $this->error('SP8132', "Cannot deconstruct a tuple of '" . count($type->args) . "' elements into '$count' variables.", $at);
            }
            $source = $this->tupleItems($value);
            $types = $type->args;
        } elseif ($type->isClass() && $type->class === Names::RUNTIME_NAMESPACE . '\\System\\Tuple') {
            $items = array_map(fn(int $i): string => $this->wrap($value, Prec::ATOM) . '->Item' . ($i + 1), range(0, $count - 1));
            $source = '[' . implode(', ', $items) . ']';
            $types = array_map(static fn(int $i): Type => $type->args[$i] ?? Type::mixed(), range(0, $count - 1));
        } elseif ($this->isPair($type) && $count === 2) {
            $source = $value->code; // it answers [0] and [1]
            $types = [$type->args[0] ?? Type::mixed(), $type->args[1] ?? Type::mixed()];
        } else {
            [$setup, $members] = $this->parts($value, array_fill(0, $count, ''), $at);
            if ($setup !== null) {
                $codes[] = $setup;
            }
            $source = '[' . implode(', ', array_map(static fn(Emitted $m): string => $m->code, $members)) . ']';
            $types = array_map(static fn(Emitted $m): Type => $m->type, $members);
        }
        $left = [];
        $after = [];
        foreach ($slots as $i => $slot) {
            $part = $types[$i];
            if ($slot['tuple'] !== null) {
                $temp = $this->temp($at);
                $left[] = $temp;
                array_push($after, ...$this->deconstructed($slot['tuple'], Emitted::value($temp, $part), $at, $kind));
                continue;
            }
            $temp = $slot['setter'] !== null ? $this->temp($at) : null;
            $left[] = $temp ?? $slot['code'] ?? '';
            if ($slot['type'] !== null) {
                $read = Emitted::value($temp ?? (string) $slot['code'], $part);
                $converted = $this->converted($read, $slot['type'], $targets->elements[$i]);
                if ($converted->code !== $read->code && $temp === null) {
                    $after[] = "{$slot['code']} = {$converted->code}";
                } elseif ($temp !== null) {
                    $after[] = "{$slot['setter']}{$converted->code})";
                }
            } elseif ($slot['code'] !== null && $this->isMutableStruct($part)) {
                $after[] = "{$slot['code']} = " . $this->copied(Emitted::value($slot['code'], $part))->code;
            }
            $this->finishSlot($slot, $part, $targets->elements[$i], $kind);
        }
        if (array_filter($left, static fn(string $l): bool => $l !== '') === []) {
            return [...$codes, $source];
        }

        return [...$codes, '[' . implode(', ', $left) . "] = $source", ...$after];
    }

    /**
     * The targets of a deconstruction: what each assigns to (null for a discard), and its type when it is known.
     *
     * @return list<array{code: ?string, type: ?Type, declares: ?string, setter: ?string, tuple: ?TupleExpr}>
     */
    private function slots(TupleExpr $targets): array
    {
        $slots = [];
        foreach ($targets->elements as $element) {
            $target = $element->value;
            $slot = ['code' => null, 'type' => null, 'declares' => null, 'setter' => null, 'tuple' => null];
            if ($target instanceof TupleExpr) {
                $slot['tuple'] = $target;
            } elseif ($target instanceof DeclarationExpr) {
                $slot['type'] = $target->type !== null ? $this->resolveType($target->type) : null;
                if ($target->name !== '_') {
                    $slot['code'] = '$' . $target->name;
                    $slot['declares'] = $target->name;
                }
            } elseif (!($target instanceof NameExpr && $target->name === '_' && $this->scope->lookup('_') === null)) {
                $place = $this->place($target);
                $slot['code'] = $place->code;
                $slot['type'] = $place->type;
                $slot['setter'] = $place->setter;
            }
            $slots[] = $slot;
        }

        return $slots;
    }

    /**
     * @param array{code: ?string, type: ?Type, declares: ?string, setter: ?string, tuple: ?TupleExpr} $slot
     * @param 'foreach'|null $kind
     */
    private function finishSlot(array $slot, Type $part, Argument $element, ?string $kind): void
    {
        if ($slot['declares'] !== null) {
            $this->declareLocal($slot['declares'], $slot['type'] ?? $part, $element->value, kind: $kind);
        } elseif ($element->value instanceof NameExpr) {
            $this->markAssigned($element->value);
        }
    }

    private function isPair(Type $type): bool
    {
        return $type->isClass() && $type->class === Names::RUNTIME_NAMESPACE . '\\System\\Collections\\Generic\\KeyValuePair';
    }

    /**
     * The parts of a value for a deconstruction or a positional pattern: how to get them, and what they are.
     *
     * @param array<int, string> $names the names of a pattern's subpatterns ("" without)
     * @return array{0: ?string, 1: list<Emitted>}
     */
    private function parts(Emitted $value, array $names, Node $at): array
    {
        $type = $value->type->withNullable(false);
        $count = count($names);
        if ($type->isTuple()) {
            if (count($type->args) !== $count) {
                throw $this->error('SP8502', 'Matching the tuple type \'' . $type->display() . "' requires '" . count($type->args) . "' subpatterns, but '$count' subpatterns are present.", $at);
            }
            $items = $this->tupleItems(Emitted::value($value->code, $type));

            return [null, array_map(function (string $name, int $i) use ($type, $items, $at): Emitted {
                $index = $name === '' ? $i : ($type->tupleIndex($name) ?? throw $this->error('SP8416', "The name '$name' does not identify tuple element '" . ('Item' . ($i + 1)) . "'.", $at));

                return Emitted::value("{$items}[$index]", $type->args[$index]);
            }, $names, array_keys($names))];
        }
        if ($this->isPair($type) && $count === 2) {
            return [null, [Emitted::value($value->code . '->Key', $type->args[0] ?? Type::mixed()), Emitted::value($value->code . '->Value', $type->args[1] ?? Type::mixed())]];
        }
        $symbol = $this->symbolForType($type);
        $method = $symbol !== null ? $this->deconstructor($this->signatures->methods($symbol, 'Deconstruct'), $count, 0) : null;
        $extension = null;
        if ($method === null) {
            [$found] = [$this->extensions->best($type, $this->ctx, 'Deconstruct')];
            $extension = $this->deconstructor($found, $count, 1);
        }
        if ($method !== null || $extension !== null) {
            $chosen = $method ?? $extension;
            $subst = $chosen->owner->substitutionFor($type);
            $temps = [];
            $members = [];
            foreach (array_slice($chosen->params, $extension !== null ? 1 : 0) as $param) {
                $temp = $this->temp($at);
                $temps[] = $temp;
                $members[] = Emitted::value($temp, $param->type->substitute($subst));
            }
            $receiver = $this->wrap($value, Prec::ATOM);
            $call = $extension !== null
                ? $this->classRef($extension->owner->fqn) . '::' . $extension->emittedName() . "({$value->code}, " . implode(', ', $temps) . ')'
                : $receiver . '->' . $chosen->emittedName() . '(' . implode(', ', $temps) . ')';

            return [$call, $members];
        }
        // A positional record: its properties, in order.
        if ($symbol !== null && $symbol->isRecord && count($symbol->positional) === $count && $count > 0) {
            return [null, array_map(function (string $name, int $i) use ($symbol, $value, $type, $at): Emitted {
                $access = (new MemberAccessExpr(new NameExpr('_', []), $name !== '' ? $name : $symbol->positional[$i], false, []))->at($at);

                return $this->valueOf($this->instanceMember(Emitted::value($value->code, $type), $access), $access);
            }, $names, array_keys($names))];
        }
        throw $this->error('SP8129', "No suitable 'Deconstruct' instance or extension method was found for type '{$type->display()}', with $count out parameters and a void return type.", $at);
    }

    /** @param list<MemberSymbol> $methods */
    private function deconstructor(array $methods, int $count, int $skip): ?MemberSymbol
    {
        foreach ($methods as $method) {
            $params = array_slice($method->params, $skip);
            if (count($params) === $count && array_filter($params, static fn($p): bool => $p->modifier !== 'out') === [] && $method->type->kind === 'void') {
                return $method;
            }
        }

        return null;
    }
}
