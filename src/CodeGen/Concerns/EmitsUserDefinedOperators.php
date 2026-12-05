<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\EmittedExpr;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\UnaryExpr;

/**
 * Operators that types declare: the operators of project classes (chosen by overload resolution), those that the
 * constraints of a type parameter give it (INumber<T>), the runtime library's operator methods, conversion operators
 * and
 * operator true.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsUserDefinedOperators
{
    /**
     * An operator that the type of an operand declares, chosen by overload resolution: Money::opAddition($a, $b). With
     * an operand that may be null and parameters that may not, C#'s lifted operator: null gives null (false to compare).
     *
     * @param list<Emitted> $operands
     */
    private function userOperator(string $name, array $operands, Node $at): ?Emitted
    {
        $candidates = [];
        foreach ($name === '' ? [] : $operands as $operand) {
            $type = $operand->type->withNullable(false);
            $symbol = $type->isClass() || $type->kind === 'typeparam' ? $this->symbolForType($type) : null;
            foreach ($symbol === null || $symbol->external ? [] : $this->signatures->methods($symbol, $name) as $method) {
                $candidates[spl_object_id($method)] = [$method, $symbol?->substitutionFor($type) ?? []];
            }
        }
        foreach ($candidates === [] ? [] : [false, true] as $lifted) {
            $fitting = [];
            $subst = [];
            $values = $lifted ? array_map(static fn(Emitted $o): Emitted => new Emitted($o->code, $o->type->withNullable(false), $o->prec, intValue: $o->intValue), $operands) : $operands;
            foreach ($candidates as [$method, $map]) {
                $fits = count($method->params) === count($operands);
                foreach ($fits ? $method->params : [] as $i => $param) {
                    $type = $param->type->substitute($map);
                    $nullToValue = $values[$i]->type->nullable && !$type->nullable && $this->isValueType($type) && $this->isValueType($values[$i]->type->withNullable(false));
                    $fits = $fits && !$nullToValue && ($this->conversions->isImplicit($values[$i]->type, $type)
                        || ($values[$i]->intValue !== null && $this->constantFits(new Argument(null, null, new EmittedExpr($values[$i])), $values[$i], $type)));
                }
                if ($fits) {
                    $fitting[] = $method;
                    $subst += $map;
                }
            }
            if ($fitting === []) {
                continue;
            }
            $method = count($fitting) === 1 ? $fitting[0] : $this->bestOverload(
                $fitting,
                array_map(static fn(Emitted $v): Argument => (new Argument(null, null, (new EmittedExpr($v))->at($at)))->at($at), $values),
                0,
                $subst,
                $name,
                $at,
            );
            $type = $method->type->substitute($subst);
            $callable = $this->classRef($method->owner->fqn) . '::' . $method->emittedName();
            if ($method->owner->isInterface() && $method->isAbstract) {
                // static abstract T operator +(T a, T b): of the class of the operands.
                $symbolOf = array_search($name, self::BINARY_OPERATORS, true) ?: array_search($name, self::UNARY_OPERATORS, true);

                return Emitted::value($this->runtime('Op') . "::callOperator('$symbolOf', " . implode(', ', array_map(static fn(Emitted $v): string => $v->code, $values)) . ')', $type);
            }
            $codes = [];
            foreach ($method->params as $i => $param) {
                $type_ = $param->type->substitute($subst);
                $codes[] = $lifted && $operands[$i]->type->nullable && $this->conversions->isStandardImplicit($values[$i]->type, $type_)
                    ? $this->copied($operands[$i])->code
                    : $this->converted($values[$i], $type_, $at)->code;
            }
            if (!$lifted) {
                return Emitted::value("$callable(" . implode(', ', $codes) . ')', $type);
            }
            $op = $this->runtime('Op');
            $arguments = "$callable(...), " . implode(', ', $codes);

            return match (true) {
                in_array($name, ['op_Equality', 'op_Inequality'], true) => Emitted::value("$op::liftedEquality($arguments, " . ($name === 'op_Equality' ? 'true' : 'false') . ')', Type::bool()),
                $type->isBool() && count($operands) === 2 => Emitted::value("$op::lifted($arguments) ?? false", Type::bool(), Prec::COALESCE),
                default => Emitted::value("$op::lifted($arguments)", $type->withNullable()),
            };
        }

        return null;
    }

    /** @return list<string> the operators that the constraints of a type parameter give it */
    private function operatorsOfParam(string $param): array
    {
        $operators = [];
        foreach ($this->constraintsOfParam($param) as $constraint) {
            $interface = $constraint instanceof Type ? \SharpPhp\Semantics\Conversions::numericInterface($constraint) : null;
            array_push($operators, ...($interface !== null ? \SharpPhp\Semantics\Conversions::operatorsOf($interface) : []));
        }

        return $operators;
    }

    /** @return list<string|Type> */
    private function constraintsOfParam(string $param): array
    {
        $constraints = $this->class->constraints[$param] ?? [];
        for ($fn = $this->fn; $fn !== null; $fn = $fn->parent) {
            array_push($constraints, ...($fn->member->constraints[$param] ?? []));
        }

        return $constraints;
    }

    /**
     * A type parameter of the program that only special constraints restrict (class, struct, notnull, unmanaged,
     * new()): its values have object's members, as in C#, and convert implicitly to object and itself only. A type
     * parameter of the runtime library that the compiler could not bind is not one (it stands for anything).
     */
    private function isUnconstrainedParam(Type $type): bool
    {
        if ($type->kind !== 'typeparam' || $type->class !== null || !isset($this->typeParamsInScope()[(string) $type->param])) {
            return false;
        }
        foreach ($this->constraintsOfParam((string) $type->param) as $constraint) {
            if ($constraint instanceof Type) {
                return false;
            }
        }

        return true;
    }

    /** object, or a type parameter without a class or interface constraint: what has object's members only. */
    private function hasObjectMembersOnly(Type $type): bool
    {
        return $type->isObject() || $this->isUnconstrainedParam($type);
    }

    /** a + b of a type parameter: what its constraints allow (INumber<T>), CS0019 for anything else. */
    private function typeParamOperation(string $op, Emitted $l, Emitted $r, Node $at): ?Emitted
    {
        $isParam = static fn(Emitted $v): bool => $v->type->kind === 'typeparam';
        if ((!$isParam($l) && !$isParam($r)) || !isset(self::BINARY_OPERATORS[$op])) {
            return null;
        }
        $param = $isParam($l) ? $l->type : $r->type;
        $other = $isParam($l) ? $r->type : $l->type;
        // A type parameter of the runtime library that the compiler could not bind is as good as object.
        if (!isset($this->typeParamsInScope()[(string) $param->param])) {
            return null;
        }
        if ($other->isNull() || ($other->isUnknown() && !$other->isObject() && $other->kind !== 'typeparam') || ($op === '+' && $other->isString())) {
            return null;
        }
        $constraints = $this->constraintsOfParam((string) $param->param);
        $allowed = in_array($op, $this->operatorsOfParam((string) $param->param), true);
        if ($allowed && ($other->equals($param->withNullable($other->nullable)) || in_array($op, ['<<', '>>', '>>>'], true))) {
            $comparison = in_array($op, ['<', '>', '<=', '>=', '==', '!='], true);

            return Emitted::value($this->runtime('Numbers') . "::operate('$op', {$l->code}, {$r->code})", $comparison ? Type::bool() : $param);
        }
        if ($allowed && !$other->equals($param)) {
            foreach ($constraints as $constraint) {
                if ($constraint instanceof Type && count($constraint->args) === 3 && in_array($op, \SharpPhp\Semantics\Conversions::operatorsOf((string) \SharpPhp\Semantics\Conversions::numericInterface($constraint)), true) && $constraint->args[1]->equals($other)) {
                    return Emitted::value($this->runtime('Numbers') . "::operate('$op', {$l->code}, {$r->code})", $constraint->args[2]);
                }
            }
        }
        $isReference = in_array('class', $constraints, true) || array_filter($constraints, fn(string|Type $c): bool => $c instanceof Type && $c->isClass() && $this->symbolForType($c)?->isInterface() === false) !== [];
        if (in_array($op, ['==', '!='], true) && $isReference) {
            return null;
        }
        throw $this->error('SP0019', "Operator '$op' cannot be applied to operands of type '{$l->type->describe()}' and '{$r->type->describe()}'", $at);
    }

    private function hasRuntimeOperator(Type $type, string $operator): bool
    {
        $symbol = $this->symbolForType($type);

        return $symbol !== null && $symbol->external && array_filter($symbol->members, static fn(MemberSymbol $m): bool => $m->operator === $operator) !== [];
    }

    /** x++ and --x of a type that declares the operator. */
    private function userStep(string $op, Emitted $target, UnaryExpr $e): ?Emitted
    {
        $postfix = $e->postfix && $this->discarded !== $e;
        $temp = $postfix ? $this->temp($e) : '';
        $next = $this->userOperator($op === '++' ? 'op_Increment' : 'op_Decrement', [$postfix ? Emitted::value($temp, $target->type) : new Emitted($target->code, $target->type, $target->prec)], $e);
        if ($next === null && $target->type->kind === 'typeparam' && in_array($op, $this->operatorsOfParam((string) $target->type->param), true)) {
            $next = Emitted::value($this->runtime('Numbers') . "::operate('{$op[0]}', " . ($postfix ? $temp : $target->code) . ', 1)', $target->type);
        }
        // d++ of a type of the runtime library with operators (decimal, BigInteger): d = d + 1.
        if ($next === null && $target->type->isClass() && !$target->type->nullable && $this->hasRuntimeOperator($target->type, '+')) {
            $one = new Emitted('1', Type::int(), Prec::ATOM, intValue: 1);
            $next = $this->operatorMethod($op === '++' ? '+' : '-', $postfix ? Emitted::value($temp, $target->type) : new Emitted($target->code, $target->type, $target->prec), $one, $e);
        }
        if ($next === null) {
            return null;
        }
        $next = $this->converted($next, $target->type, $e);
        if ($target->setter !== null) {
            return $postfix
                ? Emitted::value("({$target->setter}" . str_replace($temp, "$temp = {$target->code}", $next->code) . ") ?? $temp)", $target->type)
                : $this->callStaticSetter($target, $next, $e);
        }

        return $postfix
            ? Emitted::value($this->runtime('Op') . "::first($temp = {$target->code}, {$target->code} = {$next->code})", $target->type)
            : Emitted::value("{$target->code} = {$next->code}", $target->type, Prec::ASSIGN);
    }

    /** A value of a project type next to a number, string or bool: converted by its implicit operator, if it has one. */
    private function asPrimitive(Emitted $value, Type $other, Node $at): Emitted
    {
        $primitive = static fn(Type $t): bool => in_array($t->kind, ['int', 'float', 'string', 'bool', 'char'], true);
        $symbol = $value->type->isClass() ? $this->symbolForType($value->type) : null;
        if ($symbol === null || $symbol->external || $symbol->isEnum() || !($primitive($other) || ($other->isClass() && $other->withNullable(false)->equals($value->type->withNullable(false))))) {
            return $value;
        }
        $operator = $primitive($other) ? $this->conversions->userConversion($value->type, $other) : null;
        foreach ($operator === null ? $this->signatures->methods($symbol, 'op_Implicit') : [] as $method) {
            if ($primitive($method->type) && isset($method->params[0]) && $method->params[0]->type->isClass()) {
                $operator ??= $method;
            }
        }

        return $operator !== null && $primitive($operator->type) ? $this->conversionCall($operator, $value, $at) : $value;
    }

    /** The call of a conversion operator; null stays null when the operator does not take it. */
    private function conversionCall(MemberSymbol $operator, Emitted $value, Node $at): Emitted
    {
        $subst = [];
        foreach ([$value->type] as $type) {
            $subst = $operator->owner->substitutionFor($type->withNullable(false));
        }
        $param = $operator->params[0]->type->substitute($subst);
        $type = $operator->type->substitute($subst);
        $callable = $this->classRef($operator->owner->fqn) . '::' . $operator->emittedName();
        if ($value->type->nullable && !$param->nullable && $this->isValueType($param)) {
            return Emitted::value($this->runtime('Op') . "::lifted($callable(...), {$value->code})", $type->withNullable());
        }
        $argument = $this->conversions->isStandardImplicit($value->type, $param) || $value->intValue !== null
            ? $this->converted($value, $param, $at)
            : $this->castValue($value, $param, $at);

        return Emitted::value("$callable({$argument->code})", $type);
    }

    /** A condition: a bool, or a value of a type with operator true. */
    private function truth(Expr $e): Emitted
    {
        $value = $this->expr($e, Type::bool());
        if ($value->type->isClass() && !$this->conversions->isImplicit($value->type, Type::bool())) {
            $value = $this->userOperator('op_True', [$value], $e) ?? $value;
        }

        return $this->converted($value, Type::bool(), $e);
    }

    /**
     * An operator that a class of the runtime library defines with a static method tagged
     * "@sharp-operator" (MemberSymbol::$operator): end - start is DateTime::opSubtraction($end, $start),
     * a TimeSpan, and a < b is DateTime::compare($a, $b) < 0. Only for two operands of class types, so
     * text + date stays a concatenation and date == null the default equality.
     *
     * With a nullable operand (DateTime?) the operator is C#'s lifted one: == and != compare the values
     * (Op::equals), <, >, <= and >= are false when a side is null, + and - give null.
     *
     * Null when no class of the operands defines the operator; C#'s CS0019 when one does, but not for
     * these operand types.
     */
    private function operatorMethod(string $op, Emitted $l, Emitted $r, \SharpPhp\Syntax\Node $at): ?Emitted
    {
        $kind = match ($op) {
            '+', '-', '*', '/', '%' => $op,
            '<', '>', '<=', '>=', '==', '!=' => 'compare',
            default => null,
        };
        $lt = $l->type->withNullable(false);
        $rt = $r->type->withNullable(false);
        // span * 2.5 and 2.5 * span too: a number is the other operand.
        $scaling = (($lt->isClass() && $rt->isNumeric()) || ($lt->isNumeric() && $rt->isClass()))
            || ($lt->isDecimal() && $rt->isChar()) || ($lt->isChar() && $rt->isDecimal()); // d + 'a': the char's code
        if ($kind === null || ((!$lt->isClass() || !$rt->isClass()) && !$scaling)) {
            return null;
        }
        $defined = false;
        foreach ([$lt, $rt] as $operand) {
            foreach ($this->symbolForType($operand)->members ?? [] as $member) {
                $equality = $member->operator === 'equality' && ($op === '==' || $op === '!=');
                if (($member->operator !== $kind && !$equality) || count($member->params) !== 2) {
                    continue;
                }
                $defined = true;
                if ($this->conversions->isImplicit($lt, $member->params[0]->type) && $this->conversions->isImplicit($rt, $member->params[1]->type)) {
                    return $l->type->nullable || $r->type->nullable
                        ? $this->liftedOperator($op, $member, $l, $r)
                        : $this->operatorCall($op, $member, $l, $r);
                }
            }
        }
        if ($defined) {
            throw $this->error('SP0019', "Operator '$op' cannot be applied to operands of type '{$l->type->describe()}' and '{$r->type->describe()}'", $at);
        }

        return null;
    }

    /** Class::opAddition($l, $r), or Class::compare($l, $r) <op> 0 for a comparison. */
    private function operatorCall(string $op, MemberSymbol $member, Emitted $l, Emitted $r): Emitted
    {
        // (A char next to a decimal is its code.)
        [$lc, $rc] = array_map(fn(Emitted $operand): string => $operand->type->isChar() && $member->owner->fqn === Type::DECIMAL_CLASS ? "\\mb_ord({$operand->code})" : $operand->code, [$l, $r]);
        $call = $this->classRef($member->owner->fqn) . '::' . $member->emittedName() . "($lc, $rc)";
        if ($member->operator === 'equality' && $op === '!=') {
            return Emitted::value('!' . $call, Type::bool(), Prec::UNARY);
        }
        if ($member->operator !== 'compare') {
            return Emitted::value($call, $member->type);
        }

        return Emitted::value("$call $op 0", Type::bool(), $op === '==' || $op === '!=' ? Prec::EQ : Prec::REL);
    }

    /** The lifted operator of operatorMethod(), for operands that can be null. */
    private function liftedOperator(string $op, MemberSymbol $member, Emitted $l, Emitted $r): Emitted
    {
        $op_ = $this->runtime('Op');
        $method = $this->classRef($member->owner->fqn) . '::' . $member->emittedName() . '(...)';
        if ($op === '==' || $op === '!=') {
            $equals = "$op_::equals({$l->code}, {$r->code})";

            return $op === '==' ? Emitted::value($equals, Type::bool()) : Emitted::value("!$equals", Type::bool(), Prec::UNARY);
        }
        if ($member->operator === 'compare') {
            return Emitted::value("$op_::liftedCompare({$l->code}, {$r->code}, $method, '$op')", Type::bool());
        }

        return Emitted::value("$op_::lifted($method, {$l->code}, {$r->code})", $member->type->withNullable());
    }

    /**
     * -span: the negation a class of the runtime library defines with a one-parameter
     * "@sharp-operator -" method (TimeSpan::opUnaryNegation), lifted for a nullable operand.
     * C#'s CS0023 for a project class and for a runtime class with other operators but not this
     * one (-date); null for other PHP classes, which may overload operators themselves (GMP).
     */
    private function negationMethod(Emitted $operand, UnaryExpr $e): ?Emitted
    {
        $symbol = $this->symbolForType($operand->type->withNullable(false));
        if ($symbol === null) {
            return null;
        }
        $hasOperators = false;
        foreach ($symbol->members as $member) {
            $hasOperators = $hasOperators || $member->operator !== null;
            if ($member->operator === '-' && count($member->params) === 1) {
                $method = $this->classRef($member->owner->fqn) . '::' . $member->emittedName();

                return $operand->type->nullable
                    ? Emitted::value($this->runtime('Op') . "::lifted($method(...), {$operand->code})", $member->type->withNullable())
                    : Emitted::value("$method({$operand->code})", $member->type);
            }
        }
        if ($hasOperators || !$symbol->external) {
            throw $this->error('SP0023', "Operator '-' cannot be applied to operand of type '{$operand->type->describe()}'", $e);
        }

        return null;
    }
}
