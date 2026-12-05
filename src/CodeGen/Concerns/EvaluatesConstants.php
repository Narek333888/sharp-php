<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\ArrayCreationExpr;
use SharpPhp\Syntax\BinaryExpr;
use SharpPhp\Syntax\ConditionalExpr;
use SharpPhp\Syntax\DefaultExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\NameOfExpr;
use SharpPhp\Syntax\TypeOfExpr;
use SharpPhp\Syntax\UnaryExpr;

/**
 * Constant expressions: which expressions C# takes as constants (CS0133), their values for const declarations
 * and property defaults, and exact decimal constants.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EvaluatesConstants
{
    /**
     * Code for a value used where PHP requires a constant expression
     * (property defaults, class constants, parameter defaults).
     */
    private function constantValue(Expr $expr, Type $expected): string
    {
        // A decimal: an object, which PHP makes in a parameter's default value.
        if ($expected->isDecimal() && ($decimal = $this->decimalConstant($expr)) !== null) {
            return 'new ' . $this->classRef(Type::DECIMAL_CLASS) . '(' . PhpLiteral::string($decimal->invariantText()) . ')';
        }
        $value = $this->evaluateConstant($expr);
        if ($value !== self::notConstant()) {
            if ($expected->isFloat() && is_int($value)) {
                $value = (float) $value;
            }

            return $this->literalCode($value);
        }

        $outer = $this->fn;
        $this->fn = null;
        try {
            return $this->expr($expr, $expected)->code;
        } finally {
            $this->fn = $outer;
        }
    }

    /**
     * Whether a field or auto-property initializer is written as the PHP property's default value (see storageFor())
     * rather than assigned in the constructor or the static initializer: folded constants, typeof, nameof, default,
     * operators (not ++, --, /, % or ??) and conditionals over such operands, array initializers of them, and names
     * of constants (const fields, enum cases).
     */
    private function isConstantExpression(Expr $expr): bool
    {
        if (($expr instanceof MemberAccessExpr || $expr instanceof NameExpr) && $this->isFlagsMember($expr)) {
            return false; // made by a call
        }
        if ($this->evaluateConstant($expr) !== self::notConstant()) {
            return true;
        }

        return match (true) {
            $expr instanceof TypeOfExpr, $expr instanceof NameOfExpr, $expr instanceof DefaultExpr => true,
            $expr instanceof UnaryExpr => !in_array($expr->operator, ['++', '--'], true) && $this->isConstantExpression($expr->operand),
            $expr instanceof BinaryExpr => !in_array($expr->operator, ['/', '%', '??'], true)
                && $this->isConstantExpression($expr->left) && $this->isConstantExpression($expr->right),
            $expr instanceof ConditionalExpr => $this->isConstantExpression($expr->condition)
                && $this->isConstantExpression($expr->then) && $this->isConstantExpression($expr->else),
            $expr instanceof ArrayCreationExpr => false, // an object
            $expr instanceof NameExpr, $expr instanceof MemberAccessExpr => $this->isConstantMember($expr),
            default => false,
        };
    }

    /**
     * C#'s constant expressions, for const declarations (CS0133): literals, nameof, default, other
     * constants (const fields and locals, enum members, int.MaxValue, Math.PI, double.NaN), and
     * operators, casts and interpolations of constants. Not typeof, new, method calls or variables.
     */
    private function isCSharpConstant(Expr $expr): bool
    {
        if ($this->decimalConstant($expr) !== null) {
            return true;
        }
        // string.Empty is a static readonly field in .NET, not a constant.
        $target = $expr instanceof MemberAccessExpr ? $expr->target : null;
        if ($expr instanceof MemberAccessExpr && $expr->name === 'Empty'
            && (($target instanceof \SharpPhp\Syntax\PredefinedTypeExpr && $target->keyword === 'string') || ($target instanceof NameExpr && $target->name === 'String'))) {
            return false;
        }
        if ($this->evaluateConstant($expr) !== self::notConstant()) {
            return true;
        }
        if (($expr instanceof MemberAccessExpr || $expr instanceof NameExpr) && $this->isFlagsMember($expr) && $this->trial(fn(): Emitted => $this->expr($expr))->code[0] !== '$') {
            return true;
        }

        return match (true) {
            $expr instanceof NameOfExpr, $expr instanceof DefaultExpr => true,
            $expr instanceof UnaryExpr => !in_array($expr->operator, ['++', '--'], true) && $this->isCSharpConstant($expr->operand),
            $expr instanceof BinaryExpr => $this->isCSharpConstant($expr->left) && $this->isCSharpConstant($expr->right),
            $expr instanceof ConditionalExpr => $this->isCSharpConstant($expr->condition)
                && $this->isCSharpConstant($expr->then) && $this->isCSharpConstant($expr->else),
            $expr instanceof \SharpPhp\Syntax\CastExpr => $this->isCSharpConstant($expr->expr),
            $expr instanceof \SharpPhp\Syntax\InterpolatedStringExpr => array_reduce(
                $expr->parts,
                fn(bool $constant, string|\SharpPhp\Syntax\InterpolationHole $part): bool => $constant && (is_string($part) || ($part->format === null && $part->alignment === null && $this->isCSharpConstant($part->expr))),
                true,
            ),
            $expr instanceof NameExpr && $this->scope->lookup($expr->name) !== null => $this->scope->kindOf($expr->name) === 'const',
            $expr instanceof NameExpr, $expr instanceof MemberAccessExpr => $this->isConstantMember($expr),
            default => false,
        };
    }

    private function isConstantMember(NameExpr|MemberAccessExpr $expr): bool
    {
        try {
            $outer = $this->fn;
            $this->fn = null;
            $result = $expr instanceof NameExpr ? $this->name($expr, 'value') : $this->memberAccess($expr, 'value');
        } catch (\SharpPhp\Compiler\CompileError) {
            return false;
        } finally {
            $this->fn = $outer;
        }

        return $result->kind === 'value' && preg_match('/^[\\\\\w]+::[A-Za-z_]\w*$/', $result->code) === 1;
    }

    private static function notConstant(): object
    {
        /** @var \stdClass|null $marker */
        static $marker = null;
        $marker ??= new \stdClass();

        return $marker;
    }

    private function evaluateConstant(Expr $expr): mixed
    {
        $not = self::notConstant();

        if ($expr instanceof LiteralExpr) {
            // (A decimal is an object: see decimalConstant().)
            return $expr->kind === 'float' && $expr->floating === 'decimal' ? $not : $expr->value;
        }
        if ($this->enumValues !== null && $expr instanceof NameExpr && isset($this->enumValues[$expr->name])) {
            return $this->enumValues[$expr->name];
        }
        if ($this->enumValues !== null && $expr instanceof MemberAccessExpr && $expr->target instanceof NameExpr
            && $expr->target->name === $this->class?->shortName() && isset($this->enumValues[$expr->name])) {
            return $this->enumValues[$expr->name];
        }
        if ($expr instanceof UnaryExpr && !$expr->postfix) {
            $v = $this->evaluateConstant($expr->operand);
            if ($v === $not) {
                return $not;
            }

            return match ($expr->operator) {
                '-' => is_int($v) || is_float($v) ? -$v : $not,
                '+' => is_int($v) || is_float($v) ? $v : $not,
                '!' => is_bool($v) ? !$v : $not,
                '~' => is_int($v) ? ~$v : $not,
                default => $not,
            };
        }
        if ($expr instanceof BinaryExpr) {
            $l = $this->evaluateConstant($expr->left);
            $r = $this->evaluateConstant($expr->right);
            if ($l === $not || $r === $not) {
                return $not;
            }
            $numeric = (is_int($l) || is_float($l)) && (is_int($r) || is_float($r));
            $ints = is_int($l) && is_int($r);

            return match ($expr->operator) {
                '+' => $numeric ? $l + $r : (is_string($l) || is_string($r) ? self::constString($l) . self::constString($r) : $not),
                '-' => $numeric ? $l - $r : $not,
                '*' => $numeric ? $l * $r : $not,
                // (Of doubles by zero, as C# folds them: 0.0 / 0.0 is NaN, 1.0 / 0.0 infinity.)
                '/' => $numeric && ($ints ? $r !== 0 : true) ? ($ints ? intdiv($l, $r) : fdiv((float) $l, (float) $r)) : $not,
                '%' => $ints && $r !== 0 ? $l % $r : $not,
                '<<' => $ints ? $l << $r : $not,
                '>>' => $ints ? $l >> $r : $not,
                '&' => $ints ? $l & $r : $not,
                '|' => $ints ? $l | $r : $not,
                '^' => $ints ? $l ^ $r : $not,
                default => $not,
            };
        }

        return $not;
    }

    private static function constString(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'True' : 'False',
            $value === null => '',
            is_scalar($value) => (string) $value,
            default => throw new \LogicException('Not a constant value: ' . get_debug_type($value)),
        };
    }

    private function literalCode(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            is_float($value) => PhpLiteral::float($value),
            is_string($value) => PhpLiteral::string($value),
            default => throw new \LogicException('Not a constant value: ' . get_debug_type($value)),
        };
    }

    /** @var array<int, true> the names of constants whose decimal value is being worked out */
    private array $decimalNames = [];

    /** Folds literal arithmetic; returns the notConstant() marker otherwise. */
    /**
     * The value of a constant expression of decimals (1.5m * 2, -Rate, (decimal)3), in the culture that source code is
     * written in; null for anything else.
     */
    private function decimalConstant(Expr $expr, bool $whole = true): ?\SharpPhp\Runtime\System\Decimal
    {
        $decimal = \SharpPhp\Runtime\System\Decimal::class;
        try {
            return match (true) {
                $expr instanceof LiteralExpr && $expr->kind === 'float' && $expr->floating === 'decimal' => new $decimal($expr->digits ?? \SharpPhp\Runtime\Op::shortest($expr->floatValue())),
                // An int next to a decimal, or cast to one.
                $expr instanceof LiteralExpr && $expr->kind === 'int' && !$whole => new $decimal($expr->intValue()),
                $expr instanceof DefaultExpr && !$whole && $expr->type === null => new $decimal(0),
                $expr instanceof UnaryExpr && !$expr->postfix && in_array($expr->operator, ['-', '+'], true) => ($v = $this->decimalConstant($expr->operand, $whole)) === null ? null
                    : ($expr->operator === '-' ? $decimal::negate($v) : $v),
                $expr instanceof BinaryExpr && in_array($expr->operator, ['+', '-', '*', '/', '%'], true) => $this->decimalOperation($expr),
                $expr instanceof \SharpPhp\Syntax\CastExpr && $expr->type->name === 'decimal' && !$expr->type->nullable => $this->decimalConstant($expr->expr, false)
                    ?? (is_int($v = $this->evaluateConstant($expr->expr)) || is_float($v) ? new $decimal($v) : null),
                $expr instanceof NameExpr, $expr instanceof MemberAccessExpr => $this->decimalMember($expr),
                default => null,
            };
        } catch (\SharpPhp\Runtime\System\Exception) {
            return null; // 1m / 0m, an overflow: reported where the expression is compiled
        }
    }

    private function decimalOperation(BinaryExpr $expr): ?\SharpPhp\Runtime\System\Decimal
    {
        // One side says that it is decimal arithmetic; the other may be an int.
        $left = $this->decimalConstant($expr->left);
        $right = $this->decimalConstant($expr->right);
        if ($left === null && $right === null) {
            return null;
        }
        $left ??= $this->decimalConstant($expr->left, false);
        $right ??= $this->decimalConstant($expr->right, false);
        if ($left === null || $right === null) {
            return null;
        }
        $decimal = \SharpPhp\Runtime\System\Decimal::class;

        return match ($expr->operator) {
            '+' => $decimal::opAddition($left, $right),
            '-' => $decimal::opSubtraction($left, $right),
            '*' => $decimal::opMultiply($left, $right),
            '/' => $decimal::opDivision($left, $right),
            default => $decimal::opModulus($left, $right),
        };
    }

    /** The value of a const decimal that the name is of. */
    private function decimalMember(NameExpr|MemberAccessExpr $expr): ?\SharpPhp\Runtime\System\Decimal
    {
        if ($expr instanceof NameExpr && $this->scope->lookup($expr->name) !== null) {
            return null;
        }
        if (isset($this->decimalNames[spl_object_id($expr)])) {
            return null; // a constant that is defined by itself
        }
        $this->decimalNames[spl_object_id($expr)] = true;
        try {
            $member = $this->trial(fn(): Emitted => $this->expr($expr))->member;
        } catch (\SharpPhp\Compiler\CompileError) {
            return null;
        } finally {
            unset($this->decimalNames[spl_object_id($expr)]);
        }
        // decimal.MaxValue, decimal.Zero, ...: constants in C#.
        if ($member !== null && $member->owner->fqn === Type::DECIMAL_CLASS && in_array($member->name, ['MaxValue', 'MinValue', 'Zero', 'One', 'MinusOne'], true)) {
            return \SharpPhp\Runtime\System\Decimal::{'get' . $member->name}();
        }
        if ($member === null || $member->kind !== 'const' || !$member->type->isDecimal() || $member->constantValue === null) {
            return null;
        }

        return $this->decimalConstant($member->constantValue, false);
    }
}
