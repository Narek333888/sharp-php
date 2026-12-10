<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\BinaryExpr;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\UnaryExpr;

/**
 * Unary and binary operators with C#'s rules: the operators each kind of operand has (CS0019, CS0023), chars,
 * enums and delegates as operands, lifted operators of nullable operands, string concatenation, equality, and ++ and
 * -- of any target.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsOperators
{
    /**
     * Prefix and postfix operators: ^ (an index from the end), ++ and -- (increment()), and -, +, ~ and !
     * (unaryOperation()).
     */
    private function unary(UnaryExpr $e): Emitted
    {
        $op = $e->operator;
        if ($op === '^') {
            return $this->indexValue($e);
        }
        if ($op === '++' || $op === '--') {
            return $this->increment($e);
        }

        return $this->unaryOperation($e);
    }

    /**
     * ++ and --, which write the target as C# does: list[i]++ through Op::update(), c.At(0)++ of a method with a ref
     * result through Op::change(), an operator the target's type declares, then by the target's type (incremented()).
     * SP1059 for ++ on a ?. chain.
     */
    private function increment(UnaryExpr $e): Emitted
    {
        $op = $e->operator;
        // n?.Count++ is not C# 14's null-conditional assignment, which takes = and compound operators only.
        if (self::hasConditionalAccess($e->operand)) {
            throw $this->startError('SP1059', 'The operand of an increment or decrement operator must be a variable, property or indexer', $e->operand);
        }
        $update = $this->collectionElementUpdate($e->operand, $op === '++' ? '+' : '-', null, $e, $this->givesOldValue($e));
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
        return $this->receiverEvaluatedOnce($target, $e, function (Emitted $place) use ($op, $e): Emitted {
            $stepped = $this->userStep($op, $place, $e);
            if ($stepped !== null) {
                return $stepped;
            }
            $this->checkUnaryOperand($op, $place, $e);

            return $this->incremented($e, $place);
        });
    }

    /** x++ used as a value gives the old value of x; ++x, and x++ whose value is not used, the new one. */
    private function givesOldValue(UnaryExpr $e): bool
    {
        return $e->postfix && $this->discarded !== $e;
    }

    /**
     * ++ and -- of a target already emitted, by its type: an enum to its next case (`E::from($e->value + 1)`), a static
     * property through its setter, a char by its code (PHP's 'z'++ is 'aa'), an int? stays null and a float keeps
     * single precision (lifted), an int or long wraps (or throws in checked code), a byte or short wraps
     * (Op::narrow()); used as a value, a postfix gives the old value.
     */
    private function incremented(UnaryExpr $e, Emitted $target): Emitted
    {
        $op = $e->operator;
        $step = $op === '++' ? '+' : '-';
        $back = $op === '++' ? '-' : '+';
        if ($this->conversions->isEnum($target->type) && !$target->type->nullable && $target->setter === null) {
            // e++: the next value of the enum (PHP's enums have no operators).
            $assign = "{$target->code} = " . $this->enumOf($target->type, "{$target->code}->value $step 1");

            return $this->givesOldValue($e)
                ? Emitted::value($this->enumOf($target->type, "($assign)->value $back 1"), $target->type)
                : Emitted::value($assign, $target->type, Prec::ASSIGN);
        }
        if ($target->setter !== null) {
            return $this->incrementedThroughSetter($e, $target);
        }
        if ($target->type->isChar()) {
            // PHP's string increment ('z'++ === 'aa') is not C#'s ('z' + 1 === '{').
            $assign = "{$target->code} = \\mb_chr(\\mb_ord({$target->code}) $step 1)";

            return $this->givesOldValue($e)
                ? Emitted::value("\\mb_chr(\\mb_ord($assign) $back 1)", Type::char())
                : Emitted::value($assign, Type::char(), Prec::ASSIGN);
        }

        // An int? that is null stays null (C#'s lifted ++); a float keeps single precision.
        $single = $target->type->kind === 'float' && $target->type->floatingName() === 'float';
        if (($target->type->nullable && $target->type->isNumeric()) || $single) {
            $one = new Emitted('1', Type::int(), Prec::ATOM, intValue: 1);
            $next = $this->binaryOperation($step, new Emitted($target->code, $target->type, Prec::ATOM), $one, $e);
            $assign = "{$target->code} = " . $this->wrap($next, Prec::ASSIGN);
            if (!$this->givesOldValue($e)) {
                return Emitted::value($assign, $target->type, Prec::ASSIGN);
            }
            $temp = $this->temp($e);

            return Emitted::value("(($temp = {$target->code}) === null ? null : (($assign) !== null ? $temp : $temp))", $target->type);
        }

        $wraps = $this->overflow !== null || (in_array($target->type->integralName(), ['int', 'long', 'ulong'], true) && $this->boundedStep !== $target->code && ($target->isRepeatablePath() || $this->readAgain($target) !== $target));
        if ($wraps && $target->type->isInt() && !$target->type->nullable) {
            return $this->incrementedWithOverflow($e, $target);
        }
        $narrow = $target->type->isInt() ? $target->type->withNullable(false)->integralName() : null;
        if ($narrow !== null && in_array($narrow, self::NARROW_INTEGRALS, true)) {
            // byte 255 + 1 is 0 in C#: the variable keeps its type's range.
            $narrowFn = $this->runtime('Op') . '::narrow';
            $assign = "{$target->code} = $narrowFn({$target->code} $step 1, '$narrow')";

            return $this->givesOldValue($e)
                ? Emitted::value("$narrowFn(($assign) $back 1, '$narrow')", $target->type)
                : Emitted::value($assign, $target->type, Prec::ASSIGN);
        }

        return Emitted::value($e->postfix ? $target->code . $op : $op . $target->code, $target->type, Prec::UNARY);
    }

    /** ++ and -- of a static property with accessors: Type::set_X(Type::get_X() + 1), the old value of a postfix kept. */
    private function incrementedThroughSetter(UnaryExpr $e, Emitted $target): Emitted
    {
        $step = $e->operator === '++' ? '+' : '-';
        $setter = $target->setter;
        $char = $target->type->isChar();
        if ($this->givesOldValue($e)) {
            // The old value: (set_X(($t = get_X()) + 1) ?? $t)
            $temp = $this->temp($e);
            $next = $char ? "\\mb_chr(\\mb_ord($temp = {$target->code}) $step 1)" : "($temp = {$target->code}) $step 1";

            return Emitted::value("($setter$next) ?? $temp)", $target->type);
        }
        $next = $char ? "\\mb_chr(\\mb_ord({$target->code}) $step 1)" : "{$target->code} $step 1";

        return $this->callStaticSetter($target, Emitted::value($next, $target->type, $char ? Prec::ATOM : Prec::ADD), $e);
    }

    /**
     * ++ and -- of an int or a long that wraps (int.MaxValue + 1 is int.MinValue) or, in checked code, throws; in
     * unchecked and checked code a byte or short is cut to its type too.
     */
    private function incrementedWithOverflow(UnaryExpr $e, Emitted $target): Emitted
    {
        $op = $e->operator;
        $next = $this->binaryOperation($op === '++' ? '+' : '-', $this->readAgain(new Emitted($target->code, $target->type)), new Emitted('1', $target->type, Prec::ATOM, intValue: 1), $e);
        $name = $target->type->integralName();
        $code = $this->overflow !== null && in_array($name, self::NARROW_INTEGRALS, true) && $name !== 'uint' ? $this->runtime('Op') . ($this->overflow ? '::checked(' : '::narrow(') . "{$target->code} " . ($op === '++' ? '+' : '-') . " 1, '$name')" : $next->code;
        if (!$this->givesOldValue($e)) {
            return Emitted::value("{$target->code} = $code", $target->type, Prec::ASSIGN);
        }
        $temp = $this->temp($e);

        return Emitted::value($this->runtime('Op') . "::first($temp = {$target->code}, {$target->code} = $code)", $target->type);
    }

    /**
     * -x, +x, ~x and !x, checked (SP0023) and promoted as in C# (-x of a uint is a long), folded for constants and
     * lifted for nullable operands: ~ of a [Flags] enum, an operator the operand's type declares (or a type
     * parameter's constraint), -x of a class through its negation operator; -x of int.MinValue wraps.
     */
    private function unaryOperation(UnaryExpr $e): Emitted
    {
        $op = $e->operator;
        $operand = $this->expr($e->operand, $op === '!' ? Type::bool() : null);
        if ($op === '~' && !$operand->type->nullable && $this->conversions->isEnum($operand->type)
            && ($this->symbolForType($operand->type)?->isFlags === true || $this->canHoldNumbers($this->symbolForType($operand->type)))) {
            return Emitted::value($this->enumOf($operand->type, '~' . $this->wrap($operand, Prec::ATOM) . '->value'), $operand->type);
        }
        $defined = $this->userOperator(self::UNARY_OPERATORS[$op] ?? '', [$operand], $e);
        if ($defined !== null) {
            return $defined;
        }
        if ($operand->type->kind === 'typeparam' && !$operand->type->nullable && in_array($op, ['-', '+', '~'], true)) {
            if (!in_array($op === '~' ? '~' : "u$op", $this->operatorsOfParam((string) $operand->type->param), true)) {
                throw $this->error('SP0023', "Operator '$op' cannot be applied to operand of type '{$operand->type->display()}'", $e);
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
            return $this->liftedUnary($op, $operand, $negated);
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

    /**
     * -x, ~x of an int? and !b of a bool?: null when the operand is null, as in C#; outside a function (a field's
     * initializer) through Op::lifted().
     */
    private function liftedUnary(string $op, Emitted $operand, Type $negated): Emitted
    {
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
        // x == default, default != x: the default value of the other operand's type, as in C# (0 of an int, (Color)0).
        $untyped = static fn(\SharpPhp\Syntax\Expr $x): bool => $x instanceof \SharpPhp\Syntax\DefaultExpr && $x->type === null;
        if (in_array($e->operator, ['==', '!='], true) && $untyped($e->left) && !$untyped($e->right)) {
            $right = $this->expr($e->right);

            return $this->binaryOperation($e->operator, $this->expr($e->left, $right->type->isUnknown() ? null : $right->type), $right, $e);
        }
        $left = $this->expr($e->left);
        $right = $this->expr($e->right, $e->operator === '??' ? $left->type->withNullable(false) : (in_array($e->operator, ['==', '!='], true) && $untyped($e->right) && !$left->type->isUnknown() ? $left->type : null));

        return $this->binaryOperation($e->operator, $left, $right, $e);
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
     * A binary operator without the overflow rules of binaryOperation(): an operator that a class or a type
     * parameter's constraint defines, an implicit conversion to a number (meters + 3), chars as numbers, constant
     * decimals folded, an operator method of the runtime library, delegates combined and removed, enum arithmetic
     * and lifted operators; else the operator of the language's own types (predefinedOperation()).
     */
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
        $numberLike = static fn(Type $t): bool => !$t->nullable && ($t->isChar() || $t->isNumeric());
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
            return Emitted::value($this->classRef(Type::DECIMAL_CLASS) . '::lit(' . PhpLiteral::string($constant->invariantText()) . ')', Type::decimal());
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

        return $this->predefinedOperation($op, $l, $r, $at);
    }

    /**
     * A binary operator of the language's own types (numbers, strings, bools, enums), as C# defines it: numeric
     * promotion (byte + byte is an int, int + long a long, uint + int a long), + with a string concatenates
     * (asString()), / is \intdiv() for integers and \fdiv() otherwise, a float result is rounded to single precision,
     * shifts by the bits of the type, & | ^ of bools and of [Flags] enums, ==, comparisons, && || and ??.
     */
    private function predefinedOperation(string $op, Emitted $l, Emitted $r, \SharpPhp\Syntax\Node $at): Emitted
    {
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
                return $this->addition($l, $r, $numericType, $at);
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
                return $this->shift($op, $l, $r);
            case '&':
            case '|':
            case '^':
                return $this->bitwise($op, $l, $r, $bothInt ? $numericType : Type::int(), $at);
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

    /**
     * a + b: a string concatenation when either is a string (SP0019 for a method group: "n = " + list.Count where
     * Count is a method), the sum of numbers rounded as their type, or Op::add() for values of unknown type.
     */
    private function addition(Emitted $l, Emitted $r, Type $numericType, \SharpPhp\Syntax\Node $at): Emitted
    {
        if ($l->type->isString() || $r->type->isString()) {
            // "n = " + list.Count, where Count is a method (list.Count()): C#'s CS0019, not a delegate's name.
            $describe = static fn(Emitted $x): string => self::isMethodGroup($x) ? 'method group' : $x->type->display();
            if (self::isMethodGroup($l) || self::isMethodGroup($r)) {
                throw $this->error('SP0019', "Operator '+' cannot be applied to operands of type '{$describe($l)}' and '{$describe($r)}'", $at);
            }

            return $this->infix('.', $this->asString($l), $this->asString($r), Prec::CONCAT, Type::string());
        }
        if ($l->type->isNumeric() && $r->type->isNumeric()) {
            return $this->singleRounded($this->infix('+', $l, $r, Prec::ADD, $numericType));
        }

        return Emitted::value($this->runtime('Op') . "::add({$l->code}, {$r->code})", Type::mixed());
    }

    /**
     * a << n and a >> n: the type of a shift is the left operand's, promoted (byte << 1 is an int, long << 1 a long);
     * the count is taken modulo the bits of the type, and what leaves an int or a uint is cut off (1 << 40 is 256).
     */
    private function shift(string $op, Emitted $l, Emitted $r): Emitted
    {
        $shifted = self::promotedIntegral($l->type, $l->type);
        $bits = match ($shifted->nullable ? '' : $shifted->integralName()) {
            'int', 'uint' => 32,
            'long', 'ulong' => 64,
            default => null,
        };
        if ($bits === null || !$r->type->isInt() || $r->type->nullable) {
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
    }

    /**
     * a & b, a | b and a ^ b: of integers (of type $intType), of bools (a bool again), and of a [Flags] enum of the
     * runtime library, which has a case for each combination; SP1010 for an enum without [Flags], which PHP's enums
     * cannot combine.
     */
    private function bitwise(string $op, Emitted $l, Emitted $r, Type $intType, \SharpPhp\Syntax\Node $at): Emitted
    {
        $lt = $l->type;
        $rt = $r->type;
        $prec = ['&' => Prec::BAND, '|' => Prec::BOR, '^' => Prec::BXOR][$op];
        if ($this->conversions->isEnum($lt) && $lt->withNullable(false)->equals($rt->withNullable(false)) && !$lt->nullable
            && ($this->symbolForType($lt)?->isFlags === true || $this->canHoldNumbers($this->symbolForType($lt)) || $this->symbols->isSubtypeOf((string) $lt->class, Names::RUNTIME_NAMESPACE . '\\FlagsEnum'))) {
            // A [Flags] enum (of the runtime library: it has a case for each combination), or one of the program, which
            // holds any number.
            return Emitted::value($this->enumOf($lt, $this->wrap($l, Prec::ATOM) . "->value $op " . $this->wrap($r, Prec::ATOM) . '->value'), $lt);
        }
        if ($this->conversions->isEnum($lt) || $this->conversions->isEnum($rt)) {
            // PHP failed at run time ("Unsupported operand types"): an enum value is an object.
            throw $this->error('SP1010', "Combining values of an enum without [Flags] with '$op' is not supported: SharpPHP compiles it to a PHP enum, which has no combined values; add [Flags] to the enum", $at);
        }
        if ($lt->isBool() && $rt->isBool()) {
            return Emitted::value('(bool) (' . $this->infix($op, $l, $r, $prec, Type::int())->code . ')', Type::bool(), Prec::UNARY);
        }

        return $this->infix($op, $l, $r, $prec, $intType);
    }

    private const array BINARY_OPERATORS = [
        '+' => 'op_Addition', '-' => 'op_Subtraction', '*' => 'op_Multiply', '/' => 'op_Division', '%' => 'op_Modulus',
        '&' => 'op_BitwiseAnd', '|' => 'op_BitwiseOr', '^' => 'op_ExclusiveOr', '<<' => 'op_LeftShift', '>>' => 'op_RightShift', '>>>' => 'op_UnsignedRightShift',
        '==' => 'op_Equality', '!=' => 'op_Inequality', '<' => 'op_LessThan', '>' => 'op_GreaterThan', '<=' => 'op_LessThanOrEqual', '>=' => 'op_GreaterThanOrEqual',
    ];

    private const array UNARY_OPERATORS = ['+' => 'op_UnaryPlus', '-' => 'op_UnaryNegation', '!' => 'op_LogicalNot', '~' => 'op_OnesComplement'];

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
        // color == 0: the constant 0 is the enum's value 0 (its member, or the number), as in C#.
        $zero = fn(Emitted $enum): Emitted => Emitted::value(
            ($symbol = $this->symbolForType($enum->type->withNullable(false))) !== null && ($member = $this->enumZero($symbol)) !== null ? $member : $this->enumOf($enum->type->withNullable(false), '0'),
            $enum->type->withNullable(false),
        );
        if ($this->conversions->isEnum($l->type) && $r->type->isInt() && $r->code === '0') {
            $r = $zero($l);
        } elseif ($this->conversions->isEnum($r->type) && $l->type->isInt() && $l->code === '0') {
            $l = $zero($r);
        }
        $lt = $l->type;
        $rt = $r->type;
        if ($this->isRecordType($lt) || $this->isRecordType($rt) || $lt->isTuple() || $rt->isTuple()) {
            // A record's == is its Equals; tuples' compares the elements with == (a NaN is unequal to a NaN).
            $equals = $this->runtime('Op') . '::' . ($lt->isTuple() || $rt->isTuple() ? 'tupleEquals' : 'equals') . "({$l->code}, {$r->code})";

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
            $plain->isObject() => 'object',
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
                throw $this->error('SP0019', "Operator '??' cannot be applied to operands of type '{$l->type->display()}' and '{$r->type->display()}'", $at);
            }

            return;
        }
        if ($a === null || $b === null || $a === 'null' || $b === 'null') {
            return;
        }
        // object has C#'s reference equality (with another reference type) and + of a string, no other operator.
        if ($a === 'object' || $b === 'object') {
            $other = $a === 'object' ? $b : $a;
            $ok = match ($op) {
                '+' => $other === 'string',
                '==', '!=' => in_array($other, ['object', 'class', 'string'], true),
                default => false,
            };
            if (!$ok) {
                throw $this->error('SP0019', "Operator '$op' cannot be applied to operands of type '{$l->type->display()}' and '{$r->type->display()}'", $at);
            }

            return;
        }
        $numeric = static fn(string $kind): bool => $kind === 'number' || $kind === 'char';
        $integral = static fn(Emitted $e): bool => $e->type->isChar() || $e->type->isInt();
        $sameEnum = $a === 'enum' && $b === 'enum' && $l->type->withNullable(false)->equals($r->type->withNullable(false));
        // The constant 0 converts to every enum type: e == 0, e & 0.
        $enumAndZero = ($a === 'enum' && $r->type->isInt() && $r->intValue === 0) || ($b === 'enum' && $l->type->isInt() && $l->intValue === 0);
        $related = static fn(): bool => false;
        if (($a === 'class' || $a === 'struct') && $a === $b) {
            $plainL = $l->type->withNullable(false);
            $plainR = $r->type->withNullable(false);
            $related = fn(): bool => $plainL->equals($plainR) || $this->conversions->isImplicit($plainL, $plainR) || $this->conversions->isImplicit($plainR, $plainL);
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
            throw $this->error('SP0019', "Operator '$op' cannot be applied to operands of type '{$l->type->display()}' and '{$r->type->display()}'", $at);
        }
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
            throw $this->error('SP0023', "Operator '$op' cannot be applied to operand of type '{$operand->type->display()}'", $at);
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
        $integral = static fn(Emitted $e): bool => $e->type->isInt() || $e->type->isChar();
        if ($leftEnum && $rightEnum && $op === '-') {
            return $this->infix('-', $this->enumValue($l), $this->enumValue($r), Prec::ADD, Type::int());
        }
        if ($leftEnum !== $rightEnum && ($leftEnum ? $integral($r) : $integral($l) && $op === '+')) {
            [$enum, $number] = $leftEnum ? [$l, $this->charToInt($r)] : [$r, $this->charToInt($l)];
            $sum = $leftEnum ? $this->infix($op, $this->enumValue($enum), $number, Prec::ADD, Type::int()) : $this->infix('+', $number, $this->enumValue($enum), Prec::ADD, Type::int());

            return Emitted::value($this->enumOf($enum->type->withNullable(false), $sum->code), $enum->type->withNullable(false));
        }

        return null;
    }

    /**
     * C#'s lifted operators: with a nullable operand (int?, double?, bool?), arithmetic gives null when an
     * operand is null, and <, >, <=, >= give false (PHP's null + 5 is 5, null < 5 is true). bool?'s & and
     * | are three-valued: null & false is false, null | true is true, else null with a null operand.
     * Null when the operands are not nullable numbers.
     */
    private function liftedOperation(string $op, Emitted $l, Emitted $r, \SharpPhp\Syntax\Node $at): ?Emitted
    {
        $liftable = static fn(Type $t): bool => $t->nullable && ($t->isNumeric() || $t->isBool() || $t->isChar());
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
        $simple = static fn(Emitted $e): bool => preg_match('/^(\$[A-Za-z_]\w*|-?\d[\d.eE+-]*)$/', $e->code) === 1;
        if ($simple($l) && $simple($r)) {
            // Inline for variables: ($a === null || $b === null ? null : $a + $b).
            $inner = $this->binaryOperation($op, new Emitted($l->code, $l->type->withNullable(false), Prec::ATOM, intValue: $l->intValue), new Emitted($r->code, $r->type->withNullable(false), Prec::ATOM, intValue: $r->intValue), $at);
            $tests = array_values(array_filter([$l->type->nullable ? $l->code : null, $r->type->nullable ? $r->code : null]));
            if ($comparison) {
                return Emitted::value('(' . implode(' && ', array_map(static fn(string $c): string => "$c !== null", $tests)) . ' && ' . $this->wrap($inner, Prec::AND) . ')', Type::bool());
            }

            return Emitted::value('(' . implode(' || ', array_map(static fn(string $c): string => "$c === null", $tests)) . ' ? null : ' . $this->wrap($inner, Prec::TERNARY + 1) . ')', $inner->type->withNullable());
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

    /** A method named without a call (list.Count where Count() is meant): PHP's first-class callable syntax. */
    private static function isMethodGroup(Emitted $value): bool
    {
        return $value->type->kind === 'closure' && str_ends_with($value->code, '(...)');
    }
}
