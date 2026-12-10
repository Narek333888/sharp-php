<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\EnumNumbers;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Compiler\CompileError;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\IsPatternExpr;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\Pattern;
use SharpPhp\Syntax\PredefinedTypeExpr;
use SharpPhp\Syntax\SwitchExpr;
use SharpPhp\Syntax\TypeRef;

/**
 * Pattern matching: "is" expressions, switch expressions and switch statement labels.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsPatterns
{
    private function isPatternExpr(IsPatternExpr $e): Emitted
    {
        return $this->patternCondition($e->pattern, $this->expr($e->expr), $e);
    }

    /**
     * Boolean PHP expression that is true when $subject matches $pattern.
     * Pattern variables are declared in the current scope.
     */
    private function patternCondition(Pattern $pattern, Emitted $subject, Node $at): Emitted
    {
        $uses = $this->patternSubjectUses($pattern);
        $count = 0;
        $temp = null;

        $provider = function () use ($subject, $uses, &$count, &$temp, $at): Emitted {
            $count++;
            if ($uses <= 1 || $subject->isSimple()) {
                return $subject;
            }
            if ($count === 1) {
                $temp = $this->temp($at);

                return Emitted::value("($temp = {$subject->code})", $subject->type);
            }

            return Emitted::value((string) $temp, $subject->type);
        };

        return $this->patternTest($pattern, $provider);
    }

    private function patternSubjectUses(Pattern $pattern): int
    {
        return match ($pattern->kind) {
            'discard' => 0,
            'not' => $this->patternSubjectUses($pattern->operands[0]),
            'and', 'or' => $this->patternSubjectUses($pattern->operands[0]) + $this->patternSubjectUses($pattern->operands[1]),
            'property', 'positional' => 1 + count($pattern->operands),
            'list' => 2 + count($pattern->operands),
            default => 1,
        };
    }

    /**
     * @param callable(): Emitted $subject
     */
    private function patternTest(Pattern $p, callable $subject): Emitted
    {
        switch ($p->kind) {
            case 'discard':
                return Emitted::value('true', Type::bool());

            case 'var':
                $s = $this->copied($subject());
                $this->declarePatternVariable((string) $p->designation, $s->type, $p);

                return Emitted::value("((\${$p->designation} = {$s->code}) || true)", Type::bool());

            case 'not':
                $inner = $p->operands[0];
                if ($inner->kind === 'constant' && $inner->expr instanceof LiteralExpr && $inner->expr->kind === 'null') {
                    return $this->infix('!==', $subject(), Emitted::value('null', Type::null()), Prec::EQ, Type::bool());
                }
                $test = $this->patternTest($inner, $subject);

                return Emitted::value('!' . $this->wrap($test, Prec::NOT), Type::bool(), Prec::NOT);

            case 'and':
            case 'or':
                $left = $this->patternTest($p->operands[0], $subject);
                $right = $this->patternTest($p->operands[1], $subject);

                return $p->kind === 'and'
                    ? $this->infix('&&', $left, $right, Prec::AND, Type::bool())
                    : $this->infix('||', $left, $right, Prec::OR, Type::bool());

            case 'relational':
                $s = $subject();
                $bound = $this->expr($p->expression(), $s->type);

                // (A decimal, a DateTime: by the type's own comparison.)
                return $this->operatorMethod((string) $p->operator, $s, $bound, $p) ?? $this->infix((string) $p->operator, $s, $bound, Prec::REL, Type::bool());

            case 'type':
                return $this->typeTest($this->resolveType($p->typeRef()), $subject(), $p->designation, $p);

            case 'property':
                return $this->propertyPatternTest($p, $subject);

            case 'positional':
                return $this->positionalPatternTest($p, $subject);

            case 'list':
                return $this->listPatternTest($p, $subject);

            case 'slice':
                throw $this->error('SP8980', 'Slice patterns may only be used once and directly inside a list pattern.', $p);

            case 'constant':
                if ($p->expr instanceof NameExpr && $this->scope->lookup($p->expr->name) === null && isset($this->typeParamsInScope()[$p->expr->name])) {
                    return $this->typeTest($this->typeParamsInScope()[$p->expr->name], $subject(), null);
                }
                $library = $this->patternLibraryType($p->expr);
                if ($library !== null) {
                    return $this->typeTest($library, $subject(), null);
                }
                if ($this->patternExprIsType($p->expr)) {
                    return $this->typeTest($this->target($p->expression())->type, $subject(), null);
                }
                $s = $subject();
                $value = $this->expr($p->expression(), $s->type);
                if ($value->type->isNull()) {
                    return $this->infix('===', $s, $value, Prec::EQ, Type::bool());
                }
                if ($this->isNaNConstant($p->expression())) {
                    // x is double.NaN matches a NaN, though NaN == NaN is false.
                    return Emitted::value($s->type->isFloat() && !$s->type->nullable ? "\\is_nan({$s->code})" : $this->runtime('Op') . "::isNaN({$s->code})", Type::bool());
                }

                return $this->operatorMethod('==', $s, $value, $p) ?? $this->equality(true, $s, $value);
        }

        throw $this->error('SP1010', "Unsupported pattern '{$p->kind}'", $p);
    }

    /**
     * "Laptop { RamGb: >= 16, Name: var n } l": a type (or non-null) test, then each member
     * matched against its subpattern.
     *
     * @param callable(): Emitted $subject
     */
    private function propertyPatternTest(Pattern $p, callable $subject): Emitted
    {
        $first = $subject();
        if ($p->type !== null) {
            $type = $this->resolveType($p->type);
            $test = $this->typeTest($type, $first, $p->designation, $p);
        } else {
            $type = $first->type->withNullable(false);
            if ($p->designation !== null && $p->designation !== '_') {
                $this->declarePatternVariable($p->designation, $type, $p);
                $test = Emitted::value("(\${$p->designation} = {$first->code}) !== null", Type::bool(), Prec::EQ);
            } else {
                $test = $this->infix('!==', $first, Emitted::value('null', Type::null()), Prec::EQ, Type::bool());
            }
        }

        foreach ($p->operands as $i => $subpattern) {
            $receiver = Emitted::value($subject()->code, $type);
            $access = (new MemberAccessExpr(new NameExpr('_', []), $p->members[$i], false, []))->at($p->memberNodes[$i] ?? $subpattern);
            if ($type->isObject() && $this->extensionPropertyAccess($receiver, $access) === null) {
                throw $this->error('SP0117', "'object' does not contain a definition for '{$p->members[$i]}'", $access);
            }
            try {
                $member = $this->valueOf($this->instanceMember($receiver, $access), $access);
            } catch (\SharpPhp\Compiler\CompileError $error) {
                // (A pattern names no extension method: C#'s CS0117, not CS1061.)
                if ($error->diagnostic->code !== 'SP1061') {
                    throw $error;
                }
                throw $this->error('SP0117', "'{$type->display()}' does not contain a definition for '{$p->members[$i]}'", $access);
            }
            $test = $this->infix('&&', $test, $this->patternCondition($subpattern, $member, $subpattern), Prec::AND, Type::bool());
        }

        return $test;
    }

    /**
     * "(0, var y)" and "Point(0, _) p": the elements of a tuple, the positional properties of a record, or what
     * Deconstruct() gives, each matched against its subpattern.
     *
     * @param callable(): Emitted $subject
     */
    private function positionalPatternTest(Pattern $p, callable $subject): Emitted
    {
        $first = $subject();
        if ($p->type !== null) {
            $type = $this->resolveType($p->type);
            $test = $this->typeTest($type, $first, $p->designation, $p);
        } else {
            $type = $first->type->withNullable(false);
            if ($p->designation !== null && $p->designation !== '_') {
                $this->declarePatternVariable($p->designation, $type, $p);
                $test = Emitted::value("(\${$p->designation} = {$first->code}) !== null", Type::bool(), Prec::EQ);
            } else {
                $test = $this->infix('!==', $first, Emitted::value('null', Type::null()), Prec::EQ, Type::bool());
            }
        }
        if ($type->isUnknown()) {
            // An object: a tuple of that many elements.
            $tuple = $this->classRef(Type::TUPLE_CLASS);
            $code = $subject()->code;
            $test = Emitted::value("$code instanceof $tuple && \\count({$code}->items) === " . count($p->operands), Type::bool(), Prec::AND);
            $type = Type::tuple(array_fill(0, count($p->operands), Type::mixed()));
        }
        $receiver = Emitted::value($subject()->code, $type);
        [$setup, $members] = $this->parts($receiver, $p->members, $p);
        if ($setup !== null) {
            $test = $this->infix('&&', $test, Emitted::value("($setup ?? true)", Type::bool()), Prec::AND, Type::bool());
        }
        foreach ($p->operands as $i => $subpattern) {
            $test = $this->infix('&&', $test, $this->patternCondition($subpattern, $members[$i], $subpattern), Prec::AND, Type::bool());
        }

        return $test;
    }

    /**
     * "[1, _, .., var last]" of an array, a list or a string: its length, then its elements; a slice ("..rest") is what
     * the others leave.
     *
     * @param callable(): Emitted $subject
     */
    private function listPatternTest(Pattern $p, callable $subject): Emitted
    {
        $first = $subject();
        $type = $first->type->withNullable(false);
        $symbol = $this->symbolForType($type);
        $isText = $type->isString();
        if (!$isText && $type->kind !== 'array' && !$this->isList($type) && ($symbol === null || $this->indexersOf($symbol) === [])) {
            throw $this->error('SP8985', "List patterns may not be used for a value of type '{$type->display()}'. No suitable 'Length' or 'Count' property was found.", $p);
        }
        $test = $this->infix('!==', $first, Emitted::value('null', Type::null()), Prec::EQ, Type::bool());
        if ($p->designation !== null && $p->designation !== '_') {
            $this->declarePatternVariable($p->designation, $type, $p);
            $test = Emitted::value("(\${$p->designation} = {$first->code}) !== null", Type::bool(), Prec::EQ);
        }
        $code = $subject()->code;
        $items = $type->isArray() ? "{$code}->items" : $code;
        $length = $isText ? "\\mb_strlen($code)" : "\\count($items)";
        $slice = null;
        foreach ($p->operands as $i => $operand) {
            $slice = $operand->kind === 'slice' ? $i : $slice;
        }
        $fixed = count($p->operands) - ($slice === null ? 0 : 1);
        $test = $this->infix('&&', $test, Emitted::value("$length " . ($slice === null ? '===' : '>=') . " $fixed", Type::bool(), $slice === null ? Prec::EQ : Prec::REL), Prec::AND, Type::bool());
        $element = $isText ? Type::char() : ($type->kind === 'array' || $symbol === null ? $type->element() : $this->elementTypeOf($type));
        foreach ($p->operands as $i => $operand) {
            if ($i === $slice) {
                if ($operand->operands === []) {
                    continue;
                }
                $after = $fixed - $i;
                $rest = $this->runtime('Op') . "::slice($items, $i, false, $after, true)";
                $part = match (true) {
                    $isText => Emitted::value($rest, Type::string()),
                    $type->isArray() => $this->newArray($rest, $element),
                    $this->isList($type) && $symbol !== null => Emitted::value("{$code}->getRange($i, $length - $fixed)", $type),
                    default => Emitted::value($rest, $type),
                };
                $test = $this->infix('&&', $test, $this->patternCondition($operand->operands[0], $part, $operand), Prec::AND, Type::bool());
                continue;
            }
            $fromEnd = $slice !== null && $i > $slice ? count($p->operands) - $i : null;
            $index = $fromEnd === null ? (string) $i : "$length - $fromEnd";
            $member = match (true) {
                $isText => $this->runtime('System\\String_') . "::at($code, $index)",
                default => "{$items}[$index]",
            };
            $test = $this->infix('&&', $test, $this->patternCondition($operand, Emitted::value($member, $element), $operand), Prec::AND, Type::bool());
        }

        return $test;
    }

    /**
     * A pattern's variable (o is string s): C#'s CS0136 when a block around it declares the name, also further on
     * ({ if (o is string s) ... } string s = "";).
     */
    private function declarePatternVariable(string $name, Type $type, ?Node $at): void
    {
        if ($at !== null && $this->scope->hidesEnclosing($name)) {
            throw $this->error('SP0136', "A local or parameter named '$name' cannot be declared in this scope because that name is used in an enclosing local scope to define a local or parameter", $this->nameAt($at));
        }
        $this->scope->declare($name, $type);
    }

    /**
     * The test of a type pattern or `is T`: `\is_int()`, `\is_float()`, `\is_string()`, `\is_bool()`, `\is_array()`,
     * TypeCheck::matches() for a char, `instanceof` for a class, a delegate (\Closure) or a type parameter with a class
     * constraint, `\is_iterable()` or Op::isCollection() for a collection interface, `!== null` for anything else
     * (object). A designation is declared and assigned in the test: `o is int n` => `\is_int($n = $o)`.
     */
    private function typeTest(Type $type, Emitted $subject, ?string $designation, ?Node $at = null): Emitted
    {
        $operand = $subject->code;
        $wrapped = $this->wrap($subject, Prec::ATOM);
        if ($designation !== null && $designation !== '_') {
            $this->declarePatternVariable($designation, $type->withNullable(false), $at);
            // o is Point p: p is a copy of the struct in o.
            $source = $this->isMutableStruct($type->withNullable(false)) ? $this->runtime('Op') . "::unboxed({$subject->code})" : $subject->code;
            $operand = "\$$designation = $source";
            $wrapped = "(\$$designation = $source)";
        }

        return match ($type->kind) {
            // A string is an IEnumerable<char>.
            // (A string is an IEnumerable too, of System.Collections, and no ICollection.)
            'iterable' => match (true) {
                $type->isNonGeneric() && $type->collectionInterface() === 'IEnumerable' => Emitted::value($this->runtime('TypeCheck') . "::isEnumerable($operand)", Type::bool()),
                $type->collectionInterface() === 'IEnumerable' => Emitted::value($type->element()->isChar() ? $this->runtime('TypeCheck') . "::isChars($operand)" : "\\is_iterable($operand)", Type::bool()),
                default => Emitted::value($this->runtime('Op') . "::isCollection($operand, '" . ($type->isNonGeneric() ? 'Collections.' : '') . "{$type->collectionInterface()}')", Type::bool()),
            },
            'int', 'float', 'string', 'bool' => Emitted::value("\\is_{$type->kind}($operand)", Type::bool()),
            'array' => Emitted::value($type->isPhpArray() ? "\\is_array($operand)" : $this->runtime('TypeCheck') . "::matches($operand, " . PhpLiteral::string($type->runtimeSpec()) . ')', Type::bool()),
            'char' => Emitted::value($this->runtime('TypeCheck') . "::matches($operand, 'char')", Type::bool()),
            'closure' => Emitted::value("$wrapped instanceof \\Closure", Type::bool(), Prec::INSTANCEOF),
            // o is IComparable: a string, a number or a bool is one too, as in .NET.
            // o is Enum: a PHP enum or an enum that is a class.
            'class' => $type->class === Type::ENUM_CLASS
                ? Emitted::value($this->runtime('TypeCheck') . "::matches($operand, " . $this->classRef(Type::ENUM_CLASS) . '::class)', Type::bool())
                // o is Color: a member, or a number that no member has where the enum holds numbers (an EnumNumber).
                : ($this->canHoldNumbers($this->symbols->find((string) $type->class))
                ? Emitted::value(EnumNumbers::markTest(
                    (string) $type->class,
                    "$wrapped instanceof " . $this->classRef((string) $type->class),
                    '\\SharpPhp\\Runtime\\TypeCheck' . "::matches($operand, " . $this->classRef((string) $type->class) . '::class)',
                ), Type::bool(), Prec::INSTANCEOF)
                : (in_array(ltrim((string) $type->class, '\\'), \SharpPhp\Runtime\TypeCheck::PRIMITIVE_INTERFACES, true) || str_starts_with(ltrim((string) $type->class, '\\'), \SharpPhp\Semantics\Names::RUNTIME_NAMESPACE . '\\System\\Numerics\\I')
                ? Emitted::value($this->runtime('TypeCheck') . "::isInterface($operand, " . $this->classRef((string) $type->class) . '::class' . (isset($type->args[0]) ? ', ' . PhpLiteral::string($type->args[0]->runtimeSpec()) : '') . ')', Type::bool())
                : Emitted::value("$wrapped instanceof " . $this->classRef((string) $type->class), Type::bool(), Prec::INSTANCEOF))),
            'typeparam' => ($reified = $this->reifiedParam((string) $type->param)) !== null
                ? Emitted::value($this->runtime('TypeCheck') . "::isType($operand, $reified)", Type::bool())
                : ($type->class !== null
                ? Emitted::value("$wrapped instanceof " . $this->classRef($type->class), Type::bool(), Prec::INSTANCEOF)
                : Emitted::value("$wrapped !== null", Type::bool(), Prec::EQ)),
            default => Emitted::value("$wrapped !== null", Type::bool(), Prec::EQ),
        };
    }

    /**
     * A constant pattern that names a type of .NET that is no class to the compiler: "o is System.Collections.IEnumerable",
     * "o is IList", "o is Int32".
     */
    private function patternLibraryType(?Expr $expr): ?Type
    {
        $parts = [];
        for ($e = $expr; $e instanceof MemberAccessExpr && $e->typeArgs === [] && !$e->nullConditional; $e = $e->target) {
            array_unshift($parts, $e->name);
        }
        if (!$e instanceof NameExpr || $e->typeArgs !== [] || $this->scope->lookup($e->name) !== null) {
            return null;
        }
        array_unshift($parts, $e->name);
        try {
            $type = $this->resolveType((new TypeRef(implode('.', $parts), [], false))->at($expr));
        } catch (CompileError) {
            return null;
        }

        return $type->isClass() ? null : $type;
    }

    /** Whether a constant pattern like "Circle" actually names a type. */
    private function patternExprIsType(?Expr $expr): bool
    {
        if ($this->patternLibraryType($expr) !== null) {
            return true;
        }
        if (!($expr instanceof NameExpr || $expr instanceof MemberAccessExpr || $expr instanceof PredefinedTypeExpr)) {
            return false;
        }
        if ($expr instanceof NameExpr && $this->scope->lookup($expr->name) !== null) {
            return false;
        }
        try {
            return $this->target($expr)->kind === 'type';
        } catch (CompileError) {
            return false;
        }
    }

    /**
     * A switch expression as PHP's match: with only constant patterns and discards, `match ($x) { 1 => 'one',
     * default => '?' }`; otherwise `match (true)` with each arm's pattern condition and when clause, a subject that is
     * not simple evaluated once into a temporary: `[$t = subject, match (true) { ... }][1]`. The
     * type is the arms' types unified; arms that throw do not count.
     */
    private function switchExpr(SwitchExpr $e, ?Type $expected): Emitted
    {
        $subject = $this->expr($e->subject);

        $simple = true;
        foreach ($e->arms as $arm) {
            if ($arm->when !== null || ($arm->pattern->kind !== 'discard' && !$this->isConstantPattern($arm->pattern))) {
                $simple = false;
            }
        }

        $iife = null;
        if (!$simple && !$subject->isSimple()) {
            $iife = $this->temp($e);
            $original = $subject;
            $subject = Emitted::value($iife, $subject->type);
        }

        $arms = [];
        $types = [];
        foreach ($e->arms as $arm) {
            // An arm's pattern variables are its own (string s => s, _ => s is CS0103).
            [$key, $result] = $this->inScope(function () use ($arm, $simple, $subject, $expected): array {
                if ($simple) {
                    $key = $arm->pattern->kind === 'discard' ? 'default' : $this->expr($arm->pattern->expression(), $subject->type)->code;
                } elseif ($arm->pattern->kind === 'discard' && $arm->when === null) {
                    $key = 'default';
                } else {
                    $condition = $this->patternCondition($arm->pattern, $subject, $arm);
                    if ($arm->when !== null) {
                        $condition = $this->infix('&&', $condition, $this->expr($arm->when, Type::bool()), Prec::AND, Type::bool());
                    }
                    $key = $condition->code;
                }

                return [$key, $this->expr($arm->result, $expected)];
            });
            if (!str_starts_with($result->code, 'throw ')) {
                $types[] = $result->type;
            }
            $arms[] = "$key => {$result->code}";
        }

        $type = array_shift($types) ?? Type::mixed();
        foreach ($types as $other) {
            $type = $this->unify($type, $other);
        }

        $body = " {\n    " . implode(",\n    ", $arms) . ",\n}";
        if ($simple) {
            return Emitted::value("match ({$subject->code})" . $body, $type, Prec::MATCH);
        }
        if ($iife !== null) {
            // Not in a closure: an arm may assign the variables around it (1 => total += i).
            return Emitted::value("[$iife = {$original->code}, match (true)$body][1]", $type);
        }

        return Emitted::value('match (true)' . $body, $type, Prec::MATCH);
    }
}
