<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\CodeWriter;
use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\EmittedExpr;
use SharpPhp\CodeGen\FunctionContext;
use SharpPhp\CodeGen\LambdaContext;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Syntax\Argument;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\AnonymousObjectExpr;
use SharpPhp\Syntax\AwaitExpr;
use SharpPhp\Syntax\ArrayCreationExpr;
use SharpPhp\Syntax\AsExpr;
use SharpPhp\Syntax\AssignExpr;
use SharpPhp\Syntax\BaseExpr;
use SharpPhp\Syntax\BinaryExpr;
use SharpPhp\Syntax\Block;
use SharpPhp\Syntax\CastExpr;
use SharpPhp\Syntax\CollectionExpr;
use SharpPhp\Syntax\ConditionalExpr;
use SharpPhp\Syntax\DeclarationExpr;
use SharpPhp\Syntax\DefaultExpr;
use SharpPhp\Syntax\ElementAccessExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\InitializerItem;
use SharpPhp\Syntax\InterpolatedStringExpr;
use SharpPhp\Syntax\InterpolationHole;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\IsPatternExpr;
use SharpPhp\Syntax\LambdaExpr;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\NameOfExpr;
use SharpPhp\Syntax\NewExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\PredefinedTypeExpr;
use SharpPhp\Syntax\SpreadExpr;
use SharpPhp\Syntax\SwitchExpr;
use SharpPhp\Syntax\ThisExpr;
use SharpPhp\Syntax\ThrowExpr;
use SharpPhp\Syntax\TypeOfExpr;
use SharpPhp\Syntax\CheckedExpr;
use SharpPhp\Syntax\TupleExpr;
use SharpPhp\Syntax\TypeRef;
use SharpPhp\Syntax\UnaryExpr;
use SharpPhp\Syntax\WithExpr;

/**
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsExpressions
{
    /** Runtime collections that are made of the elements of a collection initializer, not filled with Add(). */
    private const MADE_OF_ELEMENTS = ['List_', 'HashSet', 'SortedSet'];

    private function expr(Expr $e, ?Type $expected = null): Emitted
    {
        $result = $this->exprOf($e, $expected);

        // Implicit numeric conversion of char (int i = 'a'; Math.Max(c, 10)).
        if ($expected !== null && $expected->isNumeric() && $result->type->isChar() && !$result->type->nullable) {
            return $this->charToInt($result);
        }

        return $result;
    }

    /**
     * The PHP code and type of an expression, by its syntax kind (expr() adds the implicit char to number conversion);
     * a member access, call or element access with a ?. in its chain goes through conditionalAccess() first.
     * $expected is the target type, used by literals, lambdas, new(), default, array creation, conditional, switch and
     * collection expressions. SP0175 (base), SP0119 (a type keyword), SP8185 (a declaration), SP1010 for the rest.
     */
    private function exprOf(Expr $e, ?Type $expected): Emitted
    {
        if (($e instanceof MemberAccessExpr || $e instanceof InvocationExpr || $e instanceof ElementAccessExpr)
            && ($guarded = $this->conditionalAccess($e, $expected)) !== null) {
            return $guarded;
        }

        return match (true) {
            $e instanceof EmittedExpr => $e->value,
            $e instanceof LiteralExpr => $this->literal($e, $expected),
            $e instanceof InterpolatedStringExpr => $this->formattable($e, $expected) ?? $this->interpolatedString($e),
            $e instanceof NameExpr => $this->valueOf($this->name($e, 'value'), $e),
            $e instanceof MemberAccessExpr => $this->valueOf($this->memberAccess($e, 'value'), $e),
            $e instanceof InvocationExpr => $this->invocation($e),
            $e instanceof ElementAccessExpr => $this->elementAccess($e),
            $e instanceof UnaryExpr => $this->unary($e),
            $e instanceof BinaryExpr => $this->binary($e, $expected),
            $e instanceof AssignExpr => $this->assignment($e),
            $e instanceof ConditionalExpr => $this->conditional($e, $expected),
            $e instanceof IsPatternExpr => $this->isPatternExpr($e),
            $e instanceof AsExpr => $this->asExpr($e),
            $e instanceof CastExpr => $this->cast($e),
            $e instanceof NewExpr => $this->newExpr($e, $expected),
            $e instanceof AnonymousObjectExpr => $this->anonymousObject($e),
            $e instanceof AwaitExpr => $this->awaitExpr($e),
            $e instanceof ArrayCreationExpr => $this->arrayCreation($e, $expected),
            $e instanceof TupleExpr => $this->tuple($e, $expected),
            $e instanceof \SharpPhp\Syntax\RangeExpr => $this->rangeValue($e),
            $e instanceof \SharpPhp\Syntax\StackAllocExpr => $this->spanOf($this->expr($e->array), 'Span'),
            $e instanceof CheckedExpr => $this->withOverflow($e->checked, fn (): Emitted => $this->expr($e->expr, $expected)),
            $e instanceof CollectionExpr => $this->collectionExpr($e, $expected),
            $e instanceof LambdaExpr => $this->lambda($e, $expected),
            $e instanceof ThisExpr => $this->thisExpr($e),
            $e instanceof TypeOfExpr => $this->typeOf($e),
            $e instanceof NameOfExpr => $this->nameOf($e),
            $e instanceof DefaultExpr => $this->defaultValue($e->type !== null ? $this->resolveType($e->type) : $expected),
            $e instanceof SwitchExpr => $this->switchExpr($e, $expected),
            $e instanceof WithExpr => $this->withExpr($e),
            $e instanceof ThrowExpr => Emitted::value('throw ' . $this->thrown($this->expr($e->value), $e->value)->code, Type::mixed(), Prec::LOWEST),
            $e instanceof BaseExpr => throw $this->error('SP0175', "Use of keyword 'base' is not valid in this context", $e),
            $e instanceof PredefinedTypeExpr => throw $this->error('SP0119', "'{$e->keyword}' is a type, which is not valid in the given context", $e),
            $e instanceof DeclarationExpr => throw $this->error('SP8185', 'A declaration is not allowed in this context', $e),
            default => throw $this->error('SP1010', 'Unsupported expression', $e),
        };
    }

    /**
     * A ?. chain as C# evaluates it: a?.B.C() is null when a is null, and a.B.C() otherwise, the rest of the
     * chain being skipped. Each access is emitted on the one before it, so a guard on a?.B alone would hand
     * null on to .C(), and to the helpers that stand for members (String_::ToUpper(null), Ext::Twice(null),
     * \count(null)): $a === null ? null : Ext::Twice(\mb_strlen($a)) instead (see splitConditional()).
     * Null when the chain has no ?. before its last access (a?.B is guarded by nullSafe()).
     */
    private function conditionalAccess(MemberAccessExpr|InvocationExpr|ElementAccessExpr $e, ?Type $expected): ?Emitted
    {
        $split = $this->splitConditional($e, includeTop: false, write: false);
        if ($split === null) {
            return null;
        }
        [$guard, $plain] = $split;
        $rest = $this->exprOf($plain, $expected);

        return Emitted::value("$guard ? null : " . $this->wrap($rest, Prec::TERNARY + 1), $rest->type->withNullable(), Prec::TERNARY);
    }

    /** Whether a chain of accesses and calls has a ?. in it: n?.Count, n?.Items[0], n?.Next.Count. */
    private static function hasConditionalAccess(Expr $e): bool
    {
        while ($e instanceof MemberAccessExpr || $e instanceof InvocationExpr || $e instanceof ElementAccessExpr) {
            if (!$e instanceof InvocationExpr && $e->nullConditional) {
                return true;
            }
            $e = $e instanceof InvocationExpr ? $e->callee : $e->target;
        }

        return false;
    }

    /**
     * Splits a ?. chain at its first ?.: the receiver of that access is evaluated once, and the chain is built
     * again on its value, known not to be null, with that access made plain. Further ?. in the rest are split
     * in turn when it is emitted. Gives the PHP condition under which the whole chain is null ("$a === null")
     * and the chain built again; null when the chain has no ?. (none below its top, unless $includeTop).
     *
     * @param bool $write the chain is assigned to: an array receiver is written in place, not through a copy
     * @return array{string, MemberAccessExpr|InvocationExpr|ElementAccessExpr}|null
     */
    private function splitConditional(MemberAccessExpr|InvocationExpr|ElementAccessExpr $e, bool $includeTop, bool $write): ?array
    {
        // The links of the chain from $e down (targets of accesses, callees of calls), and the first ?. in it.
        $links = [];
        $first = null;
        for ($node = $e; $node instanceof MemberAccessExpr || $node instanceof InvocationExpr || $node instanceof ElementAccessExpr;
            $node = $node instanceof InvocationExpr ? $node->callee : $node->target) {
            if ($node->parenthesized && $links !== []) {
                break; // (a?.b).c: the chain ends at the parenthesis
            }
            $links[] = $node;
            if (!$node instanceof InvocationExpr && $node->nullConditional) {
                $first = count($links) - 1;
            }
        }
        if ($first === null || ($first === 0 && !$includeTop) || $this->fn === null) {
            return null;
        }
        $conditional = $links[$first];
        assert(!$conditional instanceof InvocationExpr);
        $receiver = $this->expr($conditional->target);
        $known = $receiver->type->withNullable(false);
        if ($receiver->isSimple() || ($write && $receiver->type->isPhpArray() && $receiver->isRepeatablePath())) {
            $guard = "{$receiver->code} === null";
            $value = new Emitted($receiver->code, $known, $receiver->prec, local: $receiver->local);
        } else {
            $temp = $this->currentFunction()->temp();
            $guard = "($temp = {$receiver->code}) === null";
            $value = Emitted::value($temp, $known);
        }

        $node = (new EmittedExpr($value))->at($conditional->target);
        $node = $conditional instanceof MemberAccessExpr
            ? new MemberAccessExpr($node, $conditional->name, false, $conditional->typeArgs)
            : new ElementAccessExpr($node, $conditional->indexes, false);
        $node->at($conditional);
        for ($i = $first - 1; $i >= 0; $i--) {
            $link = $links[$i];
            $node = match (true) {
                $link instanceof InvocationExpr => new InvocationExpr($node, $link->args),
                $link instanceof MemberAccessExpr => new MemberAccessExpr($node, $link->name, $link->nullConditional, $link->typeArgs),
                default => new ElementAccessExpr($node, $link->indexes, $link->nullConditional),
            };
            $node->at($link);
        }

        return [$guard, $node];
    }

    // ------------------------------------------------------------------
    // Literals and strings
    // ------------------------------------------------------------------

    private function literal(LiteralExpr $e, ?Type $expected): Emitted
    {
        return match ($e->kind) {
            'int' => $expected !== null && $expected->isFloat()
                // An int constant where a float type is wanted: that type's value (16777217 as a float is 16777216).
                ? Emitted::value(self::phpFloat($expected->floatingName() === 'float' ? (float) \SharpPhp\Runtime\Op::single($e->floatValue()) : $e->floatValue()), $expected->floatingName() === Type::UNSIZED ? Type::float() : Type::floating($expected->floatingName()))
                : new Emitted((string) $e->intValue(), Type::integral($e->integral), intValue: $e->intValue()),
            // 1.5 is a double, 1.5f a float (single precision), 1.5m a decimal.
            'float' => $e->floating === 'decimal'
                ? Emitted::value($this->classRef(Type::DECIMAL_CLASS) . '::lit(' . self::phpString($e->digits ?? \SharpPhp\Runtime\Op::shortest($e->floatValue())) . ')', Type::decimal())
                : Emitted::value(self::phpFloat($e->floating === 'float' ? (float) \SharpPhp\Runtime\Op::single($e->floatValue()) : $e->floatValue()), Type::floating($e->floating)),
            'string' => Emitted::value(self::phpString($e->stringValue()), Type::string()),
            'char' => new Emitted(self::phpString($e->stringValue()), Type::char(), intValue: mb_ord($e->stringValue())),
            'bool' => Emitted::value($e->value ? 'true' : 'false', Type::bool()),
            default => Emitted::value('null', Type::null()),
        };
    }

    /** FormattableString f = $"{a}": the format and the values. */
    private function formattable(InterpolatedStringExpr $e, ?Type $expected): ?Emitted
    {
        $class = Names::RUNTIME_NAMESPACE . '\\System\\FormattableString';
        if ($expected === null || !$expected->isClass() || !in_array($expected->class, [$class, Names::RUNTIME_NAMESPACE . '\\System\\IFormattable'], true)) {
            return null;
        }
        $format = '';
        $values = [];
        foreach ($e->parts as $part) {
            if (is_string($part)) {
                $format .= str_replace(['{', '}'], ['{{', '}}'], $part);
                continue;
            }
            $format .= '{' . count($values) . ($part->alignment !== null ? ',' . $part->alignment : '') . ($part->format !== null ? ':' . $part->format : '') . '}';
            $values[] = $this->typedNumbers($this->expr($part->expr), false, true)->code;
        }

        return Emitted::value('new ' . $this->classRef($class) . '(' . self::phpString($format) . ', [' . implode(', ', $values) . '])', Type::class($class));
    }

    /**
     * An interpolated string as a concatenation:
     * `$"Hi {name}: {n:F2}"` => `'Hi ' . $name . ': ' . Op::format($n, 'F2')`. Each hole is written as C# writes
     * its value (asString()), with a format through Op::format() and an alignment through Op::align(). No parts
     * give '', and a single part is returned as it is.
     */
    private function interpolatedString(InterpolatedStringExpr $e): Emitted
    {
        $parts = [];
        foreach ($e->parts as $part) {
            if (is_string($part)) {
                if ($part !== '') {
                    $parts[] = Emitted::value(self::phpString($part), Type::string());
                }
                continue;
            }
            $parts[] = $this->interpolationHole($part);
        }

        if ($parts === []) {
            return Emitted::value("''", Type::string());
        }
        if (count($parts) === 1) {
            // $"{n}" is a string, whatever n is.
            return $parts[0]->type->isString() || $parts[0]->type->isChar()
                ? new Emitted($parts[0]->code, Type::string(), $parts[0]->prec)
                : Emitted::value('(string) ' . $this->wrap($parts[0], Prec::UNARY), Type::string(), Prec::UNARY);
        }

        $code = [];
        foreach ($parts as $i => $part) {
            $code[] = $this->wrap($part, $i === 0 ? Prec::CONCAT : Prec::CONCAT + 1);
        }

        return Emitted::value(implode(' . ', $code), Type::string(), Prec::CONCAT);
    }

    private function interpolationHole(InterpolationHole $hole): Emitted
    {
        $value = $this->expr($hole->expr);
        // {b:X2} writes the bits of an sbyte, a short, a long or a ulong ((sbyte)-1 is FF).
        $integral = $value->type->isInt() && in_array($value->type->integralName(), ['sbyte', 'short', 'long', 'ulong'], true);
        $text = $hole->format !== null
            ? Emitted::value($this->runtime('Op') . '::' . ($value->type->kind !== 'float' ? ($integral ? 'formatInteger' : 'format') : match ($value->type->floatingName()) {
                'decimal' => 'formatDecimal',
                'float' => 'formatSingle',
                default => 'format',
            }) . '(' . $value->code . ', ' . ($integral ? "'{$value->type->integralName()}', " : '') . self::phpString($hole->format) . ')', Type::string())
            : $this->asString($value);
        if ($hole->alignment === null) {
            return $text;
        }

        return Emitted::value($this->runtime('Op') . '::align(' . $text->code . ', ' . $hole->alignment . ')', Type::string());
    }

    /**
     * The type of arithmetic with a double, float or decimal operand, as C#'s numeric promotion: double
     * when one is a double, else float when one is a float, decimal with integers. A decimal with a double
     * or a float is CS0019 (there is no implicit conversion between them).
     */
    private function promotedFloating(Type $l, Type $r, string $op, \SharpPhp\Syntax\Node $at): Type
    {
        $names = [$l->isFloat() ? $l->floatingName() : 'integral', $r->isFloat() ? $r->floatingName() : 'integral'];
        if (in_array('decimal', $names, true) && (in_array('double', $names, true) || in_array('float', $names, true))
            && $l->isNumeric() && $r->isNumeric()) {
            throw $this->error('SP0019', "Operator '$op' cannot be applied to operands of type '{$l->describe()}' and '{$r->describe()}'", $at);
        }
        foreach (['decimal', 'double', Type::UNSIZED, 'float'] as $name) {
            if (in_array($name, $names, true)) {
                return $name === Type::UNSIZED ? Type::float() : Type::floating($name);
            }
        }

        return Type::float();
    }

    /**
     * The kind of operand C#'s operator rules look at, when the compiler knows the type: number, char,
     * bool, string, enum, struct (a value type: DateTime, a struct of the program), class (a class, a
     * record, an array) or null. Null (not checked) for object, dynamic, type parameters, delegates,
     * interfaces, anonymous types and values of PHP code of unknown type.
     */
    private function operandKind(Type $type): ?string
    {
        $plain = $type->withNullable(false);
        if ($plain->kind === 'class' && !$plain->isAnonymous()) {
            $symbol = $this->symbols->symbolForType($plain);

            return match (true) {
                $symbol === null || $symbol->isInterface() || $symbol->kind === 'delegate' => null,
                $symbol->isEnum() => 'enum',
                $symbol->isStruct => 'struct',
                default => 'class',
            };
        }

        return match (true) {
            $plain->isNull() => 'null',
            $plain->isNumeric() => 'number',
            $plain->isChar() => 'char',
            $plain->isBool() => 'bool',
            $plain->isString() => 'string',
            $plain->kind === 'array' && !$plain->isPhpArray() => 'class',
            default => null,
        };
    }

    /**
     * C#'s CS0019: a binary operator that is not defined for its operands (true + 1, "a" * 2, "a" < "b",
     * E1.A == E2.A, date == "x", 5 ?? 0), when the compiler knows both types (see operandKind()).
     * Operators that a class defines (DateTime - DateTime) are found before.
     */
    private function checkBinaryOperands(string $op, Emitted $l, Emitted $r, \SharpPhp\Syntax\Node $at): void
    {
        if (($op === '==' || $op === '!=') && $l->type->isTuple() && $r->type->isTuple() && count($l->type->args) === count($r->type->args)) {
            return;
        }
        $a = $this->operandKind($l->type);
        $b = $this->operandKind($r->type);
        if ($op === '??') {
            // The left operand must be able to be null: not an int, a bool, an enum or a struct.
            if (in_array($a, ['number', 'char', 'bool', 'enum', 'struct'], true) && !$l->type->nullable && $b !== null) {
                throw $this->error('SP0019', "Operator '??' cannot be applied to operands of type '{$l->type->describe()}' and '{$r->type->describe()}'", $at);
            }

            return;
        }
        if ($a === null || $b === null || $a === 'null' || $b === 'null') {
            return;
        }
        $numeric = static fn (string $kind): bool => $kind === 'number' || $kind === 'char';
        $integral = static fn (Emitted $e): bool => $e->type->isChar() || $e->type->isInt();
        $sameEnum = $a === 'enum' && $b === 'enum' && $l->type->withNullable(false)->equals($r->type->withNullable(false));
        // The constant 0 converts to every enum type: e == 0, e & 0.
        $enumAndZero = ($a === 'enum' && $r->type->isInt() && $r->intValue === 0) || ($b === 'enum' && $l->type->isInt() && $l->intValue === 0);
        $related = static fn (): bool => false;
        if (($a === 'class' || $a === 'struct') && $a === $b) {
            $plainL = $l->type->withNullable(false);
            $plainR = $r->type->withNullable(false);
            $related = fn (): bool => $plainL->equals($plainR) || $this->conversions->isImplicit($plainL, $plainR) || $this->conversions->isImplicit($plainR, $plainL);
        }
        $ok = match ($op) {
            '+' => $a === 'string' || $b === 'string' || ($numeric($a) && $numeric($b))
                || ($a === 'enum' && $integral($r)) || ($b === 'enum' && $integral($l)),
            '-' => ($numeric($a) && $numeric($b)) || $sameEnum || ($a === 'enum' && $integral($r)),
            '*', '/', '%' => $numeric($a) && $numeric($b),
            // The count of a shift converts to int: not a long, a uint or a ulong.
            '<<', '>>', '>>>' => $integral($l) && $integral($r) && !in_array($r->type->withNullable(false)->integralName(), ['long', 'uint', 'ulong'], true),
            '&', '|', '^' => ($integral($l) && $integral($r)) || ($a === 'bool' && $b === 'bool') || $sameEnum || $enumAndZero,
            '&&', '||' => $a === 'bool' && $b === 'bool' && !$l->type->nullable && !$r->type->nullable,
            // Reference types compare when one converts to the other; a struct needs an == of its own.
            '==', '!=' => ($numeric($a) && $numeric($b)) || ($a === $b && in_array($a, ['bool', 'string'], true))
                || $sameEnum || $enumAndZero || ($a === 'class' && $b === 'class' && $related())
                || ($a === 'struct' && $b === 'struct' && $this->isRecordType($l->type->withNullable(false)) && $related()),
            '<', '>', '<=', '>=' => ($numeric($a) && $numeric($b)) || $sameEnum || $enumAndZero,
            default => true,
        };
        if (!$ok) {
            throw $this->error('SP0019', "Operator '$op' cannot be applied to operands of type '{$l->type->describe()}' and '{$r->type->describe()}'", $at);
        }
    }

    /**
     * C#'s arithmetic of enums: e - E.A is the difference of their values (an int), e + 1, 1 + e and e - 1
     * the enum value that many further (PHP's enums have no operators). Null for other operands.
     */
    private function enumArithmetic(string $op, Emitted $l, Emitted $r): ?Emitted
    {
        if (($op !== '+' && $op !== '-') || $l->type->nullable || $r->type->nullable) {
            return null;
        }
        $leftEnum = $this->conversions->isEnum($l->type);
        $rightEnum = $this->conversions->isEnum($r->type);
        $integral = static fn (Emitted $e): bool => $e->type->isInt() || $e->type->isChar();
        if ($leftEnum && $rightEnum && $op === '-') {
            return $this->infix('-', $this->enumValue($l), $this->enumValue($r), Prec::ADD, Type::int());
        }
        if ($leftEnum !== $rightEnum && ($leftEnum ? $integral($r) : $integral($l) && $op === '+')) {
            [$enum, $number] = $leftEnum ? [$l, $this->charToInt($r)] : [$r, $this->charToInt($l)];
            $sum = $leftEnum ? $this->infix($op, $this->enumValue($enum), $number, Prec::ADD, Type::int()) : $this->infix('+', $number, $this->enumValue($enum), Prec::ADD, Type::int());

            return Emitted::value($this->classRef((string) $enum->type->class) . '::from(' . $sum->code . ')', $enum->type->withNullable(false));
        }

        return null;
    }

    /**
     * What a throw statement or expression throws: an exception (C#'s CS0029 for throw "error"; a class
     * of PHP code is PHP's business); throw null throws a NullReferenceException, as in C#.
     */
    private function thrown(Emitted $value, \SharpPhp\Syntax\Node $at): Emitted
    {
        if ($value->type->isNull()) {
            return Emitted::value('new ' . $this->runtime('System\\NullReferenceException') . '()', Type::class(Names::RUNTIME_NAMESPACE . '\\System\\NullReferenceException'));
        }
        $kind = $this->operandKind($value->type);
        $exception = $value->type->kind === 'class' && $this->symbols->isThrowable((string) $value->type->class);
        if ($kind !== null && !$exception) {
            throw $this->error('SP0029', "Cannot implicitly convert type '{$value->type->describe()}' to 'System.Exception'", $at);
        }

        return $value;
    }

    /** C#'s CS0023: a unary operator that is not defined for its operand (-"a", !5, ~1.5, b++ of a bool). */
    private function checkUnaryOperand(string $op, Emitted $operand, \SharpPhp\Syntax\Node $at): void
    {
        $kind = $this->operandKind($operand->type);
        if ($kind === null || $kind === 'null') {
            return;
        }
        $ok = match ($op) {
            '!' => $kind === 'bool',
            '-', '+' => $kind === 'number' || $kind === 'char',
            '~' => ($kind === 'number' && $operand->type->isInt()) || $kind === 'char' || $kind === 'enum',
            '++', '--' => $kind === 'number' || $kind === 'char' || $kind === 'enum',
            default => true,
        };
        if (!$ok) {
            throw $this->error('SP0023', "Operator '$op' cannot be applied to operand of type '{$operand->type->describe()}'", $at);
        }
    }

    /**
     * C#'s lifted operators: with a nullable operand (int?, double?, bool?), arithmetic gives null when an
     * operand is null, and <, >, <=, >= give false (PHP's null + 5 is 5, null < 5 is true). bool?'s & and
     * | are three-valued: null & false is false, null | true is true, else null with a null operand.
     * Null when the operands are not nullable numbers.
     */
    private function liftedOperation(string $op, Emitted $l, Emitted $r, \SharpPhp\Syntax\Node $at): ?Emitted
    {
        $liftable = static fn (Type $t): bool => $t->nullable && ($t->isNumeric() || $t->isBool() || $t->isChar());
        if (!in_array($op, ['+', '-', '*', '/', '%', '&', '|', '^', '<<', '>>', '<', '>', '<=', '>='], true)
            || !($liftable($l->type) || $liftable($r->type)) || $l->type->isString() || $r->type->isString()
            || $l->type->isNull() || $r->type->isNull()) {
            return null;
        }
        $op_ = $this->runtime('Op');
        if (($op === '&' || $op === '|') && $l->type->isBool() && $r->type->isBool()) {
            return Emitted::value("$op_::" . ($op === '&' ? 'boolAnd' : 'boolOr') . "({$l->code}, {$r->code})", Type::bool()->withNullable());
        }
        $comparison = in_array($op, ['<', '>', '<=', '>='], true);
        $simple = static fn (Emitted $e): bool => preg_match('/^(\$[A-Za-z_]\w*|-?\d[\d.eE+-]*)$/', $e->code) === 1;
        if ($simple($l) && $simple($r)) {
            // Inline for variables: ($a === null || $b === null ? null : $a + $b).
            $inner = $this->binaryOperation($op, new Emitted($l->code, $l->type->withNullable(false), Prec::ATOM, intValue: $l->intValue), new Emitted($r->code, $r->type->withNullable(false), Prec::ATOM, intValue: $r->intValue), $at);
            $tests = array_values(array_filter([$l->type->nullable ? $l->code : null, $r->type->nullable ? $r->code : null]));
            if ($comparison) {
                return Emitted::value('(' . implode(' && ', array_map(static fn (string $c): string => "$c !== null", $tests)) . ' && ' . $this->wrap($inner, Prec::AND) . ')', Type::bool());
            }

            return Emitted::value('(' . implode(' || ', array_map(static fn (string $c): string => "$c === null", $tests)) . ' ? null : ' . $this->wrap($inner, Prec::TERNARY + 1) . ')', $inner->type->withNullable());
        }
        if ($this->fn !== null) {
            // Inline, with temporaries: each operand is evaluated once, left to right, and both are
            // evaluated, as in C# (& and | do not short-circuit): (($t1 = a) === null | ($t2 = b) === null
            // ? null : $t1 + $t2).
            $tests = [];
            $plain = [];
            foreach ([$l, $r] as $operand) {
                if (preg_match('/^-?\d[\d.eE+-]*$/', $operand->code) === 1) {
                    $plain[] = new Emitted($operand->code, $operand->type->withNullable(false), Prec::ATOM, intValue: $operand->intValue);
                    continue;
                }
                $temp = $this->currentFunction()->temp();
                $tests[] = "($temp = {$operand->code}) " . ($comparison ? '!==' : '===') . ' null';
                $plain[] = new Emitted($temp, $operand->type->withNullable(false), Prec::ATOM, intValue: $operand->intValue);
            }
            $inner = $this->binaryOperation($op, $plain[0], $plain[1], $at);

            return $comparison
                ? Emitted::value('(' . implode(' & ', $tests) . ' && ' . $this->wrap($inner, Prec::AND) . ')', Type::bool())
                : Emitted::value('(' . implode(' | ', $tests) . ' ? null : ' . $this->wrap($inner, Prec::TERNARY + 1) . ')', $inner->type->withNullable());
        }
        $inner = $this->binaryOperation($op, Emitted::value('$__l', $l->type->withNullable(false)), Emitted::value('$__r', $r->type->withNullable(false)), $at);
        $closure = "static fn (\$__l, \$__r) => {$inner->code}";

        return $comparison
            ? Emitted::value("$op_::liftedTest($closure, {$l->code}, {$r->code})", Type::bool())
            : Emitted::value("$op_::lifted($closure, {$l->code}, {$r->code})", $inner->type->withNullable());
    }

    /**
     * The value of a double or float constant: a literal (1.5, -2e10) or a constant of System.Double or
     * System.Single (NaN, PositiveInfinity, NegativeInfinity, MaxValue, MinValue, Epsilon); null otherwise.
     */
    private function floatingConstant(Emitted $value): ?float
    {
        if (is_numeric($value->code)) {
            return (float) $value->code;
        }
        // Double::NaN, \\SharpPhp\\Runtime\\System\\Single::MaxValue: the runtime's constants.
        if (preg_match('/^\\\\?(?:[\\w\\\\]*\\\\)?(Double|Single)::(NaN|PositiveInfinity|NegativeInfinity|MaxValue|MinValue|Epsilon)$/', $value->code, $m) !== 1) {
            return null;
        }
        return (float) constant(Names::RUNTIME_NAMESPACE . '\\System\\' . $m[1] . '::' . $m[2]);
    }

    /** A float (System.Single) result is rounded to single precision, as C# computes float arithmetic. */
    private function singleRounded(Emitted $value): Emitted
    {
        return $value->type->kind === 'float' && $value->type->floatingName() === 'float'
            ? Emitted::value($this->runtime('Op') . "::single({$value->code})", $value->type)
            : $value;
    }

    /** A method named without a call (list.Count where Count() is meant): PHP's first-class callable syntax. */
    private static function isMethodGroup(Emitted $value): bool
    {
        return $value->type->kind === 'closure' && str_ends_with($value->code, '(...)');
    }

    /**
     * A value as C# writes it as text, for concatenation and interpolation: a string, a char and a non-nullable int
     * as they are; a double, float or decimal through Op::doubleText(), singleText() or decimalText()
     * (0.30000000000000004, 0.3); an array as its .NET type name (System.Int32[]); anything else through Op::str()
     * (true => "True", null => "", an object => its ToString()).
     */
    private function asString(Emitted $value): Emitted
    {
        if (($value->type->isString() || $value->type->isChar()) && !$value->type->nullable) {
            return $value;
        }
        if ($value->type->isInt() && !$value->type->nullable) {
            return $value;
        }
        // A double as .NET Core writes it (0.30000000000000004), a float with its single-precision digits,
        // a decimal (a PHP float too) with 15 significant digits and no exponent: 0.1m + 0.2m is 0.3.
        if ($value->type->kind === 'float') {
            $helper = match ($value->type->floatingName()) {
                'float' => 'singleText',
                'decimal' => 'decimalText',
                default => 'doubleText',
            };

            return Emitted::value($this->runtime('Op') . "::$helper({$value->code})", Type::string());
        }
        // An array as text is its type's name, as in .NET ("System.Int32[]"); PHP knows no element type.
        if ($value->type->isArray()) {
            return Emitted::value($this->runtime('Op') . "::arrayName({$value->code}, " . self::phpString($this->netTypeName($value->type)) . ')', Type::string());
        }

        return Emitted::value($this->runtime('Op') . '::str(' . $value->code . ')', Type::string());
    }

    /**
     * C#'s best common type: the element type all the others convert to implicitly ({ 1, 2.5 } is double,
     * { 1, 2L } long, { "a", null } string); null when there is none or a type is not known.
     *
     * @param list<Type> $types
     */
    private function bestCommonType(array $types): ?Type
    {
        $known = array_values(array_filter($types, static fn (Type $t): bool => !$t->isNull()));
        if ($known === [] || array_filter($known, static fn (Type $t): bool => $t->isUnknown() || $t->kind === 'closure') !== []) {
            return null;
        }
        foreach ($known as $candidate) {
            if ($candidate->isInt() && $candidate->integralName() === Type::UNSIZED) {
                continue; // an integer of PHP code fits any integral type
            }
            $all = true;
            foreach ($types as $t) {
                if (!$this->conversions->isImplicit($t, $candidate)) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                return $candidate;
            }
        }

        return null;
    }

    /** int[][,] is System.Int32[,][] to .NET, whose names put the innermost brackets first. */
    private function netArrayName(Type $type): string
    {
        return $this->netTypeName($type->element()) . '[' . str_repeat(',', $type->rank() - 1) . ']';
    }

    /** The .NET name of a type, as GetType().ToString() gives it: "System.Int32[]", "System.Int64". */
    private function netTypeName(Type $type): string
    {
        $integrals = ['sbyte' => 'SByte', 'byte' => 'Byte', 'short' => 'Int16', 'ushort' => 'UInt16', 'int' => 'Int32', 'uint' => 'UInt32', 'long' => 'Int64', 'ulong' => 'UInt64'];

        return match (true) {
            $type->isArray() => $this->netArrayName($type),
            $type->isInt() => 'System.' . ($integrals[$type->integralName()] ?? 'Int32'),
            $type->isChar() => 'System.Char',
            $type->isString() => 'System.String',
            $type->isBool() => 'System.Boolean',
            $type->kind === 'float' => match ($type->floatingName()) {
                'float' => 'System.Single',
                'decimal' => 'System.Decimal',
                default => 'System.Double',
            },
            $type->isClass() => \SharpPhp\Runtime\TypeName::ofClass((string) $type->class),
            default => 'System.Object',
        } . ($type->nullable && $this->conversions->isValueType($type) && $type->kind !== 'array' ? '' : '');
    }

    // ------------------------------------------------------------------
    // Operators
    // ------------------------------------------------------------------

    /** A char used as a number: its UTF-16 code ('A' => 65). Char literals are folded. */
    private function charToInt(Emitted $value): Emitted
    {
        if (!$value->type->isChar()) {
            return $value;
        }
        // A char's code is a ushort (char converts to ushort, int, long ...; arithmetic promotes it to int).
        if ($value->intValue !== null) {
            return new Emitted((string) $value->intValue, Type::integral('ushort'), intValue: $value->intValue);
        }

        return Emitted::value('\\mb_ord(' . $value->code . ')', Type::integral('ushort'));
    }

    /** An enum used as a number: its underlying value (C# compares enums numerically). */
    private function enumValue(Emitted $value): Emitted
    {
        return $this->conversions->isEnum($value->type)
            ? Emitted::value($this->wrap($value, Prec::ATOM) . '->value', Type::int())
            : $value;
    }

    /** An int converted to a char: (char)66 => 'B'. */
    private function intToChar(Emitted $value): Emitted
    {
        $code = $value->type->isInt() ? $value->code : '(int) ' . $this->wrap($value, Prec::UNARY);

        return Emitted::value('\\mb_chr(' . $code . ')', Type::char());
    }

    /** Statement expression whose value is discarded (x++; in a for iterator, ...). */
    private function effect(Expr $e): string
    {
        $outer = $this->discarded;
        $this->discarded = $e;
        try {
            return $this->expr($e)->code;
        } finally {
            $this->discarded = $outer;
        }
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

    /**
     * Prefix and postfix operators. ++ and -- write the target as C# does: list[i]++ through Op::update(), an enum
     * to its next case (`E::from($e->value + 1)`), a static property through its setter, a char by its code (PHP's
     * 'z'++ is 'aa'), an int? stays null, a byte or short wraps (Op::narrow()); used as a value, a postfix gives the
     * old value. -, +, ~ and ! are checked (SP0023), promoted as in C# (-x of a uint is a long), folded for constants
     * and lifted for nullable operands; -x of a class calls its negation operator. SP1059 for ++ on a ?. chain.
     */
    private function unary(UnaryExpr $e): Emitted
    {
        $op = $e->operator;
        if ($op === '^') {
            return $this->indexValue($e);
        }

        if ($op === '++' || $op === '--') {
            // n?.Count++ is not C# 14's null-conditional assignment, which takes = and compound operators only.
            if (self::hasConditionalAccess($e->operand)) {
                throw $this->error('SP1059', 'The operand of an increment or decrement operator must be a variable, property or indexer', $e);
            }
            $update = $this->collectionElementUpdate($e->operand, $op === '++' ? '+' : '-', null, $e, $e->postfix && $this->discarded !== $e);
            if ($update !== null) {
                return $update;
            }
            if ($e->operand instanceof InvocationExpr && ($call = $this->expr($e->operand))->member?->returnsRef === true) {
                // c.At(0)++, of a method with a ref result.
                $next = $this->binaryOperation($op === '++' ? '+' : '-', new Emitted('$old', $call->type), new Emitted('1', Type::int(), Prec::ATOM, intValue: 1), $e);

                return Emitted::value($this->runtime('Op') . "::change({$call->code}, static fn (mixed \$old): mixed => {$next->code})", $call->type);
            }
            $this->compoundPlace = true;
            try {
                $target = $this->place($e->operand);
            } finally {
                $this->compoundPlace = false;
            }
            if ($e->operand instanceof NameExpr) {
                $this->requireAssigned($e->operand->name, $e->operand);
            }
            $stepped = $this->userStep($op, $target, $e);
            if ($stepped !== null) {
                return $stepped;
            }
            $this->checkUnaryOperand($op, $target, $e);
            if ($this->conversions->isEnum($target->type) && !$target->type->nullable && $target->setter === null) {
                // e++: the next value of the enum (PHP's enums have no operators).
                $enum = $this->classRef((string) $target->type->class);
                $step = $op === '++' ? '+' : '-';
                $assign = "{$target->code} = $enum::from({$target->code}->value $step 1)";
                if (!$e->postfix || $this->discarded === $e) {
                    return Emitted::value($assign, $target->type, Prec::ASSIGN);
                }
                $back = $op === '++' ? '-' : '+';

                return Emitted::value("$enum::from(($assign)->value $back 1)", $target->type);
            }
            if ($target->setter !== null) {
                $step = $op === '++' ? '+' : '-';
                $setter = $target->setter;
                $char = $target->type->isChar();
                if ($e->postfix && $this->discarded !== $e) {
                    // The old value: (set_X(($t = get_X()) + 1) ?? $t)
                    $temp = $this->temp($e);
                    $next = $char ? "\\mb_chr(\\mb_ord($temp = {$target->code}) $step 1)" : "($temp = {$target->code}) $step 1";

                    return Emitted::value("($setter$next) ?? $temp)", $target->type);
                }
                $next = $char ? "\\mb_chr(\\mb_ord({$target->code}) $step 1)" : "{$target->code} $step 1";

                return $this->callStaticSetter($target, Emitted::value($next, $target->type, $char ? Prec::ATOM : Prec::ADD), $e);
            }

            if ($target->type->isChar()) {
                // PHP's string increment ('z'++ === 'aa') is not C#'s ('z' + 1 === '{').
                $step = $op === '++' ? '+' : '-';
                $assign = "{$target->code} = \\mb_chr(\\mb_ord({$target->code}) $step 1)";
                if (!$e->postfix || $this->discarded === $e) {
                    return Emitted::value($assign, Type::char(), Prec::ASSIGN);
                }
                $back = $op === '++' ? '-' : '+';

                return Emitted::value("\\mb_chr(\\mb_ord($assign) $back 1)", Type::char());
            }

            // An int? that is null stays null (C#'s lifted ++); a float keeps single precision.
            $single = $target->type->kind === 'float' && $target->type->floatingName() === 'float';
            if (($target->type->nullable && $target->type->isNumeric()) || $single) {
                $step = $op === '++' ? '+' : '-';
                $one = new Emitted('1', Type::int(), Prec::ATOM, intValue: 1);
                $next = $this->binaryOperation($step, new Emitted($target->code, $target->type, Prec::ATOM), $one, $e);
                $assign = "{$target->code} = " . $this->wrap($next, Prec::ASSIGN);
                if (!$e->postfix || $this->discarded === $e) {
                    return Emitted::value($assign, $target->type, Prec::ASSIGN);
                }
                $temp = $this->temp($e);

                return Emitted::value("(($temp = {$target->code}) === null ? null : (($assign) !== null ? $temp : $temp))", $target->type);
            }

            $wraps = $this->overflow !== null || (in_array($target->type->integralName(), ['int', 'long', 'ulong'], true) && $this->boundedStep !== $target->code && ($target->isRepeatablePath() || $this->readAgain($target) !== $target));
            if ($wraps && $target->type->isInt() && !$target->type->nullable) {
                $next = $this->binaryOperation($op === '++' ? '+' : '-', $this->readAgain(new Emitted($target->code, $target->type)), new Emitted('1', $target->type, Prec::ATOM, intValue: 1), $e);
                $name = $target->type->integralName();
                $code = $this->overflow !== null && in_array($name, self::NARROW_INTEGRALS, true) && $name !== 'uint' ? $this->runtime('Op') . ($this->overflow ? '::checked(' : '::narrow(') . "{$target->code} " . ($op === '++' ? '+' : '-') . " 1, '$name')" : $next->code;
                if (!$e->postfix || $this->discarded === $e) {
                    return Emitted::value("{$target->code} = $code", $target->type, Prec::ASSIGN);
                }
                $temp = $this->temp($e);

                return Emitted::value($this->runtime('Op') . "::first($temp = {$target->code}, {$target->code} = $code)", $target->type);
            }
            $narrow = $target->type->isInt() ? $target->type->withNullable(false)->integralName() : null;
            if ($narrow !== null && in_array($narrow, self::NARROW_INTEGRALS, true)) {
                // byte 255 + 1 is 0 in C#: the variable keeps its type's range.
                $step = $op === '++' ? '+' : '-';
                $narrowFn = $this->runtime('Op') . '::narrow';
                $assign = "{$target->code} = $narrowFn({$target->code} $step 1, '$narrow')";
                if (!$e->postfix || $this->discarded === $e) {
                    return Emitted::value($assign, $target->type, Prec::ASSIGN);
                }
                $back = $op === '++' ? '-' : '+';

                return Emitted::value("$narrowFn(($assign) $back 1, '$narrow')", $target->type);
            }

            return Emitted::value($e->postfix ? $target->code . $op : $op . $target->code, $target->type, Prec::UNARY);
        }

        $operand = $this->expr($e->operand, $op === '!' ? Type::bool() : null);
        if ($op === '~' && !$operand->type->nullable && $this->symbolForType($operand->type)?->isFlags === true) {
            return Emitted::value($this->classRef((string) $operand->type->class) . '::from(~' . $this->wrap($operand, Prec::ATOM) . '->value)', $operand->type);
        }
        $defined = $this->userOperator(self::UNARY_OPERATORS[$op] ?? '', [$operand], $e);
        if ($defined !== null) {
            return $defined;
        }
        if ($operand->type->kind === 'typeparam' && !$operand->type->nullable && in_array($op, ['-', '+', '~'], true)) {
            if (!in_array($op === '~' ? '~' : "u$op", $this->operatorsOfParam((string) $operand->type->param), true)) {
                throw $this->error('SP0023', "Operator '$op' cannot be applied to operand of type '{$operand->type->describe()}'", $e);
            }

            return $op === '+' ? $operand : Emitted::value($this->runtime('Numbers') . "::operate('" . ($op === '-' ? '-' : '^') . "', " . ($op === '-' ? '0' : '-1') . ", {$operand->code})", $operand->type);
        }
        if ($op === '+' && $operand->type->withNullable(false)->isDecimal()) {
            return Emitted::value($operand->code, $operand->type, $operand->prec); // +d is d
        }
        if ($op === '-' && $operand->type->withNullable(false)->isClass() && ($negation = $this->negationMethod($operand, $e)) !== null) {
            return $negation; // -span: an operator the class defines
        }
        $operand = $this->asPrimitive($operand, Type::bool(), $e);
        $this->checkUnaryOperand($op, $operand, $e);
        $operand = $op === '!' ? $this->converted($operand, Type::bool()->withNullable($operand->type->nullable), $e->operand) : $this->charToInt($operand);

        // -5 is a constant too (array sizes, CS0248).
        // -x of a byte or short is an int; of a uint a long (C#'s unary promotion).
        $negated = $operand->type->isInt()
            ? (in_array($operand->type->integralName(), ['uint'], true) ? Type::integral('long') : self::promotedIntegral($operand->type, $operand->type))
            : $operand->type;
        if ($op === '-' && $operand->type->isInt() && $operand->intValue !== null && $operand->intValue !== PHP_INT_MIN) {
            $literal = $operand->type->integralName() === 'long' || $operand->type->integralName() === 'ulong' ? $negated : Type::int();

            return new Emitted('-' . $this->unaryOperand($operand, '-'), $literal, Prec::UNARY, intValue: -$operand->intValue);
        }

        // -x, +x, ~x of an int? (and !b of a bool?) are null when x is null, as in C#.
        if (in_array($op, ['-', '~', '!'], true) && $operand->type->nullable && ($operand->type->isNumeric() || $operand->type->isBool())) {
            $x = $this->fn !== null ? $this->currentFunction()->temp() : '$__x';
            $inner = match ($op) {
                '-' => Emitted::value("-$x", $negated->withNullable(false), Prec::UNARY),
                '~' => Emitted::value("~$x", $negated->withNullable(false), Prec::UNARY),
                default => Emitted::value("!$x", Type::bool(), Prec::NOT),
            };

            return $this->fn !== null
                ? Emitted::value("(($x = {$operand->code}) === null ? null : {$inner->code})", $inner->type->withNullable())
                : Emitted::value($this->runtime('Op') . "::lifted(static fn (\$__x) => {$inner->code}, {$operand->code})", $inner->type->withNullable());
        }

        // -x of int.MinValue is int.MinValue: it wraps, outside checked code.
        if ($op === '-' && $operand->type->isInt() && $this->overflow !== true && in_array($negated->integralName(), ['int', 'long'], true) && in_array($operand->type->integralName(), ['int', 'long'], true)) {
            $code = '-' . $this->unaryOperand($operand, '-');

            return $negated->integralName() === 'int'
                ? Emitted::value("($code) << 32 >> 32", $negated, Prec::SHIFT)
                : Emitted::value($this->runtime('Op') . "::wrapLong(0, '-', {$operand->code})", $negated);
        }

        return match ($op) {
            '-' => Emitted::value('-' . $this->unaryOperand($operand, '-'), $operand->type->isNumeric() ? $negated : Type::mixed(), Prec::UNARY),
            '+' => $operand->type->isInt() ? new Emitted($operand->code, self::promotedIntegral($operand->type, $operand->type), $operand->prec, intValue: $operand->intValue) : $operand,
            '!' => Emitted::value('!' . $this->wrap($operand, Prec::NOT), Type::bool(), Prec::NOT),
            '~' => Emitted::value('~' . $this->unaryOperand($operand, '~'), $operand->type->isInt() ? self::promotedIntegral($operand->type, $operand->type) : Type::int(), Prec::UNARY),
            default => throw $this->error('SP1010', "Unsupported operator '$op'", $e),
        };
    }

    /** Integral types smaller than PHP's int (or unsigned): what C# stores in them wraps around. */
    private const NARROW_INTEGRALS = ['sbyte', 'byte', 'short', 'ushort', 'uint'];

    /**
     * A number cut to an integral type as C# does without overflow checks: (byte)300 is 44, (int)x of a
     * long keeps its low 32 bits. Types of 64 bits (and unknown sizes) are PHP's int already.
     */
    private function narrowed(Emitted $value, Type $target): Emitted
    {
        $name = $target->integralName();
        if (in_array($name, ['long', 'ulong', Type::UNSIZED], true)) {
            return new Emitted($value->code, $target, $value->prec);
        }

        return Emitted::value($this->runtime('Op') . ($this->overflow === true ? '::checked(' : '::narrow(') . $value->code . ", '$name')", $target);
    }

    /**
     * The type of arithmetic on two integers, as C#'s binary numeric promotion: int unless an operand is
     * long (long), ulong (ulong), or uint (uint; long with a signed operand). byte, short, char: int.
     */
    private static function promotedIntegral(Type $a, Type $b): Type
    {
        $names = [$a->kind === 'int' ? $a->integralName() : 'int', $b->kind === 'int' ? $b->integralName() : 'int'];
        if (in_array(Type::UNSIZED, $names, true)) {
            return Type::integral(Type::UNSIZED);
        }

        return match (true) {
            in_array('ulong', $names, true) => Type::integral('ulong'),
            in_array('long', $names, true) => Type::integral('long'),
            in_array('uint', $names, true) => array_diff($names, ['uint', 'byte', 'ushort']) === [] ? Type::integral('uint') : Type::integral('long'),
            default => Type::int(),
        };
    }

    private function unaryOperand(Emitted $operand, string $op): string
    {
        $code = $this->wrap($operand, Prec::UNARY);
        if (str_starts_with($code, '-') || str_starts_with($code, '+')) {
            return '(' . $code . ')';
        }

        return $code;
    }

    private function binary(BinaryExpr $e, ?Type $expected): Emitted
    {
        if ($e->operator === '&&' || $e->operator === '||') {
            $left = $this->asPrimitive($this->expr($e->left, Type::bool()), Type::bool(), $e->left);
            $right = $this->asPrimitive($this->expr($e->right, Type::bool()), Type::bool(), $e->right);
            $this->checkBinaryOperands($e->operator, $left, $right, $e);

            return $this->binaryOperation($e->operator, $this->converted($left, Type::bool(), $e->left), $this->converted($right, Type::bool(), $e->right), $e);
        }
        $left = $this->expr($e->left);
        $right = $this->expr($e->right, $e->operator === '??' ? $left->type->withNullable(false) : null);

        return $this->binaryOperation($e->operator, $left, $right, $e);
    }

    /**
     * Integer arithmetic in checked (an overflow throws) or unchecked (it wraps) code.
     *
     * @template R
     * @param callable(): R $emit
     * @return R
     */
    private function withOverflow(bool $checked, callable $emit): mixed
    {
        $outer = $this->overflow;
        $this->overflow = $checked;
        try {
            return $emit();
        } finally {
            $this->overflow = $outer;
        }
    }

    /**
     * A binary operator with C#'s rules, on operands already emitted (also for compound assignments and lifted
     * operators): chars as numbers, operators a class defines, delegate + and - (Delegate::combine() and remove()),
     * enum arithmetic, lifted operators of nullable operands, numeric promotion; + with a string concatenates
     * (asString()), / is \intdiv() for integers and \fdiv() otherwise, a float result is rounded to single precision,
     * == is strict but for an int with a double and for records. SP0019 (not defined), SP0020 (division by zero).
     */
    private function binaryOperation(string $op, Emitted $l, Emitted $r, \SharpPhp\Syntax\Node $at): Emitted
    {
        $result = $this->uncheckedOperation($op, $l, $r, $at);
        if (!in_array($op, ['+', '-', '*'], true) || !$result->type->isInt() || $result->type->nullable || !$l->type->isInt() || !$r->type->isInt()) {
            return $result;
        }
        $type = $result->type->integralName();
        $runtime = $this->runtime('Op');
        if ($this->overflow === null) {
            return $this->wrapped($op, $l, $r, $result, $at);
        }
        if ($this->overflow) {
            return Emitted::value("$runtime::checked({$result->code}, '$type')", $result->type);
        }

        return in_array($type, ['long', 'ulong', Type::UNSIZED], true)
            ? Emitted::value("$runtime::wrapLong({$l->code}, '$op', {$r->code})", $result->type)
            : Emitted::value("$runtime::narrow({$result->code}, '$type')", $result->type);
    }

    /**
     * An array element that is being written, $a->items[Op::index($a->items, $i)], as it is read: $a->items[$i] (the
     * write checks the index). The value itself when it is something else.
     */
    private function readAgain(Emitted $target): Emitted
    {
        if (preg_match('/^(\$\w+(?:->\w+)*)->items\[[\w\\\\]+::index\(\1->items, (\$\w+|\d+)\)\]$/', $target->code, $m) !== 1) {
            return $target;
        }

        return new Emitted("{$m[1]}->items[{$m[2]}]", $target->type, $target->prec, intValue: $target->intValue);
    }

    /** A variable that a for statement steps while a condition keeps it in range: its ++ cannot overflow. */
    private ?string $boundedStep = null;

    /**
     * int and long arithmetic outside checked and unchecked: it wraps, as in C# (int.MaxValue + 1 is int.MinValue);
     * constants that overflow are CS0220. PHP's integers have 64 bits, so an expression of ints is computed as it is
     * and cut to 32 bits once, (a * 31 + b) << 32 >> 32, while its value fits 62 bits; a long is computed by PHP,
     * and again by Op::wrapLong() when PHP made a float of it.
     */
    private function wrapped(string $op, Emitted $l, Emitted $r, Emitted $result, \SharpPhp\Syntax\Node $at): Emitted
    {
        $type = $result->type->integralName();
        if (!in_array($type, ['int', 'uint', 'long', 'ulong'], true) || $l->type->isChar() || $r->type->isChar()) {
            return $result; // an integer of PHP code, whose size the compiler does not know
        }
        // Constants are computed by the compiler: int.MaxValue + 1 is CS0220.
        if ($l->intValue !== null && $r->intValue !== null) {
            try {
                $constant = \SharpPhp\Runtime\Op::checked(match ($op) {
                    '+' => $l->intValue + $r->intValue,
                    '-' => $l->intValue - $r->intValue,
                    default => $l->intValue * $r->intValue,
                }, $type);
            } catch (\SharpPhp\Runtime\System\OverflowException) {
                throw $this->error('SP0220', 'The operation overflows at compile time in checked mode', $at);
            }

            return new Emitted($result->code, $result->type, $result->prec, intValue: $constant);
        }
        $runtime = $this->runtime('Op');
        if ($type === 'uint') {
            return $op === '*'
                ? Emitted::value("$runtime::wrapLong({$l->code}, '*', {$r->code}) & 4294967295", $result->type, Prec::BAND)
                : Emitted::value($this->wrap($result, Prec::BAND + 1) . ' & 4294967295', $result->type, Prec::BAND);
        }
        if ($type === 'int') {
            // The operands as they are before their own wrap, while the whole fits PHP's integer.
            $bitsOf = static fn (Emitted $v): int => $v->intValue !== null ? strlen(decbin(abs($v->intValue))) : 31;
            /** @return array{0: Emitted, 1: int}|null the operand before its wrap, and its bits */
            $open = static fn (Emitted $v): ?array => $v->lazy !== null && $v->lazy[2] === null && $v->type->isInt() && !$v->type->nullable && $v->type->integralName() === 'int'
                ? [$v->lazy[0], $v->lazy[1]]
                : null;
            [$lo, $ro] = [$open($l), $open($r)];
            $lb = $lo[1] ?? $bitsOf($l);
            $rb = $ro[1] ?? $bitsOf($r);
            $bits = $op === '*' ? $lb + $rb : max($lb, $rb) + 1;
            $native = $result;
            if ($bits <= 62 && ($lo !== null || $ro !== null)) {
                $native = $this->uncheckedOperation($op, $lo[0] ?? $l, $ro[0] ?? $r, $at);
            } else {
                $bits = $op === '*' ? $bitsOf($l) + $bitsOf($r) : max($bitsOf($l), $bitsOf($r)) + 1;
            }
            $wrapped = Emitted::value($this->wrap($native, Prec::SHIFT + 1) . ' << 32 >> 32', $result->type, Prec::SHIFT);
            $wrapped->lazy = [$native, $bits, null];

            return $wrapped;
        }
        // A long: PHP's result, unless it is a float; then the operands again, exactly.
        if ($this->fn === null) {
            return Emitted::value("$runtime::wrapLong({$l->code}, '$op', {$r->code})", $result->type);
        }
        $operand = function (Emitted $v): array {
            $isLong = $v->type->isInt() && !$v->type->nullable && in_array($v->type->integralName(), ['long', 'ulong'], true);
            if ($v->lazy !== null && $v->lazy[2] !== null && $isLong) {
                return [$v->lazy[0], $v->lazy[2]];
            }
            if ($v->isSimple() || $v->intValue !== null || preg_match('/^-?\d+$/', $v->code) === 1) {
                return [$v, $v->code];
            }
            $temp = $this->currentFunction()->temp();

            return [Emitted::value("($temp = {$v->code})", $v->type), $temp];
        };
        [$ln, $lx] = $operand($l);
        [$rn, $rx] = $operand($r);
        $native = $this->uncheckedOperation($op, $ln, $rn, $at);
        $exact = "$runtime::wrapLong($lx, '$op', $rx)";
        $temp = $this->currentFunction()->temp();
        $wrapped = Emitted::value("(\\is_int($temp = {$native->code}) ? $temp : $exact)", $result->type);
        $wrapped->lazy = [$native, 0, $exact];

        return $wrapped;
    }

    private function uncheckedOperation(string $op, Emitted $l, Emitted $r, \SharpPhp\Syntax\Node $at): Emitted
    {
        $operands = [$l, $r]; // as written, for checkBinaryOperands()
        $userDefined = $this->userOperator(self::BINARY_OPERATORS[$op] ?? '', $operands, $at);
        if ($userDefined !== null) {
            return $userDefined;
        }
        $generic = $this->typeParamOperation($op, $l, $r, $at);
        if ($generic !== null) {
            return $generic;
        }
        // meters + 3 through an implicit operator double.
        if (isset(self::BINARY_OPERATORS[$op])) {
            [$a, $b] = [$this->asPrimitive($l, $r->type, $at), $this->asPrimitive($r, $l->type, $at)];
            if ($a !== $l || $b !== $r) {
                return $this->binaryOperation($op, $a, $b, $at);
            }
        }
        // char is an integral type: 'a' + 1 === 98, c - '0' is a digit's value.
        // Two chars are still compared as strings ($c >= 'a'), which orders them the same way.
        $numberLike = static fn (Type $t): bool => !$t->nullable && ($t->isChar() || $t->isNumeric());
        $comparison = in_array($op, ['==', '!=', '<', '>', '<=', '>='], true);
        if (in_array($op, ['<', '>', '<=', '>='], true)) {
            $l = $this->enumValue($l);
            $r = $this->enumValue($r);
        }
        if (($l->type->isChar() || $r->type->isChar()) && $numberLike($l->type) && $numberLike($r->type)
            && !in_array($op, ['&&', '||', '??'], true) && !($comparison && $l->type->isChar() && $r->type->isChar())) {
            $l = $this->charToInt($l);
            $r = $this->charToInt($r);
        }
        if (($op === '/' || $op === '%') && $at instanceof BinaryExpr && ($l->type->isDecimal() || $r->type->isDecimal())
            && ($zero = $this->decimalConstant($at->right, false)) !== null && \SharpPhp\Runtime\System\Decimal::sign($zero) === 0 && $this->decimalConstant($at->left, false) !== null) {
            throw $this->error('SP0020', 'Division by constant zero', $at);
        }
        // 19.99m * 3 + 0.5m: a constant, as in C#.
        if ($at instanceof BinaryExpr && ($l->type->isDecimal() || $r->type->isDecimal()) && !$l->type->nullable && !$r->type->nullable
            && in_array($op, ['+', '-', '*', '/', '%'], true) && ($constant = $this->decimalConstant($at)) !== null) {
            return Emitted::value($this->classRef(Type::DECIMAL_CLASS) . '::lit(' . self::phpString($constant->invariantText()) . ')', Type::decimal());
        }
        $defined = $this->operatorMethod($op, $l, $r, $at);
        if ($defined !== null) {
            return $defined;
        }
        // a + b, handler -= h: delegates combine (all of them are called) and remove, as Delegate.Combine.
        if (($op === '+' || $op === '-') && ($l->type->kind === 'closure' || $r->type->kind === 'closure')
            && !$l->type->isString() && !$r->type->isString()) {
            $delegate = $this->runtime('System\\Delegate');
            $type = $l->type->kind === 'closure' ? $l->type : $r->type;

            return Emitted::value("$delegate::" . ($op === '+' ? 'combine' : 'remove') . "({$l->code}, {$r->code})", $type->withNullable());
        }
        $this->checkBinaryOperands($op, $operands[0], $operands[1], $at);
        if (($op === '/' || $op === '%') && $r->type->isInt() && $r->intValue === 0 && $l->type->isInt() && $l->intValue !== null) {
            throw $this->error('SP0020', 'Division by constant zero', $at);
        }
        $enumArithmetic = $this->enumArithmetic($op, $operands[0], $operands[1]);
        if ($enumArithmetic !== null) {
            return $enumArithmetic;
        }

        $lifted = $this->liftedOperation($op, $l, $r, $at);
        if ($lifted !== null) {
            return $lifted;
        }

        $lt = $l->type;
        $rt = $r->type;
        // C#'s numeric promotion: byte + byte is an int, int + long a long, uint + int a long.
        // uint * 2: a constant that fits the other operand's type has that type (the result is a uint, not a long).
        $fits = static function (Emitted $constant, Type $other): bool {
            [$min, $max] = Type::INTEGRAL_RANGES[$other->integralName()] ?? [1, 0];

            return $constant->intValue !== null && $constant->type->isInt() && $other->isInt() && !$other->nullable
                && in_array($other->integralName(), ['uint', 'ulong'], true) && $constant->intValue >= $min && $constant->intValue <= $max;
        };
        $numericType = $lt->isFloat() || $rt->isFloat()
            ? $this->promotedFloating($lt, $rt, $op, $at)
            : self::promotedIntegral($fits($l, $rt) ? $rt : $lt, $fits($r, $lt) ? $lt : $rt);
        $bothNumeric = $lt->isNumeric() && $rt->isNumeric();
        $bothInt = $lt->isInt() && $rt->isInt();
        $op_ = $this->runtime('Op');

        switch ($op) {
            case '+':
                if ($lt->isString() || $rt->isString()) {
                    // "n = " + list.Count, where Count is a method (list.Count()): C#'s CS0019, not a delegate's name.
                    $describe = static fn (Emitted $x): string => self::isMethodGroup($x) ? 'method group' : $x->type->describe();
                    if (self::isMethodGroup($l) || self::isMethodGroup($r)) {
                        throw $this->error('SP0019', "Operator '+' cannot be applied to operands of type '{$describe($l)}' and '{$describe($r)}'", $at);
                    }

                    return $this->infix('.', $this->asString($l), $this->asString($r), Prec::CONCAT, Type::string());
                }
                if ($bothNumeric) {
                    return $this->singleRounded($this->infix('+', $l, $r, Prec::ADD, $numericType));
                }

                return Emitted::value("$op_::add({$l->code}, {$r->code})", Type::mixed());
            case '-':
            case '*':
                return $bothNumeric
                    ? $this->singleRounded($this->infix($op, $l, $r, $op === '*' ? Prec::MUL : Prec::ADD, $numericType))
                    : $this->infix($op, $l, $r, $op === '*' ? Prec::MUL : Prec::ADD, Type::mixed());
            case '/':
                if ($bothInt) {
                    return Emitted::value("\\intdiv({$l->code}, {$r->code})", $numericType);
                }
                if ($bothNumeric) {
                    // fdiv: 1.0 / 0 is Infinity (and 0.0 / 0 NaN) as in C#; PHP's "/" throws there.
                    return $this->singleRounded(Emitted::value("\\fdiv({$l->code}, {$r->code})", $numericType));
                }

                return Emitted::value("$op_::div({$l->code}, {$r->code})", Type::mixed());
            case '%':
                if ($bothInt) {
                    return $this->infix('%', $l, $r, Prec::MUL, $numericType);
                }
                if ($bothNumeric) {
                    return $this->singleRounded(Emitted::value("\\fmod({$l->code}, {$r->code})", $numericType));
                }

                return Emitted::value("$op_::mod({$l->code}, {$r->code})", Type::mixed());
            case '>>>':
                $promoted = self::promotedIntegral($lt, $lt);

                return Emitted::value("$op_::unsignedShift({$l->code}, {$r->code}, '" . $promoted->withNullable(false)->integralName() . "')", $promoted);
            case '<<':
            case '>>':
                // The type of a shift is the left operand's, promoted: byte << 1 is an int, long << 1 a long.
                $shifted = self::promotedIntegral($lt, $lt);
                $bits = match ($shifted->nullable ? '' : $shifted->integralName()) {
                    'int', 'uint' => 32,
                    'long', 'ulong' => 64,
                    default => null,
                };
                if ($bits === null || !$rt->isInt() || $rt->nullable) {
                    return $this->infix($op, $l, $r, Prec::SHIFT, $shifted);
                }
                // The count is taken modulo the bits of the type, and what leaves an int is cut off: 1 << 40 is 256.
                $count = $r->intValue !== null
                    ? new Emitted((string) ($r->intValue & ($bits - 1)), Type::int(), Prec::ATOM, intValue: $r->intValue & ($bits - 1))
                    : Emitted::value($this->wrap($r, Prec::BAND + 1) . ' & ' . ($bits - 1), Type::int(), Prec::BAND);
                $value = $this->infix($op, $l, $count, Prec::SHIFT, $shifted);
                if ($op === '>>' || $bits === 64) {
                    return $value;
                }
                $code = $this->wrap($value, Prec::ADD + 1);

                return $shifted->integralName() === 'int'
                    ? Emitted::value($this->wrap($value, Prec::SHIFT + 1) . ' << 32 >> 32', $shifted, Prec::SHIFT)
                    : Emitted::value("$code & 4294967295", $shifted, Prec::BAND);
            case '&':
            case '|':
            case '^':
                $prec = ['&' => Prec::BAND, '|' => Prec::BOR, '^' => Prec::BXOR][$op];
                if ($this->conversions->isEnum($lt) && $lt->withNullable(false)->equals($rt->withNullable(false)) && !$lt->nullable
                    && ($this->symbolForType($lt)?->isFlags === true || $this->symbols->isSubtypeOf((string) $lt->class, Names::RUNTIME_NAMESPACE . '\\FlagsEnum'))) {
                    // A [Flags] enum of the runtime library: it has a case for each combination.
                    $enum = $this->classRef((string) $lt->class);

                    return Emitted::value("$enum::from(" . $this->wrap($l, Prec::ATOM) . "->value $op " . $this->wrap($r, Prec::ATOM) . '->value)', $lt);
                }
                if ($this->conversions->isEnum($lt) || $this->conversions->isEnum($rt)) {
                    // PHP failed at run time ("Unsupported operand types"): an enum value is an object.
                    throw $this->error('SP1010', "Combining values of an enum without [Flags] with '$op' is not supported: SharpPHP compiles it to a PHP enum, which has no combined values; add [Flags] to the enum", $at);
                }
                if ($lt->isBool() && $rt->isBool()) {
                    return Emitted::value('(bool) (' . $this->infix($op, $l, $r, $prec, Type::int())->code . ')', Type::bool(), Prec::UNARY);
                }

                return $this->infix($op, $l, $r, $prec, $bothInt ? $numericType : Type::int());
            case '==':
            case '!=':
                return $this->equality($op === '==', $l, $r);
            case '<':
            case '>':
            case '<=':
            case '>=':
                return $this->infix($op, $l, $r, Prec::REL, Type::bool());
            case '&&':
                return $this->infix('&&', $l, $r, Prec::AND, Type::bool());
            case '||':
                return $this->infix('||', $l, $r, Prec::OR, Type::bool());
            case '??':
                $type = match (true) {
                    $lt->isNull() => $rt,
                    str_starts_with($r->code, 'throw ') => $lt->withNullable(false),
                    default => $this->unify($lt->withNullable(false), $rt),
                };

                return Emitted::value($this->wrap($l, Prec::COALESCE + 1) . ' ?? ' . $this->wrap($r, Prec::COALESCE), $type, Prec::COALESCE);
        }

        throw $this->error('SP1010', "Unsupported operator '$op'", $at);
    }

    private const array BINARY_OPERATORS = [
        '+' => 'op_Addition', '-' => 'op_Subtraction', '*' => 'op_Multiply', '/' => 'op_Division', '%' => 'op_Modulus',
        '&' => 'op_BitwiseAnd', '|' => 'op_BitwiseOr', '^' => 'op_ExclusiveOr', '<<' => 'op_LeftShift', '>>' => 'op_RightShift', '>>>' => 'op_UnsignedRightShift',
        '==' => 'op_Equality', '!=' => 'op_Inequality', '<' => 'op_LessThan', '>' => 'op_GreaterThan', '<=' => 'op_LessThanOrEqual', '>=' => 'op_GreaterThanOrEqual',
    ];

    private const array UNARY_OPERATORS = ['+' => 'op_UnaryPlus', '-' => 'op_UnaryNegation', '!' => 'op_LogicalNot', '~' => 'op_OnesComplement'];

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
            $values = $lifted ? array_map(static fn (Emitted $o): Emitted => new Emitted($o->code, $o->type->withNullable(false), $o->prec, intValue: $o->intValue), $operands) : $operands;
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
                array_map(static fn (Emitted $v): Argument => (new Argument(null, null, (new EmittedExpr($v))->at($at)))->at($at), $values),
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

                return Emitted::value($this->runtime('Op') . "::callOperator('$symbolOf', " . implode(', ', array_map(static fn (Emitted $v): string => $v->code, $values)) . ')', $type);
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

    /** a + b of a type parameter: what its constraints allow (INumber<T>), CS0019 for anything else. */
    private function typeParamOperation(string $op, Emitted $l, Emitted $r, Node $at): ?Emitted
    {
        $isParam = static fn (Emitted $v): bool => $v->type->kind === 'typeparam';
        if ((!$isParam($l) && !$isParam($r)) || !isset(self::BINARY_OPERATORS[$op])) {
            return null;
        }
        $param = $isParam($l) ? $l->type : $r->type;
        $other = $isParam($l) ? $r->type : $l->type;
        // A type parameter of the runtime library that the compiler could not bind is as good as object.
        if (!isset($this->typeParamsInScope()[(string) $param->param])) {
            return null;
        }
        if ($other->isNull() || ($other->isUnknown() && $other->kind !== 'typeparam') || ($op === '+' && $other->isString())) {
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
        $isReference = in_array('class', $constraints, true) || array_filter($constraints, fn (string|Type $c): bool => $c instanceof Type && $c->isClass() && $this->symbolForType($c)?->isInterface() === false) !== [];
        if (in_array($op, ['==', '!='], true) && $isReference) {
            return null;
        }
        throw $this->error('SP0019', "Operator '$op' cannot be applied to operands of type '{$l->type->describe()}' and '{$r->type->describe()}'", $at);
    }

    private function hasRuntimeOperator(Type $type, string $operator): bool
    {
        $symbol = $this->symbolForType($type);

        return $symbol !== null && $symbol->external && array_filter($symbol->members, static fn (MemberSymbol $m): bool => $m->operator === $operator) !== [];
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
        $primitive = static fn (Type $t): bool => in_array($t->kind, ['int', 'float', 'string', 'bool', 'char'], true);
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
        [$lc, $rc] = array_map(fn (Emitted $operand): string => $operand->type->isChar() && $member->owner->fqn === Type::DECIMAL_CLASS ? "\\mb_ord({$operand->code})" : $operand->code, [$l, $r]);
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

    private function infix(string $op, Emitted $l, Emitted $r, int $prec, Type $type): Emitted
    {
        $nonAssoc = in_array($prec, Prec::NON_ASSOCIATIVE, true);
        $left = $this->wrap($l, $nonAssoc ? $prec + 1 : $prec);
        $right = $this->wrap($r, $prec + 1);
        if (($op === '-' || $op === '+') && (str_starts_with($right, '-') || str_starts_with($right, '+'))) {
            $right = '(' . $right . ')';
        }

        return Emitted::value("$left $op $right", $type, $prec);
    }

    private function equality(bool $equal, Emitted $l, Emitted $r): Emitted
    {
        $lt = $l->type;
        $rt = $r->type;
        if ($this->isRecordType($lt) || $this->isRecordType($rt) || $lt->isTuple() || $rt->isTuple()) {
            $equals = $this->runtime('Op') . "::equals({$l->code}, {$r->code})";

            return $l->type->isNull() || $r->type->isNull()
                ? $this->infix($equal ? '===' : '!==', $l, $r, Prec::EQ, Type::bool())
                : ($equal ? Emitted::value($equals, Type::bool()) : Emitted::value('!' . $equals, Type::bool(), Prec::UNARY));
        }
        // Type's == operator: a generic object's type (arguments erased) equals typeof of each instantiation.
        $typeClass = Names::RUNTIME_NAMESPACE . '\\System\\Type';
        if (($lt->class === $typeClass || $rt->class === $typeClass) && !$lt->isNull() && !$rt->isNull()) {
            $same = $this->runtime('System\\Type') . "::same({$l->code}, {$r->code})";

            return $equal ? Emitted::value($same, Type::bool()) : Emitted::value('!' . $same, Type::bool(), Prec::UNARY);
        }
        $loose = ($lt->isInt() && $rt->isFloat()) || ($lt->isFloat() && $rt->isInt());
        $op = $loose ? ($equal ? '==' : '!=') : ($equal ? '===' : '!==');

        return $this->infix($op, $l, $r, Prec::EQ, Type::bool());
    }

    private function isRecordType(Type $type): bool
    {
        $symbol = $this->symbolForType($type);

        return $symbol !== null && $symbol->isRecord;
    }

    /**
     * =, ??= and compound assignments, giving the assigned value. C# 14's `a?.B = 5` assigns only when a is not null;
     * dict[k] += v goes through Op::update(), a static property through its setter, a delegate's += through
     * Delegate::combine(). A compound assignment keeps the target's type: a char through \mb_chr(), a byte or short
     * wraps (Op::narrow()), the value must convert to it implicitly (SP0266), a nullable target is lifted; PHP's own
     * operator (+=, .=, %=) is used where it means the same, else `$x = $x op value`.
     */
    private function assignment(AssignExpr $e): Emitted
    {
        // _ = Work(); a discard: the value is computed and dropped.
        if ($e->operator === '=' && $e->target instanceof NameExpr && $e->target->name === '_' && $this->scope->lookup('_') === null
            && ($this->class === null || $this->symbols->findMember($this->class, '_') === null)) {
            $value = $this->expr($e->value);
            if ($value->type->isNull()) {
                throw $this->error('SP8183', "Cannot infer the type of implicitly-typed discard.", $e);
            }

            return $value;
        }
        // order?.Total = 5, order?.Lines[0].Qty = 5, list?[0] = 5 (C# 14): assigns, and evaluates 5, only when
        // order (list) is not null; the value is null otherwise.
        if (($e->target instanceof MemberAccessExpr || $e->target instanceof ElementAccessExpr)
            && ($split = $this->splitConditional($e->target, includeTop: true, write: true)) !== null) {
            [$guard, $plain] = $split;
            $assigned = $this->assignment((new AssignExpr($e->operator, $plain, $e->value))->at($e));

            return Emitted::value("($guard ? null : " . $this->wrap($assigned, Prec::TERNARY + 1) . ')', $assigned->type->withNullable());
        }
        if ($e->operator !== '=' && $e->operator !== '??=') {
            $update = $this->collectionElementUpdate($e->target, substr($e->operator, 0, -1), $e->value, $e);
            if ($update !== null) {
                return $update;
            }
        }
        if ($e->target instanceof TupleExpr) {
            if ($e->operator !== '=') {
                throw $this->error('SP0131', 'The left-hand side of an assignment must be a variable, property or indexer', $e->target);
            }

            return $this->deconstruction($e->target, $e->value, $e);
        }
        // c.At(0) = 5, of a method with a ref result.
        if ($e->target instanceof InvocationExpr) {
            $call = $this->expr($e->target);
            if ($call->member?->returnsRef === true) {
                $value = $e->operator === '='
                    ? $this->convert($e->value, $call->type)
                    : $this->binaryOperation(substr($e->operator, 0, -1), new Emitted('$old', $call->type), $this->expr($e->value), $e);
                $code = $e->operator === '=' ? $value->code : "static fn (mixed \$old): mixed => {$value->code}";

                return Emitted::value($this->runtime('Op') . ($e->operator === '=' ? '::assign(' : '::change(') . "{$call->code}, $code)", $call->type);
            }
        }
        // this = new Point { X = 1 }: every field of the struct is assigned.
        if ($e->target instanceof ThisExpr && $e->operator === '=' && $this->class?->isStruct === true) {
            return Emitted::value($this->runtime('Op') . '::assignStruct($this, ' . $this->convert($e->value, Type::class($this->class->fqn, array_values($this->class->typeParamTypes)))->code . ')', Type::class($this->class->fqn));
        }
        // button.Clicked += handler: an event allows += and -= from outside its class.
        $this->eventTargetOfAddOrRemove = $e->operator === '+=' || $e->operator === '-=';
        $this->compoundPlace = $e->operator !== '=';
        try {
            $target = $this->place($e->target);
        } finally {
            $this->eventTargetOfAddOrRemove = false;
            $this->compoundPlace = false;
        }
        $type = $target->type;
        $op = $e->operator;

        if ($target->setter !== null) {
            if ($op === '??=') {
                // Only a null value is replaced: Type::get_X() ?? Type::set_X(value)
                $set = $this->callStaticSetter($target, $this->convert($e->value, $type), $e);

                return Emitted::value($target->code . ' ?? ' . $this->wrap($set, Prec::COALESCE), $type, Prec::COALESCE);
            }
            $value = $op === '='
                ? $this->convert($e->value, $type)
                : $this->binaryOperation(substr($op, 0, -1), $target, $this->expr($e->value), $e);
            if ($type->isChar() && !$value->type->isChar() && !$value->type->isString()) {
                $value = $this->intToChar($value);
            }

            return $this->callStaticSetter($target, $value, $e);
        }

        if ($op !== '=' && $e->target instanceof NameExpr) {
            $this->requireAssigned($e->target->name, $e->target);
        }
        if ($op === '=') {
            $value = $this->convert($e->value, $type);
            $this->markAssigned($e->target);

            return Emitted::value($target->code . ' = ' . $this->wrap($value, Prec::ASSIGN), $type->isUnknown() ? $value->type : $type, Prec::ASSIGN);
        }
        if ($op === '??=') {
            $value = $this->convert($e->value, $type);

            return Emitted::value($target->code . ' ??= ' . $this->wrap($value, Prec::ASSIGN), $type, Prec::ASSIGN);
        }

        $binaryOp = substr($op, 0, -1);
        // Clicked += () => ...: the lambda gets the delegate's parameter types.
        $value = $this->expr($e->value, $type->kind === 'closure' ? $type->withNullable(false) : null);
        if ($target->member?->hasEventAccessors === true) {
            if ($binaryOp !== '+' && $binaryOp !== '-') {
                throw $this->error('SP0079', "The event '{$target->member->owner->csharpName()}.{$target->member->name}' can only appear on the left hand side of += or -=", $e);
            }
            $accessor = ($binaryOp === '+' ? 'add' : 'remove') . ucfirst($target->member->name);

            return Emitted::value(preg_replace('/(->|::)\$?' . preg_quote($target->member->name, '/') . '$/', '$1' . $accessor, $target->code) . '(' . $this->converted($value, $type, $e->value)->code . ')', Type::void());
        }
        $vt = $value->type;

        if ($type->isChar() && !$vt->isString()) {
            // c += 2 => $c = \mb_chr(\mb_ord($c) + 2)
            $combined = $this->intToChar($this->binaryOperation($binaryOp, $target, $value, $e));

            return Emitted::value($target->code . ' = ' . $combined->code, $type, Prec::ASSIGN);
        }
        if ($vt->isChar() && !$type->isString()) {
            $value = $this->charToInt($value);
            $vt = $value->type;
        }
        // byte b += 10: C# computes in int and stores the result cut to the variable's type (b = (byte)(b + 10)),
        // when the value converts to that type (b += 1000 is CS0031, b += anInt CS0266).
        $narrow = $type->isInt() ? $type->withNullable(false)->integralName() : null;
        if ($narrow !== null && in_array($narrow, self::NARROW_INTEGRALS, true) && $vt->isInt()) {
            if (!in_array($binaryOp, ['<<', '>>', '>>>'], true)) {
                $this->converted($value, $type->withNullable(false), $e->value);
            }
            $combined = $this->binaryOperation($binaryOp, $target, $value, $e);

            return Emitted::value($target->code . ' = ' . $this->runtime('Op') . "::narrow({$combined->code}, '$narrow')", $type, Prec::ASSIGN);
        }
        $bothNumeric = $type->isNumeric() && $vt->isNumeric();
        $bothInt = $type->isInt() && $vt->isInt();
        $sized = ($target->isRepeatablePath() || $this->readAgain($target) !== $target) && in_array($type->integralName(), ['int', 'long', 'ulong'], true) && in_array($vt->integralName(), ['int', 'long', 'ulong', 'uint', 'byte', 'sbyte', 'short', 'ushort'], true) && $this->conversions->isImplicit($vt, $type);
        if (($this->overflow !== null || $sized) && $bothInt && !$type->nullable && !$vt->nullable && (in_array($binaryOp, ['+', '-', '*'], true) || ($sized && in_array($binaryOp, ['<<', '>>'], true)))) {
            return Emitted::value($target->code . ' = ' . $this->binaryOperation($binaryOp, $this->readAgain($target), $value, $e)->code, $type, Prec::ASSIGN);
        }
        // i += 1.5, i += aLong: the value must convert to the variable's type (CS0266), as C# stores the
        // result without a cast; a constant that fits it does (ul += 1).
        if ($bothNumeric && !in_array($binaryOp, ['<<', '>>', '>>>'], true)) {
            [$min, $max] = $type->isInt() ? Type::INTEGRAL_RANGES[$type->withNullable(false)->integralName()] ?? [PHP_INT_MIN, PHP_INT_MAX] : [0, -1];
            $constantFits = $vt->isInt() && $value->intValue !== null && $type->isInt() && $value->intValue >= $min && $value->intValue <= $max;
            if (!$constantFits && !$this->conversions->isImplicit($vt, $type)) {
                throw $this->conversionError($value, $type, $e->value, null);
            }
        }
        // n += 5 of an int? that is null stays null (lifted); f += x of a float keeps single precision.
        if ((($type->nullable || $vt->nullable) && $bothNumeric) || ($type->nullable && $type->isBool())
            || ($type->kind === 'float' && $type->floatingName() === 'float' && $bothNumeric)) {
            $combined = $this->binaryOperation($binaryOp, $target, $value, $e);

            return Emitted::value($target->code . ' = ' . $this->wrap($combined, Prec::ASSIGN), $type, Prec::ASSIGN);
        }

        // Use PHP's compound operator when it has the same meaning as the C# one (s -= "b" is still CS0019;
        // class operands go through binaryOperation(), which finds the operators classes define first).
        if (!$type->isClass() && !$vt->isClass()) {
            $this->checkBinaryOperands($binaryOp, $target, $value, $e);
        }
        $compound = match ($binaryOp) {
            '+' => $type->isString() || $vt->isString() ? '.=' : ($bothNumeric ? '+=' : null),
            '/' => null, // intdiv() or fdiv(), never PHP's "/"
            '%' => $bothInt ? '%=' : null,
            // Objects have no PHP operators: date -= span goes through binaryOperation() (operatorMethod()).
            '-', '*', '<<', '>>', '&', '|', '^' => $type->isClass() || $vt->isClass() || $type->kind === 'closure' || $vt->kind === 'closure' ? null : $binaryOp . '=',
            default => null,
        };
        if ($compound !== null) {
            $right = $compound === '.=' ? $this->asString($value) : $value;

            return Emitted::value($target->code . " $compound " . $this->wrap($right, Prec::ASSIGN), $type, Prec::ASSIGN);
        }

        $combined = $this->binaryOperation($binaryOp, $target, $value, $e);
        if (($type->isClass() || $vt->isClass()) && !$type->isUnknown()) {
            $combined = $this->converted($combined, $type, $e);
        }

        return Emitted::value($target->code . ' = ' . $this->wrap($combined, Prec::ASSIGN), $type, Prec::ASSIGN);
    }

    /**
     * Assignment to a static property with accessors: Type::set_X(value). Used as a value,
     * the assignment yields the assigned value: (Type::set_X($t = value) ?? $t).
     */
    private function callStaticSetter(Emitted $target, Emitted $value, Expr $at): Emitted
    {
        if ($this->discarded === $at) {
            return Emitted::value("{$target->setter}{$value->code})", Type::void());
        }
        $temp = $this->temp($at);

        return Emitted::value("({$target->setter}$temp = {$value->code}) ?? $temp)", $target->type);
    }

    /**
     * dict[key] += value, list[i]++: compiled to Op::update() for collection objects, whose elements
     * PHP cannot modify in place. Null for any other target (arrays and strings work natively).
     *
     * @param ?Expr $value the right operand, or null for ++/-- (an operand of 1)
     */
    private function collectionElementUpdate(Expr $target, string $operator, ?Expr $value, Expr $at, bool $returnOld = false): ?Emitted
    {
        if (!$target instanceof ElementAccessExpr || $target->nullConditional || count($target->indexes) !== 1) {
            return null;
        }
        $receiver = $this->expr($target->target);
        $symbol = $this->symbolForType($receiver->type);
        $offsetGet = $symbol !== null ? $this->findMethod($symbol, 'offsetGet') : null;
        if ($symbol === null || $offsetGet === null || $this->indexersOf($symbol) !== []) {
            return null;
        }
        $subst = $symbol->substitutionFor($receiver->type);
        $keyType = isset($offsetGet->params[0]) ? $offsetGet->params[0]->type->substitute($subst) : Type::mixed();
        $elementType = $offsetGet->type->substitute($subst);
        $key = $this->convert($target->indexes[0], $keyType);

        $oldName = $this->temp($at);
        $old = Emitted::value($oldName, $elementType);
        $new = $this->binaryOperation($operator, $old, $value !== null ? $this->expr($value) : Emitted::value('1', Type::int()), $at);
        $narrow = $elementType->isInt() ? $elementType->withNullable(false)->integralName() : null;
        if ($narrow !== null && in_array($narrow, self::NARROW_INTEGRALS, true) && $new->type->isInt()) {
            $new = $this->narrowed($new, $elementType->withNullable(false)); // bytes[0] += 250 wraps, as in C#
        }
        if ($elementType->isChar() && !$new->type->isString()) {
            $new = $this->intToChar($new);
        }
        $code = $this->runtime('Op') . "::update({$this->wrap($receiver, Prec::ATOM)}, {$key->code}, fn ($oldName) => {$new->code}"
            . ($returnOld ? ', returnOld: true' : '') . ')';

        return Emitted::value($code, $elementType);
    }

    /**
     * C#'s CS1612 and CS1654: a member of a struct is assigned through a variable; what a property, an indexer or a
     * method returns is a copy, and a foreach variable is read-only.
     */
    private function requireStructVariable(MemberAccessExpr $e, Emitted $receiver): void
    {
        $symbol = $receiver->kind === 'value' && $receiver->type->kind === 'class' ? $this->symbolForType($receiver->type) : null;
        if ($symbol === null || !$symbol->isStruct || $symbol->external) {
            return;
        }
        $kind = $receiver->local !== null ? $this->scope->kindOf($receiver->local) : null;
        if ($kind === 'foreach' || $kind === 'using') {
            throw $this->error('SP1654', "Cannot modify members of '{$receiver->local}' because it is a '" . ($kind === 'foreach' ? 'foreach iteration variable' : 'using variable') . "'", $e);
        }
        if (!$this->isStructVariable($e->target, $receiver)) {
            $name = match (true) {
                $receiver->member !== null => $receiver->member->owner->csharpName() . '.' . $receiver->member->name,
                $e->target instanceof ElementAccessExpr && $this->elementReceiver !== null => $this->elementReceiver->describe() . '.this[]',
                default => $symbol->csharpName(),
            };
            throw $this->error('SP1612', "Cannot modify the return value of '$name' because it is not a variable", $e->target);
        }
    }

    /**
     * An expression used as an assignment target (variable, property, indexer).
     *
     * @param bool $reference passed as ref or out (CS1657, CS1510) rather than assigned
     */
    private function place(Expr $e, bool $reference = false): Emitted
    {
        // A constant, a foreach variable and a using variable cannot be changed.
        $name = $e instanceof NameExpr ? $e->name : '';
        $kind = $name !== '' && $this->scope->lookup($name) !== null ? $this->scope->kindOf($name) : null;
        $what = match ($kind) {
            'foreach' => 'foreach iteration variable',
            'using' => 'using variable',
            default => null,
        };
        if ($kind === 'const') {
            throw $reference
                ? $this->error('SP1510', 'A ref or out value must be an assignable variable', $e)
                : $this->error('SP0131', 'The left-hand side of an assignment must be a variable, property or indexer', $e);
        }
        if ($what !== null) {
            throw $reference
                ? $this->error('SP1657', "Cannot use '$name' as a ref or out value because it is a '$what'", $e)
                : $this->error('SP1656', "Cannot assign to '$name' because it is a '$what'", $e);
        }
        $tuple = $e instanceof MemberAccessExpr && !$e->nullConditional ? $this->tuplePlace($e) : null;
        if ($tuple !== null) {
            return $tuple;
        }
        $result = match (true) {
            $e instanceof NameExpr => $this->valueOf($this->name($e, 'assign'), $e),
            $e instanceof MemberAccessExpr => $this->valueOf($this->memberAccess($e, 'assign'), $e),
            $e instanceof ElementAccessExpr => $this->elementAccess($e, true),
            default => null,
        };
        if ($e instanceof MemberAccessExpr && $this->memberReceiver !== null) {
            $this->requireStructVariable($e, $this->memberReceiver);
        }
        if ($result?->member?->extensionProperty !== null) {
            throw $this->error('SP0200', "Property or indexer '{$result->member->owner->csharpName()}.{$result->member->extensionProperty}' cannot be assigned to -- it is read only", $e);
        }
        if ($result?->setter !== null) {
            if ($result->member?->isStaticAccessor) {
                $this->requireWritable($result->member, $e);
            }

            return $result;
        }
        if ($result === null || preg_match('/^\$[\w\x80-\xff]+$|->[\w\x80-\xff]+$|::\$[\w\x80-\xff]+$|\]$/', $result->code) !== 1) {
            throw $this->error('SP0131', 'The left-hand side of an assignment must be a variable, property or indexer', $e);
        }
        if ($result->member !== null) {
            $this->requireWritable($result->member, $e);
        }

        return $result;
    }

    private function conditional(ConditionalExpr $e, ?Type $expected): Emitted
    {
        $condition = $this->truth($e->condition);
        $then = $this->expr($e->then, $expected);
        $else = $this->expr($e->else, $expected ?? $then->type);
        if ($expected === null) {
            $this->checkConditionalType($then, $else, $e);
        }

        return Emitted::value(
            $this->wrap($condition, Prec::TERNARY + 1) . ' ? ' . $this->wrap($then, Prec::TERNARY + 1) . ' : ' . $this->wrap($else, Prec::TERNARY + 1),
            $this->unify($then->type, $else->type),
            Prec::TERNARY,
        );
    }

    /**
     * C#'s CS0173: without a target type (var v = c ? 1 : "a"), a conditional expression takes the type
     * one branch converts to; there must be one. With a target type (object o = c ? 1 : "a") C# 9 converts
     * each branch to it instead. Only branches whose types are known (see operandKind()) are checked.
     */
    private function checkConditionalType(Emitted $then, Emitted $else, \SharpPhp\Syntax\Node $at): void
    {
        $a = $this->operandKind($then->type);
        $b = $this->operandKind($else->type);
        if ($a === null || $b === null || ($a === 'null' && $b === 'null')) {
            return;
        }
        if ($a === 'null' || $b === 'null') {
            // null and a value type have no type in common (int? is the target type's business).
            $other = $a === 'null' ? $else : $then;
            $ok = $other->type->nullable || in_array($this->operandKind($other->type), ['string', 'class'], true);
        } else {
            $ok = $this->conversions->isImplicit($then->type, $else->type, $then->type->isInt() && $then->intValue === 0)
                || $this->conversions->isImplicit($else->type, $then->type, $else->type->isInt() && $else->intValue === 0);
        }
        if (!$ok) {
            throw $this->error('SP0173', "Type of conditional expression cannot be determined because there is no implicit conversion between '{$then->type->describe()}' and '{$else->type->describe()}'", $at);
        }
    }

    /**
     * The type of a value that is one of two (the branches of ?:, the arms of a switch expression, the operands of ??):
     * the type when both are equal, the other one made nullable for null, the wider of two integers (long when neither
     * converts to the other), an unsized float for other numbers, the nullable one of a type and its nullable form,
     * and mixed otherwise.
     */
    private function unify(Type $a, Type $b): Type
    {
        if ($a->equals($b)) {
            return $a;
        }
        if ($a->isNull()) {
            return $b->withNullable();
        }
        if ($b->isNull()) {
            return $a->withNullable();
        }
        if ($a->isInt() && $b->isInt()) {
            // cond ? aByte : anInt is an int: the type both convert to.
            $plainA = $a->withNullable(false);
            $plainB = $b->withNullable(false);
            $wider = $this->conversions->isImplicit($plainA, $plainB) ? $plainB : ($this->conversions->isImplicit($plainB, $plainA) ? $plainA : Type::integral('long'));

            return $wider->withNullable($a->nullable || $b->nullable);
        }
        if ($a->isNumeric() && $b->isNumeric()) {
            // c ? 1.5f : n is a float: an integer converts to the other operand's type.
            $real = $a->isFloat() ? $a : $b;
            $other = $a->isFloat() ? $b : $a;
            $type = $other->isFloat() && !$real->withNullable(false)->equals($other->withNullable(false)) ? Type::float() : $real->withNullable(false);

            return $type->withNullable($a->nullable || $b->nullable);
        }
        if ($a->withNullable(false)->equals($b->withNullable(false))) {
            return $a->withNullable();
        }

        return Type::mixed();
    }

    // ------------------------------------------------------------------
    // Type operations
    // ------------------------------------------------------------------

    private function asExpr(AsExpr $e): Emitted
    {
        $value = $this->expr($e->expr);
        $type = $this->resolveType($e->type);

        $reified = $type->kind === 'typeparam' ? $this->reifiedParam((string) $type->param) : null;

        return Emitted::value(
            $reified !== null ? $this->runtime('Op') . "::asType({$value->code}, $reified)" : $this->runtime('Op') . '::as(' . $value->code . ', ' . $this->typeTestOperand($type) . ')',
            $type->withNullable(),
        );
    }

    /** "Foo::class" for classes, a quoted spec for primitives. */
    private function typeTestOperand(Type $type): string
    {
        return $type->isClass() ? $this->classRef((string) $type->class) . '::class' : self::phpString($type->runtimeSpec());
    }

    /**
     * (T)x, C#'s explicit conversions: an object (unknown type) to a number, bool or char is checked at run time
     * (Op::cast()); an integer is narrowed by wrapping (Op::narrow()), a double truncated and saturated
     * (Op::truncate()), a constant folded, or SP0221 when out of range; an enum to its value, a number to an enum
     * (`E::from()`); (float) rounds to single precision; an int to a char by its code; to string only a reference
     * conversion (SP0030 otherwise); to a class nothing for an upcast, else a checked Op::cast().
     */
    private function cast(CastExpr $e): Emitted
    {
        $target = $this->resolveType($e->type);

        return $this->castValue($this->expr($e->expr, $target), $target, $e);
    }

    /** $value converted to $target by C#'s explicit conversion: a cast, or the elements of foreach (T x in xs). */
    private function castValue(Emitted $value, Type $target, Node $e): Emitted
    {
        $source = $value->type;
        // (int?)null, and (string)null: null, of that type.
        if ($source->isNull() && ($target->nullable || !$this->isValueType($target)) && $target->kind !== 'typeparam') {
            return Emitted::value('null', $target->withNullable(), Prec::ATOM);
        }
        if ($source->isNull() && $target->kind !== 'typeparam' && !$target->isUnknown()) {
            throw $this->error('SP0037', "Cannot convert null to '{$target->describe()}' because it is a non-nullable value type", $e);
        }
        $sourceSymbol = $this->symbolForType($source);
        // (int)decimal.MaxValue: a constant that the type does not hold, C#'s CS0031.
        if ($source->isDecimal() && $target->kind === 'int' && $e instanceof \SharpPhp\Syntax\CastExpr && ($decimal = $this->decimalConstant($e->expr, false)) !== null) {
            $name = $target->integralName() === Type::UNSIZED ? 'int' : $target->integralName();
            [$min, $max] = Type::INTEGRAL_RANGES[$name] ?? [PHP_INT_MIN, PHP_INT_MAX];
            $whole = \SharpPhp\Runtime\System\Decimal::truncate($decimal);
            if (\SharpPhp\Runtime\System\Decimal::compare($whole, \SharpPhp\Runtime\System\Decimal::lit((string) $min)) < 0 || \SharpPhp\Runtime\System\Decimal::compare($whole, \SharpPhp\Runtime\System\Decimal::lit((string) $max)) > 0) {
                throw $this->error('SP0031', "Constant value '{$decimal->invariantText()}' cannot be converted to a '{$target->withNullable(false)->describe()}'", $e);
            }
        }
        // (ReadOnlySpan<int>)span, (Span<int>)array, (ReadOnlySpan<char>)text: the implicit span conversions.
        if (($span = $this->conversions->spanClass($source, $target)) !== null) {
            return Emitted::value($this->spanOf($value, $span)->code, $target);
        }
        if (!$this->conversions->isStandardImplicit($source, $target) && !$this->conversions->isExplicit($source, $target, userDefined: false)
            && ($operator = $this->conversions->userConversion($source, $target, explicit: true)) !== null) {
            return $this->castValue($this->conversionCall($operator, $value, $e), $target, $e);
        }

        // bool converts to nothing, and nothing to bool; text does not convert to numbers: (bool)1, (int)true, (int)"5".
        $number = $target->isInt() || $target->isFloat() || $target->isChar();
        if ((($number || $target->isBool()) && $source->isString())
            || ($number && $source->isBool())
            || ($target->isBool() && ($source->isInt() || $source->isFloat() || $source->isChar() || $sourceSymbol?->isEnum() === true))) {
            throw $this->error('SP0030', "Cannot convert type '{$source->describe()}' to '{$target->describe()}'", $e);
        }

        // (int[])o: checked at run time, as any downcast.
        if ($source->isUnknown() && $target->isArray()) {
            return Emitted::value($this->runtime('Op') . '::cast(' . $value->code . ', ' . self::phpString($target->withNullable()->runtimeSpec()) . ')', $target);
        }

        // Unboxing (object -> int, ...) is checked at runtime like in C#.
        if ($source->isUnknown() && in_array($target->kind, ['int', 'float', 'bool', 'char'], true)) {
            return Emitted::value($this->runtime('Op') . '::cast(' . $value->code . ', ' . self::phpString($target->runtimeSpec()) . ')', $target);
        }

        switch ($target->kind) {
            case 'int':
                $plain = $target->withNullable(false);
                if ($source->isInt() || $source->isChar()) {
                    $number = $this->charToInt($value);
                    // (byte)300 as a constant: C#'s CS0221; (byte)x wraps at run time (unchecked).
                    if ($number->intValue !== null) {
                        [$min, $max] = Type::INTEGRAL_RANGES[$plain->integralName()] ?? [PHP_INT_MIN, PHP_INT_MAX];
                        if ($number->intValue < $min || $number->intValue > $max) {
                            throw $this->error('SP0221', "Constant value '{$number->intValue}' cannot be converted to a '{$plain->describe()}' (use 'unchecked' syntax to override)", $e);
                        }

                        return new Emitted($number->code, $target, $number->prec, intValue: $number->intValue);
                    }
                    if ($this->conversions->isImplicit($number->type->withNullable(false), $plain)) {
                        return new Emitted($number->code, $target, $number->prec);
                    }

                    return $this->narrowed($number, $plain);
                }
                if ($sourceSymbol !== null && $sourceSymbol->isEnum()) {
                    return $this->narrowed(Emitted::value($this->wrap($value, Prec::ATOM) . '->value', Type::int()), $plain);
                }

                // A constant: (int)3.9 is the constant 3; out of the type's range it is C#'s CS0221
                // (also (int)double.NaN, (long)double.MaxValue, (int)float.PositiveInfinity).
                $constant = $source->kind === 'float' ? $this->floatingConstant($value) : null;
                if ($constant !== null) {
                    [$min, $max] = Type::INTEGRAL_RANGES[$plain->integralName()] ?? [PHP_INT_MIN, PHP_INT_MAX];
                    $whole = $constant < 0 ? ceil($constant) : floor($constant);
                    if ($whole < $min || $whole > $max || !is_finite($constant)) {
                        throw $this->error('SP0221', "Constant value '" . \SharpPhp\Runtime\Op::shortest($constant) . "' cannot be converted to a '{$plain->describe()}' (use 'unchecked' syntax to override)", $e);
                    }
                    $folded = (int) $whole;

                    return new Emitted((string) $folded, $target, $folded < 0 ? Prec::UNARY : Prec::ATOM, intValue: $folded);
                }
                // (int)3.9 is 3; out of range a double saturates (.NET 9): (int)3e10 is int.MaxValue,
                // (uint)-1.0 is 0. byte, short, ... go through int: (byte)300.7 is 44.
                $name = $plain->integralName();
                if ($this->overflow === true && $source->kind === 'float') {
                    // checked((int)1e20): OverflowException, as C#'s checked conversion.
                    return Emitted::value($this->runtime('Op') . '::checkedTruncate(' . $value->code . ", '" . ($name === Type::UNSIZED ? 'int' : $name) . "')", $target);
                }
                $via = in_array($name, ['long', 'ulong', 'uint'], true) ? $name : 'int';
                $truncated = Emitted::value($this->runtime('Op') . '::truncate(' . $value->code . ", '$via')", $target);

                return in_array($name, self::NARROW_INTEGRALS, true) && $name !== 'uint'
                    ? $this->narrowed($truncated, $plain) : $truncated;
            case 'float':
                // (float)x is rounded to single precision; (double)f and (decimal)d keep the value.
                $plainTarget = $target->withNullable(false);
                if ($source->isFloat() && $source->floatingName() === $plainTarget->floatingName()) {
                    return new Emitted($value->code, $target, $value->prec);
                }
                $double = $source->isFloat() ? $value : Emitted::value('(float) ' . $this->wrap($this->charToInt($value), Prec::UNARY), Type::float(), Prec::UNARY);

                return $plainTarget->floatingName() === 'float'
                    ? Emitted::value($this->runtime('Op') . "::single({$double->code})", $target)
                    : new Emitted($double->code, $target, $double->prec);
            case 'bool':
                return $source->isBool() ? $value : Emitted::value('(bool) ' . $this->wrap($value, Prec::UNARY), Type::bool(), Prec::UNARY);
            case 'char':
                return $source->isChar() ? $value : $this->intToChar($this->charToInt($value));
            case 'string':
                // A reference conversion, as in C#: null stays null, an object must hold a string
                // (InvalidCastException otherwise); numbers and other types have none (CS0030).
                if ($source->isString() || $source->isNull()) {
                    return new Emitted($value->code, $target, $value->prec);
                }
                if ($source->isUnknown() || $source->kind === 'typeparam' || ($sourceSymbol !== null && $sourceSymbol->external && !self::isRuntimeLibrary($sourceSymbol))) {
                    return Emitted::value($this->runtime('Op') . '::cast(' . $value->code . ", 'string')", $target);
                }
                throw $this->error('SP0030', "Cannot convert type '{$source->describe()}' to 'string'", $e);
            case 'class':
                $symbol = $this->symbols->find((string) $target->class);
                if ($symbol !== null && $symbol->isEnum() && $source->isNumeric()) {
                    return Emitted::value($this->classRef($symbol->fqn) . '::from(' . $value->code . ')', $target);
                }
                if ($source->isClass() && $this->symbols->isSubtypeOf((string) $source->class, (string) $target->class)) {
                    return Emitted::value($value->code, $target, $value->prec);
                }

                return Emitted::value($this->runtime('Op') . '::cast(' . $value->code . ', ' . $this->typeTestOperand($target) . ')', $target);
            default:
                return Emitted::value($value->code, $target, $value->prec);
        }
    }

    /** .NET names of the C# keyword types, for typeof(long).Name == "Int64". */
    private const KEYWORD_TYPE_NAMES = [
        'int' => 'Int32', 'long' => 'Int64', 'short' => 'Int16', 'byte' => 'Byte', 'sbyte' => 'SByte',
        'uint' => 'UInt32', 'ulong' => 'UInt64', 'ushort' => 'UInt16', 'float' => 'Single', 'double' => 'Double',
        'decimal' => 'Decimal', 'bool' => 'Boolean', 'char' => 'Char', 'string' => 'String', 'object' => 'Object',
    ];

    private function typeOf(TypeOfExpr $e): Emitted
    {
        $type = $this->resolveType($e->type);
        $typeClass = $this->runtime('System\\Type');
        $reified = $type->kind === 'typeparam' ? $this->reifiedParam((string) $type->param) : null;
        if ($reified !== null) {
            return Emitted::value("$typeClass::ofArgument($reified)", self::systemType());
        }
        $code = $type->isClass() && !$type->isTuple()
            ? "$typeClass::ofClass(" . $this->classRef((string) $type->class) . '::class)'
            : "$typeClass::named(" . self::phpString($this->dotNetName($e->type, $type)) . ')';
        // typeof(List<int>): the generic type with its type arguments.
        if ($type->isClass() && !$type->isTuple() && $type->args !== [] && $e->type->unbound === 0 && $this->symbolForType($type)?->kind !== 'delegate') {
            $code .= '->makeGenericType(' . implode(', ', array_map(fn (Type $arg): string => "$typeClass::named(" . self::phpString($this->netTypeName($arg)) . ')', $type->args)) . ')';
        }

        return Emitted::value($code, self::systemType());
    }

    /** "System.Int64" for long, "System.Int32[]" for int[], the parameter name for T. */
    private function dotNetName(TypeRef $ref, Type $type): string
    {
        return match (true) {
            $type->isTuple() => 'System.ValueTuple`' . count($type->args) . '[' . implode(',', array_map($this->netTypeName(...), $type->args)) . ']',
            str_starts_with($ref->name, '[') => $this->dotNetName($ref->args[0], $type->element()) . $ref->name,
            isset(self::KEYWORD_TYPE_NAMES[$ref->name]) => 'System.' . self::KEYWORD_TYPE_NAMES[$ref->name],
            $type->kind === 'typeparam' => (string) $type->param,
            $type->isClass() => Names::csharpName((string) $type->class),
            default => \SharpPhp\Runtime\TypeName::ofSpec($type->withNullable(false)->runtimeSpec()),
        };
    }

    private static function systemType(): Type
    {
        return Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Type');
    }

    /** record with { Name = value }: a copy with some members changed (the constructor does not run). */
    private function withExpr(WithExpr $e): Emitted
    {
        $target = $this->expr($e->target);
        if ($target->type->isTuple()) {
            return $this->tupleWith($target, $e);
        }
        $symbol = $this->symbolForType($target->type);
        $anonymous = $target->type->isAnonymous();
        if ($symbol === null && !$target->type->isUnknown() || $symbol !== null && !$symbol->isRecord && !$symbol->isStruct && !$anonymous) {
            throw $this->error('SP8858', "The receiver type '{$target->type->describe()}' is not a valid record type and is not a struct type.", $e);
        }

        $pairs = [];
        foreach ($e->initializer->items as $item) {
            $memberType = Type::mixed();
            if ($symbol !== null) {
                $member = $this->symbols->findMember($symbol, (string) $item->name);
                if ($member === null || !$member->isValue()) {
                    throw $this->error('SP0117', "'{$symbol->csharpName()}' does not contain a definition for '{$item->name}'", $item);
                }
                $this->requireAccessible($member, $item);
                if (!$anonymous) {
                    $this->requireWritable($member, $item, initializer: true);
                }
                $memberType = $member->type->substitute($member->owner->substitutionFor($target->type));
            }
            $pairs[] = self::phpString((string) $item->name) . ' => ' . $this->convert($item->values[0], $memberType)->code;
        }

        if ($anonymous) {
            return Emitted::value($this->wrap($target, Prec::ATOM) . '->with([' . implode(', ', $pairs) . '])', $target->type->withNullable(false));
        }

        return Emitted::value($this->runtime('Op') . "::with({$target->code}, [" . implode(', ', $pairs) . '])', $target->type->withNullable(false));
    }

    private function nameOf(NameOfExpr $e): Emitted
    {
        $name = match (true) {
            $e->expr instanceof NameExpr => $e->expr->name,
            $e->expr instanceof MemberAccessExpr => $e->expr->name,
            $e->expr instanceof PredefinedTypeExpr => $e->expr->keyword,
            default => throw $this->error('SP8081', 'Expression does not have a name', $e),
        };
        if ($e->expr instanceof NameExpr) {
            $this->name($e->expr, 'nameof'); // validates that the name exists
        }

        return Emitted::value(self::phpString($name), Type::string());
    }

    /**
     * default(T): 0, 0.0, false, '\0'; an enum's member of value 0 (PHP enums hold only their members, so
     * an enum without one gives null); new T() for a struct of the runtime library (DateTime.MinValue,
     * TimeSpan.Zero); null for every other type, and for every nullable one (default(int?)).
     */
    private function defaultValue(?Type $type): Emitted
    {
        if ($type !== null && $type->nullable) {
            return Emitted::value('null', $type);
        }
        $symbol = $type !== null && $type->isClass() ? $this->symbolForType($type) : null;
        if ($type !== null && $symbol !== null && $symbol->isEnum() && $this->isIntBackedEnum($symbol)) {
            return Emitted::value($this->classRef($symbol->fqn) . '::tryFrom(0)', $type);
        }
        if ($type !== null && $type->isTuple()) {
            return $this->newTuple('[' . implode(', ', array_map(fn (Type $t): string => $this->defaultValue($t)->code, $type->args)) . ']', $type);
        }
        if ($type !== null && $symbol !== null && $symbol->isStruct && $symbol->external) {
            // A runtime struct's default value: Guid.Empty, TimeSpan.Zero, DateTime.MinValue.
            foreach (['Empty', 'Zero', 'MinValue'] as $name) {
                $member = $symbol->members[$name] ?? null;
                // (Not ImmutableArray.Empty, a getter: default(ImmutableArray<int>) is the one without an array.)
                if ($member !== null && $member->isStatic && $member->kind === 'property' && !$member->isStaticAccessor) {
                    return Emitted::value($this->classRef($symbol->fqn) . '::$' . $name, $type);
                }
            }

            // default(KeyValuePair<string, int>): of its type arguments.
            $args = array_filter($symbol->constructorParams ?? [], static fn (ParameterSymbol $p): bool => !$p->optional) !== []
                ? implode(', ', array_map(fn (Type $arg): string => $this->defaultValue($arg)->code, $type->args))
                : '';

            return Emitted::value('new ' . $this->classRef($symbol->fqn) . "($args)", $type);
        }
        if ($type !== null && $symbol !== null && $symbol->isStruct && !$symbol->external) {
            // default(Point) of a struct: every field at its default, no constructor run.
            return Emitted::value($this->runtime('Op') . '::defaultStruct(' . $this->classRef($symbol->fqn) . '::class)', $type);
        }

        return match ($type?->kind) {
            'int' => Emitted::value('0', Type::int()),
            'float' => Emitted::value('0.0', Type::float()),
            'bool' => Emitted::value('false', Type::bool()),
            'char' => Emitted::value('"\\0"', Type::char()),
            default => Emitted::value('null', $type?->withNullable() ?? Type::null()),
        };
    }

    /** Project enums compile to int-backed PHP enums; a PHP library's enum may be backed by strings, or not at all. */
    private function isIntBackedEnum(TypeSymbol $symbol): bool
    {
        if (!$symbol->external) {
            return true;
        }

        return enum_exists($symbol->fqn) && (string) (new \ReflectionEnum($symbol->fqn))->getBackingType() === 'int';
    }

    private function thisExpr(ThisExpr $e): Emitted
    {
        if ($this->class === null || $this->fn === null || $this->fn->isStatic) {
            throw $this->error('SP0026', "Keyword 'this' is not valid in a static property, static method, or static field initializer", $e);
        }

        return Emitted::value('$this', Type::class($this->class->fqn, array_values($this->class->typeParamTypes)));
    }

    // ------------------------------------------------------------------
    // Object creation
    // ------------------------------------------------------------------

    /** new T(): the class that T stands for. */
    private function newTypeParam(NewExpr $e, Type $type): Emitted
    {
        $code = $this->reifiedParam((string) $type->param);
        $constraints = $this->class->constraints[(string) $type->param] ?? [];
        for ($fn = $this->fn; $fn !== null; $fn = $fn->parent) {
            array_push($constraints, ...($fn->member->constraints[(string) $type->param] ?? []));
        }
        if (!in_array('new()', $constraints, true) && !in_array('struct', $constraints, true) && !in_array('unmanaged', $constraints, true)) {
            throw $this->error('SP0304', "Cannot create an instance of the variable type '{$type->param}' because it does not have the new() constraint", $e);
        }
        if ($e->args !== []) {
            throw $this->error('SP0417', "'{$type->param}': cannot provide arguments when creating an instance of a variable type", $e);
        }
        if ($code === null) {
            throw $this->error('SP1010', "'new {$type->param}()' is not supported here: what {$type->param} stands for is not known at run time", $e);
        }
        $created = $this->runtime('Op') . "::create($code)";
        $symbol = $this->symbolForType($type);
        if ($e->initializer === null || $e->initializer->items === [] || $symbol === null) {
            return Emitted::value($created, $type);
        }

        return $this->initialized($created, $type, $symbol, $e->initializer);
    }

    /** CS9035: a member declared required that neither the object initializer nor the constructor sets. */
    private function requireMembers(\SharpPhp\Semantics\TypeSymbol $symbol, ?MemberSymbol $constructor, NewExpr $e): void
    {
        foreach ($constructor->attributes ?? [] as $attribute) {
            if ($attribute->is('SetsRequiredMembers')) {
                return;
            }
        }
        $set = array_map(static fn (InitializerItem $item): ?string => $item->kind === 'member' && $item->nested === null ? $item->name : null, $e->initializer->items ?? []);
        foreach ($this->symbols->requiredMembers($symbol) as $member) {
            if (!in_array($member->name, $set, true)) {
                throw $this->error('SP9035', "Required member '{$member->owner->csharpName()}.{$member->name}' must be set in the object initializer or attribute constructor.", $e);
            }
        }
    }

    private function newExpr(NewExpr $e, ?Type $expected): Emitted
    {
        // new string('-', 5), new string(chars): C#'s string constructors.
        if ($e->type !== null && in_array($e->type->name, ['string', 'String', 'System.String'], true) && $e->initializer === null) {
            $string = $this->runtime('System\\String_');
            [$code, $values] = $this->arguments($e->args, [], runtime: true);
            $shapes = array_map(static fn (Emitted $v): string => $v->type->isChar() || $v->type->isString() ? 'char' : ($v->type->kind === 'array' ? 'array' : ($v->type->isInt() ? 'int' : '?')), $values);
            if (!in_array(implode(',', $shapes), ['char,int', 'array', 'array,int,int'], true)) {
                throw $this->error('SP1729', "'string' does not contain a constructor that takes these arguments (use new string(char c, int count) or new string(char[] value))", $e);
            }

            $code = implode(', ', array_map(fn (Emitted $v): string => $this->itemsOf($v), $values));

            return Emitted::value("$string::__new($code)", Type::string());
        }
        // new object(): a plain object (a lock, a sentinel, a key of a ConditionalWeakTable).
        if ($e->type !== null && in_array($e->type->name, ['object', 'Object', 'System.Object'], true) && $e->type->args === []) {
            if ($e->args !== [] || $e->initializer !== null) {
                throw $this->error('SP1729', "'object' does not contain a constructor that takes " . count($e->args) . ' arguments', $e);
            }

            return Emitted::value('new \\stdClass()', Type::mixed());
        }
        $type = $e->type !== null ? $this->resolveType($e->type) : $expected?->withNullable(false);
        // new ValueTask<int>(5): a completed task.
        if ($e->type !== null && preg_match('/(^|\.)ValueTask$/', $e->type->name) === 1 && $type?->class === self::TASK_CLASS) {
            $type = Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Threading\\Tasks\\ValueTask', $type->args);
        }
        // new Transform(Twice), new Action(() => ...): a delegate made from a method or a lambda.
        if ($type !== null && $type->kind === 'closure' && $e->initializer === null) {
            if (count($e->args) !== 1 || $e->args[0]->name !== null || $e->args[0]->modifier !== null) {
                throw $this->error('SP0149', 'Method name expected', $e);
            }

            return $this->convert($e->args[0]->value, $type);
        }
        if ($type !== null && $type->kind === 'typeparam') {
            return $this->newTypeParam($e, $type);
        }
        if ($type === null || !$type->isClass()) {
            throw $this->error('SP8754', $type === null
                ? "There is no target type for 'new()'"
                : "Cannot create an instance of '{$type->describe()}'", $e);
        }
        $symbol = $this->symbols->find((string) $type->class);
        if ($symbol === null) {
            throw $this->error('SP0246', "The type '{$type->describe()}' could not be found", $e);
        }
        if ($symbol->isInterface() || $symbol->isAbstract) {
            throw $this->error('SP0144', "Cannot create an instance of the abstract type or interface '{$symbol->csharpName()}'", $e);
        }
        if ($symbol->isEnum()) {
            throw $this->error('SP0144', "Cannot create an instance of the enum type '{$symbol->csharpName()}'", $e);
        }
        if ($symbol->isStatic) {
            throw $this->error('SP0712', "Cannot create an instance of the static class '{$symbol->csharpName()}'", $e);
        }

        $class = $this->classRef($symbol->fqn);
        $inaccessible = $this->access->constructorViolation($symbol, $this->class);
        if ($inaccessible !== null) {
            throw $this->violation($inaccessible, $e);
        }
        $ctorParams = $this->symbols->constructorParams($symbol);
        $parameterless = array_filter($symbol->constructors, static fn (MemberSymbol $c): bool => $c->params === []) !== [];
        $overload = $symbol->isStruct && $e->args === [] && !$parameterless ? null : $this->constructorOverload($symbol, $e->args, $e, $type);
        if ($overload !== null) {
            $ctorParams = $overload[0]->params;
        }
        if ($ctorParams !== null) {
            $this->recordCall($e->argumentsLine, $e->argumentsColumn, $e->args, $symbol->shortName(), $ctorParams, null, $symbol->substitutionFor($type), $overload[0] ?? $symbol->constructors[0] ?? null, $symbol->constructors);
        }
        if ($symbol->isStruct && $e->args === [] && $ctorParams !== null && $ctorParams !== [] && !$ctorParams[0]->optional) {
            // A struct always has new P(): every field at its default, whatever constructors it declares.
            $this->requireMembers($symbol, null, $e);
            $default = $this->defaultValue($type->withNullable(false));

            return ($e->initializer->items ?? []) === [] || $e->initializer === null
                ? $default
                : $this->initialized($default->code, $type, $symbol, $e->initializer);
        }
        if ($ctorParams !== null) {
            $name = $symbol->csharpName();
            $this->checkArguments($e->args, $ctorParams, $name, $this->signature("$name.{$symbol->shortName()}", $ctorParams), $e, constructor: true, runtime: self::isRuntimeLibrary($symbol));
        }
        $this->requireMembers($symbol, $overload[0] ?? $symbol->constructors[0] ?? null, $e);
        [$args] = $this->arguments($e->args, $ctorParams ?? [], $symbol->substitutionFor($type), runtime: $symbol->external, phpCode: self::isPhpCode($symbol));
        if ($overload !== null && !$overload[0]->owner->external) {
            $args .= ($args !== '' ? ', ' : '') . "overload: {$overload[1]}";
        }
        foreach ($symbol->external ? [] : $symbol->reified as $param) {
            $index = (int) array_search($param, $symbol->typeParams, true);
            $spec = isset($type->args[$index]) ? $this->typeArgument($type->args[$index]) : null;
            if ($spec !== null) {
                $args .= ($args !== '' ? ', ' : '') . "type$param: $spec";
            }
        }
        $of = $this->collectionElementSpec($type, $symbol);
        $items = $e->initializer->items ?? [];
        $elementType = $this->elementTypeOf($type);

        // new List<int> { 1, 2, 3 }  =>  new List_([1, 2, 3], of: 'int')
        if ($items !== [] && $args === '' && $of !== null && self::isMadeOfElements($symbol)
            && array_reduce($items, static fn (bool $c, InitializerItem $i): bool => $c && $i->kind === 'element', true)) {
            $elements = array_map(fn (InitializerItem $i): string => $this->convert($i->values[0], $elementType)->code, $items);

            return Emitted::value("new $class([" . implode(', ', $elements) . "], of: $of)", $type);
        }

        // (A callback: array_filter() alone would drop the argument list "0", new Num(0).)
        $argList = implode(', ', array_filter([$args, $of !== null ? "of: $of" : ''], static fn (string $part): bool => $part !== ''));
        $code = "new $class($argList)";
        if ($items === [] || $e->initializer === null) {
            return Emitted::value($code, $type);
        }

        return $this->initialized($code, $type, $symbol, $e->initializer);
    }

    /**
     * $code (a new object, or a member's value for a nested initializer) with the initializer applied:
     * Op::init(obj, [members]), Op::collect(list, [elements]), Op::addPairs / Op::setIndexes (dictionaries).
     */
    private function initialized(string $code, Type $type, \SharpPhp\Semantics\TypeSymbol $symbol, \SharpPhp\Syntax\Initializer $initializer): Emitted
    {
        $items = $initializer->items;
        $elementType = $this->elementTypeOf($type);
        // new Person { |: the editor completes the members to set there.
        foreach ($items as $i => $item) {
            $value = $item->values[0] ?? null;
            if ($this->model !== null && $item->kind === 'element' && $value instanceof NameExpr && $value->name === \SharpPhp\Compiler\SemanticModel::PLACEHOLDER
                && $type->kind === 'class' && $this->symbols->elementType($type) === null) {
                $this->model->receiver($this->file, $value, 'initializer', $type, $symbol, null, $this->class, $this->ctx);
                unset($items[$i]);
            }
        }
        $items = array_values($items);
        if ($items === []) {
            return Emitted::value($code, $type);
        }
        $kinds = array_unique(array_map(static fn (InitializerItem $i): string => $i->kind, $items));
        if (count($kinds) > 1) {
            throw $this->error('SP0747', 'Invalid initializer member declarator: object and collection initializers cannot be mixed', $initializer);
        }
        $op = $this->runtime('Op');
        $kind = $kinds[0];

        if ($kind === 'member') {
            $pairs = [];
            $nested = [];
            foreach ($items as $item) {
                $member = $this->symbols->findMember($symbol, (string) $item->name);
                if ($member === null && !$symbol->external) {
                    throw $this->error('SP0117', "'{$symbol->csharpName()}' does not contain a definition for '{$item->name}'", $item);
                }
                if ($member !== null) {
                    // new Person { Name = name }: Name, for find usages and rename.
                    $this->model?->reference($this->file, $item, (string) $item->name, $member->kind, $member->type, $member);
                    $this->requireAccessible($member, $item);
                    if ($item->nested === null) {
                        $this->requireWritable($member, $item, initializer: true);
                    }
                }
                $memberType = $member !== null ? $member->type->substitute($this->symbols->typeArguments($member->owner, $type)) : Type::mixed();
                if ($item->nested !== null) {
                    // Items = { "a", "b" } adds to the list the member already holds; Address = { City = "X" }
                    // sets members of the object it holds. The member is read, not assigned.
                    $memberSymbol = $this->symbolForType($memberType);
                    if ($memberSymbol === null) {
                        throw $this->error('SP1918', "Members of '{$item->name}' cannot be initialized with an object or collection initializer: its type '{$memberType->describe()}' is not a class", $item);
                    }
                    if ($item->nested->items === []) {
                        continue; // Items = { } does nothing
                    }
                    $value = $this->fn !== null ? $this->fn->temp('member') : '$__member';
                    $applied = $this->initialized($value, $memberType, $memberSymbol, $item->nested);
                    $nested[] = self::phpString((string) $item->name) . " => fn ($value) => {$applied->code}";
                    continue;
                }
                $pairs[] = self::phpString((string) $item->name) . ' => ' . $this->convert($item->values[0], $memberType)->code;
            }

            return Emitted::value("$op::init($code, [" . implode(', ', $pairs) . ']' . ($nested !== [] ? ', [' . implode(', ', $nested) . ']' : '') . ')', $type);
        }

        if ($kind !== 'index' && self::isRuntimeLibrary($symbol) && $this->findMethod($symbol, 'Add') === null && $this->extensions->best($type, $this->ctx, 'Add') === []) {
            throw $this->error('SP1061', "'{$type->describe()}' does not contain a definition for 'Add'", $initializer);
        }
        $keyType = $type->args[0] ?? Type::mixed();
        $valueType = $type->args[1] ?? Type::mixed();
        $indexers = $this->indexersOf($symbol);
        if ($kind === 'index' && count($indexers) === 1) {
            $subst = $symbol->substitutionFor($type);
            $keyType = $indexers[0]['member']->params[0]->type->substitute($subst);
            $valueType = $indexers[0]['member']->type->substitute($subst);
        }
        $entries = [];
        foreach ($items as $item) {
            $entries[] = match ($kind) {
                'element' => $this->convert($item->values[0], $elementType)->code,
                'pair' => '[' . implode(', ', array_map(
                    fn (Expr $v, int $i): string => $this->copied($this->expr($v, $i === 0 ? $keyType : $valueType))->code,
                    $item->values,
                    array_keys($item->values),
                )) . ']',
                'index' => '[' . $this->convert($item->key ?? throw new \LogicException('An index initializer has a key'), $keyType)->code . ', ' . $this->convert($item->values[0], $valueType)->code . ']',
                default => throw new \LogicException("Unexpected initializer kind '$kind'"),
            };
        }
        $helper = ['element' => 'collect', 'pair' => 'addPairs', 'index' => 'setIndexes'][$kind];

        return Emitted::value("$op::$helper($code, [" . implode(', ', $entries) . '])', $type);
    }

    private static function isMadeOfElements(TypeSymbol $symbol): bool
    {
        $prefix = Names::RUNTIME_NAMESPACE . '\\System\\Collections\\Generic\\';

        return str_starts_with($symbol->fqn, $prefix) && in_array(substr($symbol->fqn, strlen($prefix)), self::MADE_OF_ELEMENTS, true);
    }

    /** "of:" argument for runtime-checked generic collections, or null. */
    private function collectionElementSpec(Type $type, \SharpPhp\Semantics\TypeSymbol $symbol): ?string
    {
        if (!$symbol->takesTypeArguments || $type->args === []) {
            return null;
        }
        $specs = array_map(static fn (Type $t): string => self::phpString($t->runtimeSpec()), $type->args);

        return count($specs) === 1 ? $specs[0] : '[' . implode(', ', $specs) . ']';
    }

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

        $sizes = array_map(fn (Expr $size): Emitted => $this->convert($size, Type::int()), $e->sizes);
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
                $code = $this->classRef(Type::ARRAY_CLASS) . '::multi([' . implode(', ', array_map(static fn (Emitted $s): string => $s->code, $sizes)) . '], '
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
            throw $this->error('SP0847', "An array initializer of length '{$sizes[0]->intValue}' is expected", $e);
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
            $values = array_map(fn (Expr $element): Emitted => $this->expr($element), $expressions);
            $best = $this->bestCommonType(array_map(static fn (Emitted $v): Type => $v->type, $values));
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

    /**
     * { { 1, 2 }, { 3, 4 } } of an int[,]: its elements in one list, with the length of each dimension.
     *
     * @param list<Emitted> $sizes
     */
    private function multiArrayInitializer(ArrayCreationExpr $e, ?Type $elementType, int $rank, array $sizes): Emitted
    {
        $lengths = [];
        $leaves = [];
        $collect = function (ArrayCreationExpr $level, int $depth) use (&$collect, &$lengths, &$leaves, $rank): void {
            $elements = $level->elements ?? [];
            $lengths[$depth] ??= count($elements);
            if ($lengths[$depth] !== count($elements)) {
                throw $this->error('SP0847', "An array initializer of length '{$lengths[$depth]}' is expected", $level);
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
                throw $this->error('SP0847', "An array initializer of length '{$size->intValue}' is expected", $e);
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

        return $spec !== null ? self::phpString($spec) : null;
    }

    /** A C# array around a PHP one. */
    private function newArray(string $items, Type $element): Emitted
    {
        $spec = $this->arraySpec($element);

        return new Emitted('new ' . $this->classRef(Type::ARRAY_CLASS) . "($items" . ($spec !== null ? ", $spec" : '') . ')', Type::array($element), items: $items);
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
                    throw $this->error('SP0029', "Cannot implicitly convert type '{$type->describe()}' to '{$elementType->describe()}'", $element);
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
            $type = Type::class((string) $list?->fqn, [$elementType ?? Type::mixed()]);
            $of = $list !== null ? $this->collectionElementSpec($type, $list) : null;

            return Emitted::value('new ' . $this->classRef((string) $type->class) . "($array" . ($of !== null ? ", of: $of" : '') . ')', $type);
        }

        if ($expected?->isArray() === true && $expected->rank() > 1) {
            throw $this->error('SP9174', "Cannot initialize type '{$expected->describe()}' with a collection expression because the type is not constructible.", $e);
        }
        if ($expected !== null && ($expected->kind === 'iterable' || $expected->isPhpArray())) {
            return new Emitted($this->newArray($array, $elementType ?? Type::mixed())->code, $expected->isPhpArray() ? Type::array($elementType ?? Type::mixed()) : Type::array($elementType ?? Type::mixed()), items: $array);
        }

        return $this->newArray($array, $elementType ?? Type::mixed());
    }

    /** await task => Task::await($task): the T of Task<T> (void for Task). */
    private function awaitExpr(AwaitExpr $e): Emitted
    {
        if ($this->fn === null || !$this->fn->isAsync) {
            throw $this->error('SP4034', "The 'await' operator can only be used within an async lambda expression. Consider marking this lambda expression with the 'async' modifier.", $e);
        }
        $task = $this->expr($e->operand);
        $type = $task->type;
        $result = match (true) {
            $type->isUnknown() => Type::mixed(),
            $type->kind === 'class' && (strcasecmp((string) $type->class, self::TASK_CLASS) === 0 || $this->symbols->isSubtypeOf((string) $type->class, self::TASK_CLASS)) => $type->args[0] ?? Type::void(),
            $type->kind === 'void' => throw $this->error('SP4008', "Cannot await 'void'", $e),
            default => throw $this->error('SP1061', "'{$type->describe()}' does not contain a definition for 'GetAwaiter' (only tasks can be awaited)", $e),
        };

        return Emitted::value($this->classRef(self::TASK_CLASS) . '::await(' . $task->code . ')', $result);
    }

    /** new { Id = 1, name }: a runtime AnonymousObject; its static type knows the properties and their types. */
    private function anonymousObject(AnonymousObjectExpr $e): Emitted
    {
        $properties = [];
        $items = [];
        $numbers = [];
        foreach ($e->names as $i => $name) {
            $node = $e->values[$i];
            if ($node instanceof LambdaExpr) {
                throw $this->error('SP0828', 'Cannot assign lambda expression to anonymous type property', $node);
            }
            $value = $this->expr($node);
            if ($value->type->isNull() || $value->type->kind === 'void') {
                $what = $value->type->isNull() ? '<null>' : 'void';
                throw $this->error('SP0828', "Cannot assign '$what' to anonymous type property", $node);
            }
            $properties[$name] = $value->type;
            $items[] = self::phpString($name) . ' => ' . $value->code;
            if ($value->type->kind === 'float') {
                // ToString() writes a double, float or decimal as its type does: the runtime is told which.
                $numbers[] = self::phpString($name) . ' => ' . self::phpString(match ($value->type->floatingName()) {
                    'float' => 'float',
                    'decimal' => 'decimal',
                    default => 'double',
                });
            }
        }

        return Emitted::value(
            'new ' . $this->runtime('AnonymousObject') . '([' . implode(', ', $items) . ']' . ($numbers === [] ? '' : ', [' . implode(', ', $numbers) . ']') . ')',
            $this->symbols->anonymousType($properties),
        );
    }

    // ------------------------------------------------------------------
    // Lambdas
    // ------------------------------------------------------------------

    private function lambda(LambdaExpr $e, ?Type $expected): Emitted
    {
        $context = new LambdaContext();
        $expectedParams = $expected !== null && $expected->kind === 'closure' ? array_slice($expected->args, 0, -1) : [];
        $expectedReturn = $expected !== null && $expected->kind === 'closure' && $expected->args !== [] ? $expected->closureReturn() : null;
        // async () => ...: the body returns the T of the Task<T> the delegate returns.
        if ($e->isAsync && $expectedReturn !== null) {
            $expectedReturn = $expectedReturn->isUnknown() ? null : ($this->asyncResultType($expectedReturn)
                ?? throw $this->error('SP4010', "Cannot convert async lambda expression to delegate type returning '{$expectedReturn->describe()}'", $e));
        }

        $outer = $this->flow->save();
        $this->flow->restore($outer ?? []); // a lambda in unreachable code is still checked
        try {
            return $this->lambdaInScope($e, $context, $expectedParams, $expectedReturn);
        } finally {
            $this->flow->restore($outer); // a lambda may never run: its assignments do not count
        }
    }

    /**
     * @param list<Type> $expectedParams
     */
    private function lambdaInScope(LambdaExpr $e, LambdaContext $context, array $expectedParams, ?Type $expectedReturn): Emitted
    {
        return $this->inScope(function () use ($e, $context, $expectedParams, $expectedReturn): Emitted {
            $params = [];
            $paramTypes = [];
            foreach ($e->params as $i => $param) {
                $type = $param->type !== null ? $this->resolveType($param->type) : ($expectedParams[$i] ?? Type::mixed());
                $decl = $param->type !== null ? $this->signatureTypeDecl($type) . ' ' : '';
                $ref = in_array($param->modifier, ['ref', 'out'], true) ? '&' : '';
                $params[] = $decl . $ref . '$' . $param->name . ($param->default !== null ? ' = ' . $this->constantValue($param->default, $type) : '');
                $paramTypes[] = $type;
                $this->declareLocal($param->name, $type, $param, kind: 'parameter');
            }
            foreach ($e->queryVariables as $i => $variable) {
                $tuple = $e->params[0]->name;
                $elements = $paramTypes[0]->isTuple() ? $paramTypes[0]->args : [];
                $this->scope->declareAlias($variable, $elements[$i] ?? Type::mixed(), "\$$tuple" . "->items[$i]", $tuple);
            }
            $paramCode = implode(', ', $params);

            $outerFn = $this->fn;
            $static = $e->isStatic || $this->class === null || $outerFn === null || $outerFn->isStatic;
            $function = new FunctionContext($static, $expectedReturn ?? Type::mixed(), $outerFn->typeParams ?? [], $outerFn);
            $function->isAsync = $e->isAsync;
            $task = $this->classRef(self::TASK_CLASS);

            if ($e->body instanceof Block) {
                $outerWriter = $this->w;
                $this->w = new CodeWriter();
                $this->w->sourceLine = $outerWriter->sourceLine;
                $this->w->indent();
                if ($e->isAsync) {
                    $this->w->indent(); // the body goes inside Task::async(function () { ... })
                }
                try {
                    $this->inFunction($function, function () use ($e, $paramTypes): void {
                        foreach ($e->params as $i => $param) {
                            // A struct parameter is the lambda's own copy (the caller may be a list's ForEach).
                            if ($param->modifier === null && $this->isMutableStruct($paramTypes[$i])) {
                                $this->w->line("\${$param->name} = " . $this->copied(Emitted::value('$' . $param->name, $paramTypes[$i]))->code . ';');
                            }
                        }
                        $this->statements($e->body->statements);
                    });
                    if ($this->flow->isReachable() && $expectedReturn !== null && !$expectedReturn->isUnknown() && $expectedReturn->kind !== 'void') {
                        $delegate = $this->delegateName(Type::closure([...$paramTypes, $expectedReturn]));
                        throw $this->error('SP1643', "Not all code paths return a value in lambda expression of type '$delegate'", $e);
                    }
                    $body = $this->w->embedded();
                } finally {
                    $this->w = $outerWriter;
                }
                if ($e->isAsync) {
                    // The task runs the body: function (x) use (...) { return Task::async(function () use (x, ...) { body }); }
                    $use = $this->useClause($context, array_map(static fn ($p): string => $p->name, $e->params));
                    $body = '    return ' . $task . '::async(' . ($static ? 'static ' : '') . 'function ()' . $use . " {\n" . $body . "\n    });";
                }
                $code = 'function (' . $paramCode . ')' . $this->useClause($context) . " {\n" . $body . "\n}";
                $returnType = $expectedReturn !== null && !$expectedReturn->isUnknown() ? $expectedReturn : ($this->bestCommonType($function->returned) ?? Type::mixed());
            } else {
                $value = $this->inFunction($function, fn (): Emitted => $this->copied($this->expr($e->body, $expectedReturn)));
                $returnType = $expectedReturn !== null && !$expectedReturn->isUnknown() ? $expectedReturn : $value->type;
                $byReference = in_array(true, $context->captures, true);
                $valueCode = $e->isAsync ? $task . '::async(' . ($static ? 'static ' : '') . 'fn () => ' . $value->code . ')' : $value->code;
                $code = $byReference
                    ? 'function (' . $paramCode . ')' . $this->useClause($context) . " {\n    return " . $valueCode . ";\n}"
                    : 'fn (' . $paramCode . ') => ' . $valueCode;
            }
            if ($e->isStatic) {
                $code = 'static ' . $code;
            }
            if ($e->isAsync) {
                $returnType = Type::class(self::TASK_CLASS, $returnType->kind === 'void' ? [] : [$returnType]);
            }

            return Emitted::value($code, Type::closure([...$paramTypes, $returnType]), Prec::LOWEST);
        }, $context);
    }

    /** @param list<string> $alsoByValue more variables to capture (an async lambda's parameters) */
    private function useClause(LambdaContext $context, array $alsoByValue = []): string
    {
        $vars = array_map(static fn (string $name): string => '$' . $name, $alsoByValue);
        foreach ($context->captures as $name => $byRef) {
            $vars[] = ($byRef ? '&$' : '$') . $name;
        }
        if ($vars === []) {
            return '';
        }

        return ' use (' . implode(', ', $vars) . ')';
    }
}
