<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\MemberAccessExpr;

/**
 * The types of generic calls: type arguments inferred from the arguments, and the result type with them
 * substituted, where a T that is a value type gives default(T), not null.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait InfersTypeArguments
{
    /**
     * Binds method type parameters by matching a parameter type against an argument type:
     * T ~ int, List<T> ~ List<string>, Func<T, TResult> ~ closure(int, string).
     *
     * @param list<string> $names
     * @param array<string, Type> $subst
     */
    private function inferTypeArguments(Type $param, Type $arg, array $names, array &$subst): void
    {
        if ($param->kind === 'typeparam') {
            if (in_array($param->param, $names, true) && !isset($subst[$param->param]) && !$arg->isNull() && $arg->kind !== 'void') {
                $subst[$param->param] = $this->isValueType($arg->withNullable(false)) ? $arg : $arg->withNullable(false);
            }

            return;
        }
        if ($param->kind === 'closure' && $arg->kind === 'closure' && $param->args !== [] && count($param->args) < count($arg->args)) {
            // A method with more (optional) parameters than the delegate.
            $this->inferTypeArguments($param->closureReturn(), $arg->closureReturn(), $names, $subst);
        } elseif ($param->kind === 'class' && $arg->kind === 'class' && strcasecmp((string) $param->class, (string) $arg->class) !== 0) {
            // IDictionary<K, V> from a Dictionary<string, int>.
            $symbol = $this->symbolForType($arg);
            foreach ($symbol !== null ? $this->symbols->supertypeArgs($symbol, $arg->args, (string) $param->class) ?? [] : [] as $i => $inner) {
                $this->inferTypeArguments($param->args[$i] ?? Type::mixed(), $inner, $names, $subst);
            }
        } elseif ($param->kind === $arg->kind && $param->args !== [] && count($param->args) === count($arg->args)) {
            foreach ($param->args as $i => $inner) {
                $this->inferTypeArguments($inner, $arg->args[$i], $names, $subst);
            }
        } elseif ($param->kind === 'iterable' && $arg->kind !== 'iterable') {
            $this->inferTypeArguments($param->element(), $this->elementTypeOf($arg), $names, $subst);
        }
    }

    /**
     * @param array<string, Type> $subst
     * @param array<int, Emitted> $values
     */
    private function resultType(MemberSymbol $member, array $subst, array $values, ?Type $element = null): Type
    {
        $type = $member->type->substitute($subst);

        // Math.Abs, Max, Min and Clamp: of the arguments' type (int for ints, double when one is a double).
        if (in_array($member->name, ['Abs', 'Max', 'Min', 'Clamp'], true) && strcasecmp($member->owner->fqn, Names::RUNTIME_NAMESPACE . '\\System\\Math') === 0
            && $values !== [] && ($type->isUnknown() || $type->kind === 'float')) {
            $types = array_map(static fn(Emitted $v): Type => $v->type, array_values($values));
            if (array_filter($types, static fn(Type $t): bool => !$t->isNumeric() || $t->nullable) === []) {
                $ints = array_filter($types, static fn(Type $t): bool => $t->isInt());
                if (count($ints) === count($types)) {
                    // $types is not empty ($values is not): the result is a type.
                    return array_reduce($types, fn(?Type $carry, Type $t): Type => $carry === null ? $t->withNullable(false) : $this->unify($carry, $t->withNullable(false)));
                }

                return Type::float();
            }
        }

        // LINQ's Sum, Min and Max: of the elements, or of what the selector returns (int for
        // words.Max(w => w.Length)); Aggregate: of the seed, or of the elements.
        if (in_array($member->name, ['Sum', 'Min', 'Max', 'Aggregate'], true) && self::isRuntimeLibrary($member->owner)
            && ($type->isUnknown() || $type->kind === 'float')) {
            $last = end($values);
            $selected = match (true) {
                $member->name === 'Aggregate' => count($values) >= 2 ? reset($values)->type : $element,
                $last !== false && $last->type->kind === 'closure' => $last->type->closureReturn(),
                default => $element,
            };
            if ($selected !== null && !$selected->isUnknown() && $selected->kind !== 'void' && $selected->kind !== 'typeparam') {
                return $selected;
            }
        }

        // Task.WhenAll(tasks) of Task<T>s (or of a collection of them) has the result T[].
        if ($member->name === 'WhenAll' && strcasecmp($member->owner->fqn, self::TASK_CLASS) === 0) {
            $first = reset($values);
            $task = $first === false ? null : ($first->type->kind === 'class' && strcasecmp((string) $first->type->class, self::TASK_CLASS) === 0
                ? $first->type
                : $this->elementTypeOf($first->type));
            $element = $task !== null && $task->kind === 'class' && strcasecmp((string) $task->class, self::TASK_CLASS) === 0 ? ($task->args[0] ?? null) : null;

            return $element === null ? Type::class(self::TASK_CLASS) : Type::class(self::TASK_CLASS, [Type::array($element)]);
        }

        // Select(x => ...) and Zip(other, (a, b) => ...) produce a sequence of whatever the lambda returns;
        // SelectMany(x => ...) one of the elements of what it returns.
        // first.Zip(second): a sequence of (First, Second) tuples.
        if ($member->name === 'Zip' && self::isRuntimeLibrary($member->owner) && count($values) === 2 && end($values)->type->kind !== 'closure') {
            $second = end($values)->type;

            return Type::iterable(Type::tuple([$element ?? Type::mixed(), $second->isString() ? Type::char() : $this->elementTypeOf($second)], ['First', 'Second']));
        }
        if (in_array($member->name, ['Select', 'Zip', 'SelectMany'], true) && ($type->isClass() || $type->kind === 'iterable')) {
            $selector = end($values);
            if ($selector !== false && $selector->type->kind === 'closure') {
                $element = $selector->type->closureReturn();
                if ($member->name === 'SelectMany') {
                    $element = $element->isString() ? Type::char() : $this->elementTypeOf($element);
                }

                return $type->kind === 'iterable' ? Type::iterable($element) : Type::class((string) $type->class, [$element]);
            }
        }

        return $type;
    }

    /**
     * Whether a method of the runtime library has an overload for a call, by its type arguments and the number and names
     * of its arguments. If not, an extension method may be meant: list.Contains(x, comparer) is LINQ's.
     *
     * @param list<Argument> $args
     */
    private function accepts(MemberSymbol $member, MemberAccessExpr $callee, array $args): bool
    {
        foreach ([$member, ...$member->overloads] as $overload) {
            $typeArgs = $callee->typeArgs === [] || count($callee->typeArgs) === count($overload->typeParams);
            if ($typeArgs && ($this->parametersFor($overload, $args, false, 0) !== null || $this->parametersFor($overload, $args, true, 0) !== null)) {
                return true;
            }
        }

        return false;
    }

    /** A member of the runtime library that is declared T|null: where it is null, it is C#'s default(T). */
    private static function isDefaultable(MemberSymbol $member): bool
    {
        return self::isRuntimeLibrary($member->owner) && $member->type->kind === 'typeparam' && $member->type->nullable;
    }

    /**
     * A value of a project class's type parameter T where T is a value type: generic code has no types at run time,
     * so its default(T) is null, and 0, false or the struct's default here.
     */
    private function erasedDefault(MemberSymbol $member, Emitted $result): Emitted
    {
        if ($member->owner->external || $member->type->kind !== 'typeparam' || $result->type->kind === 'typeparam'
            || $result->type->nullable || !$this->isValueType($result->type)) {
            return $result;
        }

        return new Emitted($this->wrap($result, Prec::COALESCE + 1) . ' ?? ' . $this->defaultValue($result->type)->code, $result->type, Prec::COALESCE, member: $result->member);
    }

    /**
     * FirstOrDefault() and friends return default(T): 0 for a List<int>, not null. The runtime
     * does not know T (generics are erased), so the compiler supplies the value-type default.
     */
    private function valueTypeDefault(string $method, Emitted $call, ?Type $element): Emitted
    {
        if (!in_array($method, ['FirstOrDefault', 'LastOrDefault', 'SingleOrDefault', 'ElementAtOrDefault'], true)
            || $element === null || $element->nullable || !$this->isValueType($element)) {
            return $call;
        }

        return Emitted::value($this->wrap($call, Prec::COALESCE + 1) . ' ?? ' . $this->defaultValue($element)->code, $element, Prec::COALESCE);
    }
}
