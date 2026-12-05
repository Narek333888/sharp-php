<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\InterpolatedStringExpr;
use SharpPhp\Syntax\InterpolationHole;
use SharpPhp\Syntax\LiteralExpr;

/**
 * Literals and strings: literals, interpolated strings (also as FormattableString) and a value as C# writes it as
 * text (asString()), for concatenation and interpolation.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsLiterals
{
    private function literal(LiteralExpr $e, ?Type $expected): Emitted
    {
        return match ($e->kind) {
            'int' => $expected !== null && $expected->isFloat()
                // An int constant where a float type is wanted: that type's value (16777217 as a float is 16777216).
                ? Emitted::value(PhpLiteral::float($expected->floatingName() === 'float' ? (float) \SharpPhp\Runtime\Op::single($e->floatValue()) : $e->floatValue()), $expected->floatingName() === Type::UNSIZED ? Type::float() : Type::floating($expected->floatingName()))
                : new Emitted((string) $e->intValue(), Type::integral($e->integral), intValue: $e->intValue()),
            // 1.5 is a double, 1.5f a float (single precision), 1.5m a decimal.
            'float' => $e->floating === 'decimal'
                ? Emitted::value($this->classRef(Type::DECIMAL_CLASS) . '::lit(' . PhpLiteral::string($e->digits ?? \SharpPhp\Runtime\Op::shortest($e->floatValue())) . ')', Type::decimal())
                : Emitted::value(PhpLiteral::float($e->floating === 'float' ? (float) \SharpPhp\Runtime\Op::single($e->floatValue()) : $e->floatValue()), Type::floating($e->floating)),
            'string' => Emitted::value(PhpLiteral::string($e->stringValue()), Type::string()),
            'char' => new Emitted(PhpLiteral::string($e->stringValue()), Type::char(), intValue: mb_ord($e->stringValue())),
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

        return Emitted::value('new ' . $this->classRef($class) . '(' . PhpLiteral::string($format) . ', [' . implode(', ', $values) . '])', Type::class($class));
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
                    $parts[] = Emitted::value(PhpLiteral::string($part), Type::string());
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
            }) . '(' . $value->code . ', ' . ($integral ? "'{$value->type->integralName()}', " : '') . PhpLiteral::string($hole->format) . ')', Type::string())
            : ($this->isFormattable($value->type) ? Emitted::value($this->runtime('Op') . '::written(' . $value->code . ')', Type::string()) : $this->asString($value));
        if ($hole->alignment === null) {
            return $text;
        }

        return Emitted::value($this->runtime('Op') . '::align(' . $text->code . ', ' . $hole->alignment . ')', Type::string());
    }

    /**
     * A value that may be an IFormattable: {value} writes its ToString(null, null), as C# does (not its ToString()). A
     * class that implements it; an object, a T or an interface that may hold one.
     */
    private function isFormattable(Type $type): bool
    {
        if ($type->isObject() || $type->kind === 'typeparam') {
            return true;
        }
        if (!$type->isClass() || $type->isTuple()) {
            return false;
        }
        $symbol = $this->symbolForType($type);

        return $symbol !== null && !$symbol->external && $symbol->isInterface() || $this->symbols->isSubtypeOf((string) $type->class, Names::RUNTIME_NAMESPACE . '\\System\\IFormattable');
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
        // An integer that may be negative with the current culture's negative sign (sv-SE's U+2212), as .NET writes it;
        // a constant that is not negative, and an unsigned integer, as PHP writes it.
        if ($value->type->isInt() && !$value->type->nullable) {
            return ($value->intValue !== null && $value->intValue >= 0) || in_array($value->type->integralName(), ['byte', 'ushort', 'uint', 'ulong'], true)
                ? $value
                : Emitted::value($this->runtime('Op') . "::intText({$value->code})", Type::string());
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
            return Emitted::value($this->runtime('Op') . "::arrayName({$value->code}, " . PhpLiteral::string($this->netTypeName($value->type)) . ')', Type::string());
        }

        return Emitted::value($this->runtime('Op') . '::str(' . $value->code . ')', Type::string());
    }
}
