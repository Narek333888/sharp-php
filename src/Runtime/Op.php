<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;
use SharpPhp\Runtime\System\DivideByZeroException;
use SharpPhp\Runtime\System\InvalidCastException;

/**
 * Operators whose C# semantics depend on runtime types, plus helpers used by generated code.
 */
final class Op
{
    /** C# "+": string concatenation when either side is a string, numeric addition otherwise. */
    public static function add(mixed $a, mixed $b): mixed
    {
        if ((is_object($a) || is_object($b)) && ($operator = self::userOperator('opAddition', $a, $b)) !== null) {
            return $operator($a, $b);
        }
        if (is_string($a) || is_string($b)) {
            return self::str($a) . self::str($b);
        }
        if ($a === null || $b === null) {
            return null;
        }

        return self::number($a, '+', $b) + self::number($b, '+', $a);
    }

    /** C# "/": integer division for two integers. */
    public static function div(mixed $a, mixed $b): mixed
    {
        if ((is_object($a) || is_object($b)) && ($operator = self::userOperator('opDivision', $a, $b)) !== null) {
            return $operator($a, $b);
        }
        if ($a === null || $b === null) {
            return null;
        }
        if (is_int($a) && is_int($b)) {
            if ($b === 0) {
                throw new DivideByZeroException();
            }

            return intdiv($a, $b);
        }
        // IEEE division: 1 / -0.0 is -Infinity, 0.0 / 0.0 is NaN.
        return fdiv((float) self::number($a, '/', $b), (float) self::number($b, '/', $a));
    }

    public static function mod(mixed $a, mixed $b): mixed
    {
        if ((is_object($a) || is_object($b)) && ($operator = self::userOperator('opModulus', $a, $b)) !== null) {
            return $operator($a, $b);
        }
        if ($a === null || $b === null) {
            return null;
        }
        if (is_int($a) && is_int($b)) {
            if ($b === 0) {
                throw new DivideByZeroException();
            }

            return $a % $b;
        }

        return fmod((float) self::number($a, '%', $b), (float) self::number($b, '%', $a));
    }

    /** The operator method of either operand's class that takes both, for operands whose types the compiler does not know. */
    private static function userOperator(string $name, mixed $a, mixed $b): ?\Closure
    {
        foreach ([$a, $b] as $operand) {
            if (!is_object($operand) || $operand instanceof \Closure) {
                continue;
            }
            foreach (get_class_methods($operand) as $method) {
                if (!str_starts_with($method, $name)) {
                    continue;
                }
                $params = (new \ReflectionMethod($operand, $method))->getParameters();
                if (count($params) === 2 && self::acceptsValue($params[0], $a) && self::acceptsValue($params[1], $b)) {
                    return static fn(mixed $x, mixed $y): mixed => $operand::$method($x, $y);
                }
            }
        }

        return null;
    }

    private static function acceptsValue(\ReflectionParameter $parameter, mixed $value): bool
    {
        $type = $parameter->getType();

        return !$type instanceof \ReflectionNamedType || TypeCheck::matches($value, ($type->allowsNull() && $type->getName() !== 'mixed' ? '?' : '') . $type->getName());
    }

    /** An operand of an arithmetic operator on dynamic values: C# only does arithmetic on numbers. */
    private static function number(mixed $value, string $operator, mixed $other): int|float
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        throw new System\InvalidOperationException(sprintf(
            "Operator '%s' cannot be applied to operands of type '%s' and '%s'",
            $operator,
            TypeName::of($value),
            TypeName::of($other),
        ));
    }

    /**
     * An argument that .NET's method does not take null for (new HashSet<int>(items), string.Join(",", sequence)):
     * the value, or ArgumentNullException of the parameter, where the runtime method reads null as no argument.
     *
     * @internal compiled code checks arguments
     * @template T
     * @param T|null $value
     * @return T
     */
    public static function notNull(mixed $value, string $param): mixed
    {
        return $value ?? throw new ArgumentNullException($param);
    }

    /** Converts any value to a string the way C# does (ToString()). */
    public static function str(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            $value === null => '',
            is_bool($value) => $value ? 'True' : 'False',
            is_int($value) => self::intText($value),
            is_float($value) => self::float($value),
            $value instanceof TypedNumber => $value->text(),
            $value instanceof EnumValue => $value->toString(),
            $value instanceof FlagsEnum && $value instanceof \UnitEnum => str_replace('_', ', ', $value->name),
            $value instanceof \UnitEnum => $value->name,
            // Its ToString(), not IFormattable's ToString(format, formatProvider); object.ToString() without one.
            $value instanceof System\IFormattable => $value instanceof \Stringable ? (string) $value : TypeName::of($value),
            is_object($value) && method_exists($value, 'ToString') => self::str($value->toString()),
            $value instanceof \Throwable => TypeName::of($value) . ': ' . $value->getMessage(),
            $value instanceof \Stringable => (string) $value,
            $value instanceof \DateTimeInterface => $value->format('n/j/Y g:i:s A'),
            default => TypeName::of($value),
        };
    }

    /**
     * An integer as its ToString() writes it: with the current culture's negative sign (sv-SE's is U+2212: "\u{2212}5").
     *
     * @internal
     */
    public static function intText(?int $value): string
    {
        if ($value === null) {
            return ''; // an int? that is null, as .NET's ToString() of it
        }
        $sign = $value < 0 ? System\Globalization\CultureInfo::numbers()?->NegativeSign : null;

        return $sign !== null && $sign !== '-' ? $sign . substr((string) $value, 1) : (string) $value;
    }

    private static function float(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }
        if (is_infinite($value)) {
            $info = System\Globalization\CultureInfo::numbers();

            return $value > 0 ? $info->PositiveInfinitySymbol ?? '∞' : $info->NegativeInfinitySymbol ?? '-∞';
        }
        // A number whose C# type is not known at run time (an object, a dynamic, a T): a double, which .NET writes with
        // the shortest digits that read back as it (0.1 + 0.2 is 0.30000000000000004), or a float, which is one here
        // too. A value that a float holds exactly and that takes a double more than 9 digits (0.10000000149011612)
        // is a float's: .NET writes the float's own digits (0.1).
        return self::isSingleValue($value) ? self::singleText($value) : self::doubleText($value);
    }

    /**
     * Whether a number whose C# type is not known at run time (an object, a dynamic, a T) is taken for a float
     * (System.Single), which is a PHP float as a double is: a value that a float holds exactly and that takes a
     * double more than 9 digits (0.1f is 0.10000000149011612) is hardly a double's.
     *
     * @internal
     */
    public static function isSingleValue(float $value): bool
    {
        return is_finite($value) && $value != 0.0 && self::single($value) === $value
            && strlen(preg_replace('/E.*$|\D/', '', var_export($value, true)) ?? '') > 9;
    }

    /**
     * A number whose C# type is not known at run time as JSON and other culture-free text write it: a float's own
     * digits (see isSingleValue()), or a double's.
     *
     * @internal
     */
    public static function untypedText(float $value): string
    {
        if (!self::isSingleValue($value)) {
            return self::shortest($value);
        }
        for ($digits = 1; $digits <= 9; $digits++) {
            $candidate = (float) sprintf('%.' . ($digits - 1) . 'e', $value);
            if (self::single($candidate) === $value) {
                return self::general($candidate, null, 9);
            }
        }

        return self::general($value, null, 9);
    }

    /**
     * The "G" format of a double: ToString() is G15, up to 15 significant digits, as .NET Framework
     * printed doubles. It also suits decimal, which is a PHP float here too: 0.07m * 100 prints 7,
     * not 7.000000000000001. "R" (null $precision) gives the shortest digits that read back as the
     * same double, as .NET Core's ToString() does (0.1 + 0.2 is 0.30000000000000004).
     * Scientific notation when the exponent reaches the precision (17 for the shortest digits, as .NET:
     * 1E+16 is 10000000000000000, 1E+17 is 1E+17) or is below -4.
     */
    private static function general(float $value, ?int $precision, int $shortestLimit = 17): string
    {
        // var_export() writes the shortest round-trip digits (serialize_precision -1). Without an exponent
        // they are .NET's text already: PHP and .NET both switch to an exponent below 1E-04 and from 1E+17.
        $repr = $precision === null ? var_export($value, true) : sprintf('%.' . (max($precision, 1) - 1) . 'E', $value);
        if ($precision === null && $shortestLimit === 17 && !str_contains($repr, 'E')) {
            return str_ends_with($repr, '.0') ? substr($repr, 0, -2) : $repr;
        }
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:E([+-]\d+))?$/', $repr, $m) !== 1) {
            return $repr;
        }
        [$sign, $int, $frac, $exp] = [$m[1], $m[2], $m[3] ?? '', (int) ($m[4] ?? 0)];
        $all = $int . $frac;
        $significant = ltrim($all, '0');
        $digits = rtrim($significant, '0');
        if ($digits === '') {
            return $sign . '0';
        }
        // Exponent of the first significant digit: 1234.5 has 3, 0.05 has -2.
        $exponent = strlen($int) + $exp - (strlen($all) - strlen($significant)) - 1;
        if ($exponent >= ($precision ?? $shortestLimit) || $exponent < -4) {
            $mantissa = $digits[0] . (strlen($digits) > 1 ? '.' . substr($digits, 1) : '');

            return $sign . $mantissa . 'E' . ($exponent < 0 ? '-' : '+') . str_pad((string) abs($exponent), 2, '0', STR_PAD_LEFT);
        }
        if ($exponent < 0) {
            return $sign . '0.' . str_repeat('0', -$exponent - 1) . $digits;
        }
        $padded = str_pad($digits, $exponent + 1, '0');
        $fraction = substr($padded, $exponent + 1);

        return $sign . substr($padded, 0, $exponent + 1) . ($fraction !== '' ? '.' . $fraction : '');
    }

    /**
     * default(T) of a struct: an instance whose fields have their defaults (0, false, null), made without
     * running a constructor, as C# zeroes a struct.
     *
     * @internal
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public static function defaultStruct(string $class): object
    {
        /** @var array<class-string, object> $defaults */
        static $defaults = [];
        if (!isset($defaults[$class])) {
            $reflection = new \ReflectionClass($class);
            $struct = $reflection->newInstanceWithoutConstructor();
            foreach ($reflection->getProperties() as $property) {
                $type = $property->getType();
                // Color|EnumNumber: an enum of the program whose values may be numbers that no member has.
                if ($type instanceof \ReflectionUnionType && !$type->allowsNull() && !$property->isStatic() && !$property->isInitialized($struct)) {
                    foreach ($type->getTypes() as $part) {
                        if ($part instanceof \ReflectionNamedType && enum_exists($part->getName())) {
                            $property->setValue($struct, TypeCheck::defaultOf($part->getName()));
                        }
                    }
                }
                if ($property->isStatic() || $property->isVirtual() || !$type instanceof \ReflectionNamedType || $property->isInitialized($struct)) {
                    continue;
                }
                // A field of a struct type: its default too (a runtime struct's is its Zero, Empty or MinValue).
                $name = $type->getName();
                if ($type->allowsNull()) {
                    $property->setValue($struct, null);
                } elseif (in_array($name, ['int', 'float', 'bool'], true)) {
                    $property->setValue($struct, ['int' => 0, 'float' => 0.0, 'bool' => false][$name]);
                } elseif (is_subclass_of($name, EnumValue::class)) {
                    $property->setValue($struct, $name::from(0));
                } elseif (is_subclass_of($name, ValueType::class)) {
                    $property->setValue($struct, self::defaultStruct($name));
                } elseif (class_exists($name)) {
                    foreach (['Empty', 'Zero', 'MinValue'] as $static) {
                        if (property_exists($name, $static)) {
                            $property->setValue($struct, (new \ReflectionProperty($name, $static))->getValue());
                            break;
                        }
                    }
                }
            }
            $defaults[$class] = $struct;
        }

        /** @var T $default */
        $default = $defaults[$class];

        return clone $default;
    }

    /**
     * The second value, after the first is evaluated: Op::then($__t1 = make(), $__t1->B += 10) evaluates the object of
     * C#'s Make().B += 10 once.
     *
     * @internal
     */
    public static function then(mixed $first, mixed $value): mixed
    {
        return $value;
    }

    /**
     * The value itself, as the result of a call: PHP writes a member or element only through a variable or a call,
     * so the generated code assigns through a temporary as Op::writable(new Box())->V = 5 (C#'s new Box().V = 5).
     *
     * @internal
     */
    public static function writable(mixed $value): mixed
    {
        return $value;
    }

    /**
     * A copy of a struct that may be null (Point?).
     *
     * @internal
     */
    public static function copy(?object $struct): ?object
    {
        return $struct === null ? null : clone $struct;
    }

    /**
     * Which of a class's constructors PHP code means by new Point(1, 2): the first whose parameters fit the arguments.
     *
     * @internal
     * @param array<int|string, mixed> $args
     * @param list<list<string>> $constructors the types of each one's parameters ("=int": optional, "...int": the rest)
     */
    public static function overload(array $args, array $constructors): int
    {
        $values = array_values($args);
        foreach ($constructors as $i => $specs) {
            $last = $specs !== [] ? $specs[count($specs) - 1] : '';
            $fits = count($values) <= count($specs) || str_starts_with($last, '...');
            foreach ($specs as $j => $spec) {
                $optional = str_starts_with($spec, '=') || str_starts_with($spec, '...');
                $fits = $fits && (array_key_exists($j, $values) ? str_starts_with($spec, '...') || TypeCheck::matches($values[$j], ltrim($spec, '=')) : $optional);
            }
            if ($fits) {
                return $i;
            }
        }

        throw new System\ArgumentException('No constructor takes these arguments (' . implode(', ', array_map(TypeName::of(...), $values)) . ').');
    }

    /**
     * The first of two values that are both evaluated: x++ of a type with operator ++.
     *
     * @internal
     * @template T
     * @param T $value
     * @return T
     */
    public static function first(mixed $value, mixed $next = null): mixed
    {
        return $value;
    }

    /**
     * a == b (or !=) of a struct's operator, when a or b may be null.
     *
     * @internal
     */
    public static function liftedEquality(callable $operator, mixed $a, mixed $b, bool $equal): bool
    {
        if ($a === null || $b === null) {
            return ($a === $b) === $equal;
        }

        return (bool) $operator($a, $b);
    }

    /**
     * An integer result in checked code: OverflowException when its type does not hold it.
     *
     * @internal
     */
    public static function checked(int|float $value, string $type): int
    {
        [$min, $max] = match ($type) {
            'sbyte' => [-128, 127],
            'byte' => [0, 255],
            'short' => [-32768, 32767],
            'ushort' => [0, 65535],
            'int' => [-2147483648, 2147483647],
            'uint' => [0, 4294967295],
            'ulong' => [0, PHP_INT_MAX],
            default => [PHP_INT_MIN, PHP_INT_MAX],
        };
        if (is_float($value) || $value < $min || $value > $max) {
            throw new System\OverflowException('Arithmetic operation resulted in an overflow.');
        }

        return $value;
    }

    /** A float when PHP's integer overflows. */
    private static function longResult(int $a, string $operator, int $b): int|float
    {
        return match ($operator) {
            '+' => array_sum([$a, $b]),
            '-' => array_sum([$a, -$b]),
            default => array_product([$a, $b]),
        };
    }

    /**
     * A 64-bit operation in unchecked code, which wraps (PHP's becomes a float).
     *
     * @internal
     */
    public static function wrapLong(int $a, string $operator, int $b): int
    {
        $result = self::longResult($a, $operator, $b);
        if (is_int($result)) {
            return $result;
        }
        if ($operator === '-') {
            return self::wrapLong(self::wrapLong($a, '+', ~$b), '+', 1);
        }
        $add = static function (int $x, int $y): int {
            // In two halves, so that nothing overflows.
            $low = ($x & 0xFFFFFFFF) + ($y & 0xFFFFFFFF);
            $high = (($x >> 32) & 0xFFFFFFFF) + (($y >> 32) & 0xFFFFFFFF) + ($low >> 32);

            return (($high & 0xFFFFFFFF) << 32) | ($low & 0xFFFFFFFF);
        };
        if ($operator === '+') {
            return $add($a, $b);
        }
        $product = 0;
        foreach ([0, 16, 32, 48] as $shift) {
            $part = (($b >> $shift) & 0xFFFF);
            for ($bit = 0; $bit < 16; $bit++) {
                if (($part >> $bit & 1) === 1) {
                    $product = $add($product, $a << ($shift + $bit));
                }
            }
        }

        return $product;
    }

    /**
     * new T(), for what T stands for.
     *
     * @internal
     */
    public static function create(?string $type): mixed
    {
        return match (true) {
            $type === null => throw new System\MissingMethodException('Cannot create an instance of an unknown type.'),
            in_array($type, ['int', 'long', 'short', 'byte', 'sbyte', 'uint', 'ulong', 'ushort'], true) => 0,
            in_array($type, ['double', 'float', 'decimal'], true) => 0.0,
            $type === 'bool' => false,
            $type === 'char' => "\0",
            is_subclass_of($type, EnumValue::class) => $type::from(0),
            is_subclass_of($type, \BackedEnum::class) => TypeCheck::defaultOf($type),
            class_exists($type) && is_subclass_of($type, ValueType::class) && ((new \ReflectionClass($type))->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0 => self::defaultStruct($type),
            class_exists($type) => new $type(),
            default => throw new System\MissingMethodException("Cannot dynamically create an instance of type '$type'. Reason: No parameterless constructor defined."),
        };
    }

    /**
     * x as T, for what T stands for.
     *
     * @internal
     */
    public static function asType(mixed $value, ?string $type): mixed
    {
        return TypeCheck::isType($value, $type) ? $value : null;
    }

    /**
     * Assigns to the variable that a method with a ref result gives.
     *
     * @internal
     * @param-out mixed $variable
     */
    public static function assign(mixed &$variable, mixed $value): mixed
    {
        return $variable = $value;
    }

    /**
     * @internal
     * @param-out mixed $variable
     */
    public static function change(mixed &$variable, \Closure $change): mixed
    {
        return $variable = $change($variable);
    }

    /**
     * x >>> n: a shift that fills with zeros, in the bits of the left operand's type.
     *
     * @internal
     */
    public static function unsignedShift(int $value, int $count, string $type): int
    {
        if ($type === 'long' || $type === 'ulong') {
            $count &= 63;

            return $count === 0 ? $value : ($value >> $count) & (PHP_INT_MAX >> ($count - 1));
        }
        $shifted = ($value & 0xFFFFFFFF) >> ($count & 31);

        return $type === 'int' && $shifted > 0x7FFFFFFF ? $shifted - 0x100000000 : $shifted;
    }

    /**
     * items[^n]: the n-th element from the end of a string, an array or a list.
     *
     * @internal
     */
    public static function fromEnd(mixed $items, int $n): mixed
    {
        if (is_string($items)) {
            return System\String_::at($items, mb_strlen($items) - $n);
        }
        if ($items === null) {
            throw new System\NullReferenceException();
        }
        if (!is_array($items) && !$items instanceof \ArrayAccess) {
            throw new System\InvalidCastException();
        }

        return $items[(is_countable($items) ? count($items) : 0) - $n];
    }

    /**
     * items[start..end]: the part of a string or an array; a null bound is the beginning or the end.
     *
     * @internal
     */
    public static function slice(mixed $items, ?int $start, bool $startFromEnd, ?int $end, bool $endFromEnd): mixed
    {
        if ($items === null) {
            throw new System\NullReferenceException();
        }
        $text = is_string($items);
        $length = $text ? mb_strlen($items) : (is_array($items) ? count($items) : 0);
        $from = $start === null ? 0 : ($startFromEnd ? $length - $start : $start);
        $to = $end === null ? $length : ($endFromEnd ? $length - $end : $end);
        if ($from < 0 || $to < $from || $to > $length) {
            throw new System\ArgumentOutOfRangeException($from < 0 || $from > $length ? 'startIndex' : 'length');
        }

        return $text ? mb_substr($items, $from, $to - $from) : array_slice(is_array($items) ? $items : [], $from, $to - $from);
    }

    /** The PHP methods that operators are compiled to, by the number of operands. */
    private const array OPERATOR_METHODS = [
        1 => ['+' => 'opUnaryPlus', '-' => 'opUnaryNegation', '!' => 'opLogicalNot', '~' => 'opOnesComplement', '++' => 'opIncrement', '--' => 'opDecrement'],
        2 => [
            '+' => 'opAddition', '-' => 'opSubtraction', '*' => 'opMultiply', '/' => 'opDivision', '%' => 'opModulus',
            '&' => 'opBitwiseAnd', '|' => 'opBitwiseOr', '^' => 'opExclusiveOr', '<<' => 'opLeftShift', '>>' => 'opRightShift', '>>>' => 'opUnsignedRightShift',
            '==' => 'opEquality', '!=' => 'opInequality', '<' => 'opLessThan', '>' => 'opGreaterThan', '<=' => 'opLessThanOrEqual', '>=' => 'opGreaterThanOrEqual',
        ],
    ];

    /**
     * The operator of the class of an operand: a + b of a type parameter.
     *
     * @internal
     */
    public static function callOperator(string $operator, mixed ...$operands): mixed
    {
        $method = self::OPERATOR_METHODS[count($operands)][$operator] ?? '';
        foreach ($operands as $operand) {
            $callable = is_object($operand) ? [$operand::class, $method] : null;
            if ($callable !== null && is_callable($callable)) {
                return $callable(...$operands);
            }
        }
        if (count($operands) === 2 && array_filter($operands, is_object(...)) === []) {
            return Numbers::operate($operator, $operands[0], $operands[1]);
        }
        throw new System\NotSupportedException("The operator '$operator' is not declared.");
    }

    /**
     * items[range] of an array, a string, or of what has a length and a slice method.
     *
     * @internal
     */
    public static function part(mixed $items, System\Range $range): mixed
    {
        if ($items === null) {
            throw new System\NullReferenceException();
        }
        $length = match (true) {
            is_string($items) => mb_strlen($items),
            is_array($items), $items instanceof \Countable => count($items),
            is_object($items) && property_exists($items, 'Length') => $items->Length,
            is_object($items) && property_exists($items, 'Count') => $items->Count,
            default => 0,
        };
        $length = is_int($length) ? $length : 0;
        $from = $range->Start->getOffset($length);
        $to = $range->End->getOffset($length);
        if ($from < 0 || $to < $from || $to > $length) {
            throw new System\ArgumentOutOfRangeException('length');
        }

        return match (true) {
            is_string($items) => mb_substr($items, $from, $to - $from),
            is_array($items) => array_slice($items, $from, $to - $from),
            $items instanceof System\Array_ => new System\Array_(array_slice($items->items, $from, $to - $from), $items->of),
            $items instanceof System\Collections\Generic\List_ => $items->getRange($from, $to - $from),
            is_object($items) && method_exists($items, 'slice') => $items->slice($from, $to - $from),
            default => throw new System\InvalidCastException(),
        };
    }

    /**
     * The value for a pattern variable of a struct type (o is Point p): a copy of the struct.
     *
     * @internal
     */
    public static function unboxed(mixed $value): mixed
    {
        return $value instanceof ValueType ? clone $value : $value;
    }

    /**
     * MemberwiseClone(): a copy of the object whose fields hold what the original's do, the structs in them copied, as
     * .NET copies the object's bytes (an object in a field is the same object).
     *
     * @internal
     */
    public static function memberwiseClone(object $value): object
    {
        $copy = clone $value;
        for ($class = new \ReflectionObject($copy); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() !== $class->getName() || $property->isStatic() || $property->isReadOnly()
                    || $property->isVirtual() || !$property->isInitialized($copy)) {
                    continue;
                }
                $field = $property->getValue($copy);
                if ($field instanceof ValueType && !$field instanceof \UnitEnum) {
                    $property->setValue($copy, clone $field);
                }
            }
        }

        return $copy;
    }

    /**
     * A new array with copies of the structs in it.
     *
     * @internal
     * @template TKey of array-key
     * @template TValue
     * @param array<TKey, TValue> $structs
     * @return array<TKey, TValue>
     */
    public static function copyElements(array $structs): array
    {
        return array_map(static fn(mixed $struct): mixed => is_object($struct) ? clone $struct : $struct, $structs);
    }

    /**
     * this = value; in a struct: every field takes the value's.
     *
     * @internal
     */
    public static function assignStruct(object $struct, object $value): object
    {
        (function (object $value): void {
            foreach (get_object_vars($value) as $name => $field) {
                $this->{$name} = is_object($field) && $field instanceof ValueType ? clone $field : $field;
            }
        })->call($struct, $value);

        return $struct;
    }

    /**
     * After a runtime method's out argument of a struct type: the variable is a copy of the struct the method stored
     * in it (the dictionary keeps its own), or the default when there was none. Returns the call's result.
     *
     * @internal
     */
    public static function outCopy(mixed $result, mixed &$variable, object $default): mixed
    {
        $variable = is_object($variable) ? clone $variable : $default;

        return $result;
    }

    /**
     * After a call with an out argument of a value type: the variable's default (0, false, ...) when the
     * runtime method left it null, as C#'s out parameters are always assigned. Returns the call's result.
     *
     * @internal
     */
    public static function outDefault(mixed $result, mixed &$variable, mixed $default): mixed
    {
        $variable ??= $default;

        return $result;
    }

    /**
     * A double converted to an integral type, as .NET 9 and later do: NaN is 0, values out of range
     * saturate (int.MaxValue for (int)3e10). Narrower types go through int and are cut by the caller.
     *
     * @internal
     * @param 'int'|'long'|'uint'|'ulong' $type
     */
    /**
     * checked((int)d): the integer part, or OverflowException when it does not fit the type (also NaN).
     *
     * @internal
     */
    public static function checkedTruncate(float $value, string $type): int
    {
        $whole = $value < 0 ? ceil($value) : floor($value);
        if (!is_finite($value) || $whole >= 9.2233720368547758E18 || $whole < -9.2233720368547758E18) {
            throw new System\OverflowException('Arithmetic operation resulted in an overflow.');
        }

        return self::checked((int) $whole, $type);
    }

    public static function truncate(float $value, string $type): int
    {
        if (is_nan($value)) {
            return 0;
        }
        [$min, $max] = match ($type) {
            'long' => [-9.2233720368547758E18, 9.2233720368547758E18],
            'ulong' => [0.0, 9.2233720368547758E18],
            'uint' => [0.0, 4294967295.0],
            default => [-2147483648.0, 2147483647.0],
        };
        if ($value >= $max) {
            return $max >= 9.2233720368547758E18 ? PHP_INT_MAX : (int) $max;
        }
        if ($value <= $min) {
            return $min <= -9.2233720368547758E18 ? PHP_INT_MIN : (int) $min;
        }

        return (int) $value;
    }

    /**
     * An array as text: its type's name ("System.Int32[]"), which the compiler knows; null is "".
     *
     * @internal
     * @param System\Array_<mixed>|null $array
     */
    public static function arrayName(?System\Array_ $array, string $name): string
    {
        return $array === null ? '' : $name;
    }

    /**
     * A float (System.Single) value: the double rounded to single precision, as float arithmetic gives it.
     *
     * @internal
     */
    public static function single(int|float|null $value): ?float
    {
        if ($value === null) {
            return null;
        }
        $rounded = unpack('g', pack('g', $value));

        return is_array($rounded) && is_float($rounded[1]) ? $rounded[1] : (float) $value;
    }

    /**
     * A float (System.Single) as .NET's ToString() writes it: the shortest digits that read back as the
     * same float (0.33333334, 3.4028235E+38), in scientific notation from an exponent of 9.
     *
     * @internal
     */
    public static function singleText(?float $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_nan($value) || is_infinite($value)) {
            return self::shortest($value);
        }
        $info = System\Globalization\CultureInfo::otherNumbers();
        if ($info !== null && !self::$plainSingle) {
            self::$plainSingle = true;
            try {
                return strtr(self::singleText($value), ['.' => $info->NumberDecimalSeparator, '-' => $info->NegativeSign]);
            } finally {
                self::$plainSingle = false;
            }
        }
        if ($value == 0.0) {
            return fdiv(1.0, $value) < 0 ? '-0' : '0'; // -0.0f is "-0", as a double's
        }
        for ($digits = 1; $digits <= 9; $digits++) {
            $candidate = (float) sprintf('%.' . ($digits - 1) . 'e', $value);
            if (self::single($candidate) === self::single($value)) {
                return self::general($candidate, null, 9);
            }
        }

        return self::general($value, null, 9);
    }

    /**
     * A double as .NET's ToString() writes it, for a value of static type double (null is "").
     *
     * @internal
     */
    public static function doubleText(?float $value): string
    {
        if ($value !== null && System\Globalization\CultureInfo::numbers() !== null) {
            return NumberFormat::format($value, 'R');
        }

        return $value === null ? '' : self::shortest($value);
    }

    /**
     * A decimal as .NET's ToString() writes it: without an exponent (0.0000000001); with up to 15
     * significant digits, as SharpPHP's decimal is a double.
     *
     * @internal
     */
    public static function decimalText(?float $value): string
    {
        return $value === null ? '' : NumberFormat::decimalText($value);
    }

    /**
     * A double as .NET's ToString() writes it: the shortest digits that read back as the same double
     * (0.30000000000000004, 1E+21, 5E-324).
     *
     * @internal
     */
    public static function shortest(float $value): string
    {
        return is_nan($value) ? 'NaN' : (is_infinite($value) ? ($value > 0 ? '∞' : '-∞') : self::general($value, null));
    }

    /**
     * The alignment of an interpolation or composite format: {x,8} pads on the left to 8 characters,
     * {x,-8} on the right; longer text is kept whole.
     */
    public static function align(mixed $text, int $width): string
    {
        $text = self::str($text);

        return mb_str_pad($text, abs($width), ' ', $width < 0 ? STR_PAD_RIGHT : STR_PAD_LEFT);
    }

    /**
     * value.ToString(format) of a decimal: decimals round half away from zero (2.345m with F2 is 2.35).
     *
     * @internal
     */
    public static function formatDecimal(mixed $value, string $format): string
    {
        return is_int($value) || is_float($value) ? NumberFormat::format($value, $format, 'decimal') : self::format($value, $format);
    }

    /**
     * value.ToString(format) of a float: "G" and "R" give its single-precision digits, custom formats
     * start from 7 significant digits.
     *
     * @internal
     */
    public static function formatSingle(mixed $value, string $format): string
    {
        return is_int($value) || is_float($value) ? NumberFormat::format($value, $format, 'float') : self::format($value, $format);
    }

    /**
     * value.ToString(format) of an sbyte, a short, a long or a ulong: "X" and "B" write the bits of its type (an
     * sbyte's -1 is FF, a long's FFFFFFFFFFFFFFFF).
     *
     * @internal
     */
    public static function formatInteger(mixed $value, string $type, string $format): string
    {
        return is_int($value) ? NumberFormat::format($value, $format, $type) : self::format($value, $format);
    }

    /**
     * A value as composite formatting ({0}, $"{value}") and TextWriter.Write(object) write it: an IFormattable through
     * its ToString(null, null), anything else as Op::str() does.
     *
     * @internal
     */
    public static function written(mixed $value, ?System\IFormatProvider $provider = null): string
    {
        return $value instanceof System\IFormattable ? self::str($value->toString(null, $provider)) : self::str($value);
    }

    /** Standard and custom C# format strings: F2, N0, D5, X, P1, E3, 0.00, yyyy-MM-dd ... */
    public static function format(mixed $value, string $format): string
    {
        if ($value instanceof TypedNumber) {
            return $value->format($format);
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(self::dateFormat($format));
        }
        if ($value instanceof \BackedEnum || $value instanceof EnumValue) {
            return self::enumText($value, $format);
        }
        // An IFormattable: its ToString(format, formatProvider), with no provider, as .NET's interpolation calls it.
        if ($value instanceof System\IFormattable) {
            return self::str($value->toString($format === '' ? null : $format, null));
        }
        // $"{date:yyyy-MM-dd}", {0:c}: a value whose ToString takes a format (DateTime, TimeSpan) gets it.
        if (is_object($value) && method_exists($value, 'ToString')) {
            $first = (new \ReflectionMethod($value, 'ToString'))->getParameters()[0] ?? null;
            $type = $first?->getType();
            if ($type instanceof \ReflectionNamedType && $type->getName() === 'string') {
                return self::str($value->toString($format));
            }
        }
        if (!is_int($value) && !is_float($value)) {
            return self::str($value);
        }

        return NumberFormat::format($value, $format);
    }

    /**
     * formattable.ToString(format, formatProvider) of an IFormattable, which may be a number or an enum: its text in
     * the format and in the provider's culture (the current one without).
     *
     * @internal the compiler emits it
     */
    public static function formatted(mixed $value, ?string $format, ?System\IFormatProvider $provider): string
    {
        if ($value instanceof System\IFormattable) {
            return self::str($value->toString($format, $provider));
        }

        return System\Globalization\CultureInfo::using($provider, static fn(): string => $format === null || $format === '' ? self::str($value) : self::format($value, $format));
    }

    /**
     * value.ToString("D") of an enum: its number, or its name.
     *
     * @internal
     */
    public static function enumText(mixed $value, string $format): string
    {
        $number = $value instanceof \BackedEnum || $value instanceof EnumValue ? $value->value : null;

        return match (true) {
            $value === null => throw new System\NullReferenceException(),
            !is_int($number) || in_array($format, ['', 'G', 'g', 'F', 'f'], true) => self::str($value),
            in_array($format, ['D', 'd'], true) => (string) $number,
            in_array($format, ['X', 'x'], true) => sprintf('%08X', $number & 0xFFFFFFFF),
            default => throw new System\FormatException('Format string can be only "G", "g", "X", "x", "F", "f", "D" or "d".'),
        };
    }

    private static function dateFormat(string $format): string
    {
        $map = [
            'yyyy' => 'Y', 'yy' => 'y', 'MMMM' => 'F', 'MMM' => 'M', 'MM' => 'm', 'M' => 'n', 'dddd' => 'l',
            'ddd' => 'D', 'dd' => 'd', 'd' => 'j', 'HH' => 'H', 'H' => 'G', 'hh' => 'h', 'h' => 'g', 'mm' => 'i',
            'ss' => 's', 'fff' => 'v', 'tt' => 'A',
        ];

        return preg_replace_callback(
            '/yyyy|yy|MMMM|MMM|MM|M|dddd|ddd|dd|d|HH|H|hh|h|mm|ss|fff|tt|[A-Za-z]/',
            static fn(array $m): string => $map[$m[0]] ?? '\\' . $m[0],
            $format,
        ) ?? $format;
    }

    /**
     * Default object.Equals semantics. A NaN equals a NaN, as double.Equals has it (list.Contains(double.NaN), a record
     * of a NaN), though NaN == NaN is false.
     */
    public static function equals(mixed $a, mixed $b): bool
    {
        if (is_object($a) && method_exists($a, 'Equals') && !$a instanceof IEqualityComparer) {
            return (bool) $a->equals($b);
        }
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b || (is_float($a) && is_float($b) && is_nan($a) && is_nan($b));
        }

        return $a === $b;
    }

    /**
     * x is double.NaN of a value of any type (object, double?): whether it is a NaN.
     *
     * @internal compiled code tests patterns
     */
    public static function isNaN(mixed $value): bool
    {
        return is_float($value) && is_nan($value);
    }

    /**
     * t == u of tuples: C# compares the elements with ==, so a NaN element is unequal to a NaN (t.Equals(u) is true).
     *
     * @internal compiled code compares tuples
     */
    public static function tupleEquals(mixed $a, mixed $b): bool
    {
        if ($a instanceof System\ValueTuple && $b instanceof System\ValueTuple) {
            if (count($a->items) !== count($b->items)) {
                return false;
            }
            foreach ($a->items as $i => $item) {
                if (!self::tupleEquals($item, $b->items[$i] ?? null)) {
                    return false;
                }
            }

            return true;
        }
        if (is_float($a) || is_float($b)) {
            return (is_int($a) || is_float($a)) && (is_int($b) || is_float($b)) && $a == $b;
        }

        return self::equals($a, $b);
    }

    /**
     * The key HashSet, Dictionary, Distinct and GroupBy file a value under, agreeing with equals(): 1 and
     * 1.0 share one, 0.1 + 0.2 and 0.3 do not. Null for an object with its own GetHashCode() (a record,
     * a struct, DateTime, a class overriding it): such values are equal by Equals(), which the
     * collection asks among the values of the same hash code (see EqualityKeys).
     *
     * @internal
     */
    public static function key(mixed $value): ?string
    {
        return match (true) {
            is_int($value) => 'i:' . $value,
            is_string($value) => 's:' . $value,
            $value === null => 'n',
            is_bool($value) => $value ? 'b:1' : 'b:0',
            is_float($value) => is_finite($value) && floor($value) === $value && abs($value) < 9.2e18
                ? 'i:' . (int) $value
                : 'f:' . (is_nan($value) ? 'NaN' : sprintf('%.17g', $value)),
            $value instanceof \UnitEnum => 'e:' . $value::class . '::' . $value->name,
            $value instanceof EnumNumber => 'e:' . $value->enum . '::' . $value->value,
            $value instanceof EnumValue => 'e:' . $value::class . '::' . $value->value,
            $value instanceof System\ValueTuple => self::tupleKey($value),
            is_object($value) => !$value instanceof \Closure && !$value instanceof IEqualityComparer && method_exists($value, 'GetHashCode') ? null : 'o:' . spl_object_id($value),
            is_array($value) => 'a:' . self::arrayKey($value),
            default => 'x:' . get_debug_type($value),
        };
    }

    /**
     * "x is IList<T>" (ICollection, IReadOnlyList, IReadOnlyCollection): what the value's .NET type
     * implements; an array implements all of them.
     *
     * @internal
     */
    public static function isCollection(mixed $value, string $interface): bool
    {
        if (is_array($value)) {
            return true;
        }
        // System.Collections' ICollection and IList ("Collections.IList"): HashSet<T> is no ICollection.
        if (str_starts_with($interface, 'Collections.')) {
            $name = substr($interface, 12);

            // The library's collections say so in a docblock (@sharp-nongeneric), a program's by a marker interface.
            return match (true) {
                $value instanceof System\Array_ => $name !== 'IDictionary',
                $name === 'IList' && $value instanceof NonGenericList, $name === 'ICollection' && $value instanceof NonGenericCollection => true,
                is_object($value) => in_array($name, CollectionTypes::nonGeneric($value), true),
                default => false,
            };
        }
        $implements = match (true) {
            $value instanceof System\Array_ => ['IList', 'ICollection', 'IReadOnlyList', 'IReadOnlyCollection'],
            is_object($value) && ($collections = CollectionTypes::of($value)) !== [] => $collections,
            is_object($value) && str_starts_with($value::class, 'SharpPhp\\Runtime\\') => [],
            $value instanceof \Traversable && $value instanceof \Countable => $value instanceof \ArrayAccess ? ['IList', 'ICollection', 'IReadOnlyList', 'IReadOnlyCollection'] : ['ICollection', 'IReadOnlyCollection'],
            default => [],
        };

        return in_array($interface, $implements, true);
    }

    /**
     * C#'s GetHashCode() of any value: an int is itself, equal values (by equals()) have equal codes, an
     * object without its own GetHashCode() has one of its identity.
     *
     * @internal
     */
    public static function hashCode(mixed $value): int
    {
        return match (true) {
            is_int($value) => $value >= -2147483648 && $value <= 2147483647 ? $value : self::int32($value ^ ($value >> 32)),
            $value === null => 0,
            is_bool($value) => $value ? 1 : 0,
            is_float($value) => is_finite($value) && floor($value) === $value && abs($value) < 9.2e18
                ? self::hashCode((int) $value)
                : self::int32(crc32(is_nan($value) ? 'NaN' : pack('e', $value))),
            is_string($value) => self::int32(crc32($value)),
            $value instanceof \BackedEnum, $value instanceof EnumValue => self::hashCode($value->value),
            $value instanceof \UnitEnum => self::int32(crc32($value::class . '::' . $value->name)),
            is_object($value) => !$value instanceof \Closure && !$value instanceof IEqualityComparer && method_exists($value, 'GetHashCode') ? self::int32(self::intOf($value->getHashCode())) : spl_object_id($value),
            is_array($value) => self::combine($value),
            default => 0,
        };
    }

    /**
     * The Equals() of a record and a struct: every field equal by equals() (C# compares each field with
     * its type's Equals: strings exactly, nested records by value, classes by reference), private ones
     * and those of base records included.
     *
     * @internal
     */
    public static function fieldsEqual(object $a, object $b): bool
    {
        $left = (array) $a;
        $right = (array) $b;
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $name => $value) {
            if (!array_key_exists($name, $right) || !self::equals($value, $right[$name])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The GetHashCode() of a record and a struct: combined from every field's, so that equal values
     * (fieldsEqual) have equal codes.
     *
     * @internal
     */
    public static function fieldsHash(object $value): int
    {
        return self::combine((array) $value);
    }

    /** @param array<mixed> $values */
    private static function combine(array $values): int
    {
        $hash = 17;
        foreach ($values as $value) {
            $hash = ($hash * 31 + self::hashCode($value)) & 0xFFFFFFFF;
        }

        return self::int32($hash);
    }

    private static function intOf(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }

    private static function int32(int $value): int
    {
        $value &= 0xFFFFFFFF;

        return $value > 0x7FFFFFFF ? $value - 0x100000000 : $value;
    }

    /** Equal tuples have the same key; null when an element has none of its own. */
    private static function tupleKey(System\ValueTuple $tuple): ?string
    {
        $key = 't:';
        foreach ($tuple->items as $item) {
            $part = self::key($item);
            if ($part === null) {
                return null;
            }
            $key .= strlen($part) . ':' . $part;
        }

        return $key;
    }

    /** @param array<mixed> $value */
    private static function arrayKey(array $value): string
    {
        $parts = [];
        foreach ($value as $k => $item) {
            $parts[] = (is_int($k) ? $k : 's' . $k) . '=' . (self::key($item) ?? 'h' . self::hashCode($item));
        }

        return '[' . implode(',', $parts) . ']';
    }

    /**
     * C#'s lifted operator for a + b, a - b and -a on nullable values (DateTime? + TimeSpan): null when
     * an operand is null, else what the operator's method gives.
     */
    public static function lifted(\Closure $operator, mixed ...$operands): mixed
    {
        return in_array(null, $operands, true) ? null : $operator(...$operands);
    }

    /**
     * C#'s lifted <, >, <= and >= of nullable numbers: false when either is null.
     *
     * @internal
     * @param \Closure(mixed, mixed): bool $test
     */
    public static function liftedTest(\Closure $test, mixed $a, mixed $b): bool
    {
        return $a !== null && $b !== null && $test($a, $b);
    }

    /** bool? & bool?: false when either is false, else null when either is null. @internal */
    public static function boolAnd(?bool $a, ?bool $b): ?bool
    {
        return $a === false || $b === false ? false : ($a === null || $b === null ? null : true);
    }

    /** bool? | bool?: true when either is true, else null when either is null. @internal */
    public static function boolOr(?bool $a, ?bool $b): ?bool
    {
        return $a === true || $b === true ? true : ($a === null || $b === null ? null : false);
    }

    /**
     * C#'s lifted comparison of nullable values (DateTime? < DateTime?): false when either side is
     * null, else the sign of $compare($a, $b) checked with the operator.
     *
     * @param \Closure(mixed, mixed): int $compare
     * @param '<'|'>'|'<='|'>=' $op
     */
    public static function liftedCompare(mixed $a, mixed $b, \Closure $compare, string $op): bool
    {
        if ($a === null || $b === null) {
            return false;
        }
        $sign = $compare($a, $b);

        return match ($op) {
            '<' => $sign < 0,
            '>' => $sign > 0,
            '<=' => $sign <= 0,
            '>=' => $sign >= 0,
        };
    }

    /**
     * Default ordering (Comparer<T>.Default): null first, enums by value, IComparable objects by
     * CompareTo, strings like .NET's culture-aware comparer (letters case-insensitively, then
     * lowercase first; digits as text: "10" < "9"), numbers numerically. Returns -1, 0 or 1.
     */
    public static function compare(mixed $a, mixed $b): int
    {
        return match (true) {
            $a === $b => 0,
            is_float($a) && is_float($b) && !is_nan($a) && !is_nan($b) => $a <=> $b,
            $a === null => -1,
            $b === null => 1,
            ($a instanceof \BackedEnum || $a instanceof EnumValue) && ($b instanceof \BackedEnum || $b instanceof EnumValue) => $a->value <=> $b->value,
            is_object($a) && method_exists($a, 'CompareTo') => $a->compareTo($b) <=> 0,
            is_object($b) && method_exists($b, 'CompareTo') => -($b->compareTo($a) <=> 0),
            is_string($a) && is_string($b) => self::compareStrings($a, $b),
            is_object($a) || is_object($b) => $a instanceof \DateTimeInterface ? $a <=> $b : throw new System\ArgumentException('At least one object must implement IComparable.'),
            is_float($a) && is_nan($a) => is_float($b) && is_nan($b) ? 0 : -1, // NaN first, as .NET sorts it
            is_float($b) && is_nan($b) => 1,
            is_string($a) !== is_string($b) => throw new System\ArgumentException('Object must be of type ' . substr(TypeName::of($a), 7) . '.'),
            default => $a <=> $b,
        };
    }

    /** string.Compare(a, b): case-insensitive order first; on a tie, lowercase sorts before uppercase. */
    public static function compareStrings(string $a, string $b, bool $ignoreCase = false): int
    {
        // Letters and digits of ASCII are in the order of every culture: by letter, lower case first.
        if (self::$collation === false || (ctype_alnum($a) && ctype_alnum($b))) {
            $order = strcmp(mb_strtolower($a), mb_strtolower($b)) <=> 0;

            return $ignoreCase ? $order : ($order ?: (strcmp($b, $a) <=> 0));
        }
        self::$collation ??= extension_loaded('intl');
        if (self::$collation === false) {
            return self::compareStrings($a, $b, $ignoreCase);
        }
        // As .NET on Linux and macOS: the order of ICU for the current culture.
        $locale = System\Globalization\CultureInfo::collationLocale();
        $collator = self::$collators[$locale . ($ignoreCase ? '/i' : '')] ??= self::collator($locale, $ignoreCase);

        return (int) $collator->compare($a, $b) <=> 0;
    }

    /**
     * What strings equal in the current culture's order have in common, as compareStrings() compares them: ICU's sort
     * key ("\u00e9" and "e\u0301" have one), or without PHP's intl extension the string (in lower case to ignore case).
     *
     * @internal
     */
    public static function collationKey(string $s, bool $ignoreCase = false): string
    {
        self::$collation ??= extension_loaded('intl');
        if (self::$collation === false) {
            return $ignoreCase ? mb_strtolower($s) : $s;
        }
        $locale = System\Globalization\CultureInfo::collationLocale();
        $collator = self::$collators[$locale . ($ignoreCase ? '/i' : '')] ??= self::collator($locale, $ignoreCase);

        return (string) $collator->getSortKey($s);
    }

    /**
     * For each string a key whose bytes are in the order of the strings (ICU's sort keys), or null without PHP's intl
     * extension: sorting many strings compares the keys.
     *
     * @internal
     * @param array<int, mixed> $strings
     * @return array<int, string>|null
     */
    public static function sortKeys(array $strings): ?array
    {
        self::$collation ??= extension_loaded('intl');
        if (self::$collation === false) {
            return null;
        }
        $locale = System\Globalization\CultureInfo::collationLocale();
        $collator = self::$collators[$locale] ??= self::collator($locale, false);

        return array_map(static fn(mixed $s): string => (string) $collator->getSortKey(is_string($s) ? $s : ''), $strings);
    }

    private static bool $plainSingle = false;

    /** Whether PHP's intl extension orders the strings; null until it is known. */
    private static ?bool $collation = null;

    /** @var array<string, \Collator> */
    private static array $collators = [];

    private static function collator(string $locale, bool $ignoreCase): \Collator
    {
        $collator = new \Collator($locale);
        $collator->setStrength($ignoreCase ? \Collator::SECONDARY : \Collator::TERTIARY);

        return $collator;
    }

    /**
     * "record with { Name = value }": copies every stored property (bypassing the constructor,
     * like C#'s copy constructor) and applies the changes. Readonly properties are initialized
     * from their declaring class's scope.
     *
     * @template T of object
     * @param T $source
     * @param array<string, mixed> $changes
     * @return T
     */
    public static function with(?object $source, array $changes): object
    {
        if ($source === null) {
            throw new System\NullReferenceException();
        }
        $class = new \ReflectionClass($source);
        $copy = $class->newInstanceWithoutConstructor();
        for ($current = $class; $current !== false; $current = $current->getParentClass()) {
            $stored = [];
            $accessors = []; // properties with accessor bodies: set through their init/set accessor
            foreach ($current->getProperties() as $property) {
                $name = $property->getName();
                if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $current->getName()) {
                    continue;
                }
                if ($property->isVirtual()) {
                    if (array_key_exists($name, $changes)) {
                        $accessors[$name] = $changes[$name];
                    }
                } elseif (array_key_exists($name, $changes)) {
                    $stored[$name] = $changes[$name];
                } elseif ($property->isInitialized($source)) {
                    $stored[$name] = $property->getValue($source);
                }
            }
            (\Closure::bind(static function () use ($copy, $stored, $accessors): void {
                foreach ([...$stored, ...$accessors] as $name => $value) {
                    $copy->$name = $value;
                }
            }, null, $current->getName()))();
        }

        return $copy;
    }

    /** "x as T" */
    public static function as(mixed $value, string $type): mixed
    {
        return TypeCheck::matches($value, $type) && $value !== null ? $value : null;
    }

    /** "(T)x" for reference types: throws InvalidCastException like C#. */
    public static function cast(mixed $value, string $type): mixed
    {
        if ($value === null || TypeCheck::matches($value, $type)) {
            return TypeCheck::coerce($value, $type);
        }
        // (string[])x of an array that PHP code made.
        if (is_array($value) && str_ends_with($type, '[]')) {
            return System\Array_::of($value, ltrim(substr($type, 0, -2), '?'));
        }

        throw new InvalidCastException(sprintf(
            "Unable to cast object of type '%s' to type '%s'.",
            TypeName::of($value),
            TypeName::ofSpec($type),
        ));
    }

    /**
     * (IComparable<string>)o, (IEquatable<int>)o: o when "o is" that interface of that type argument (a string, a
     * number or a bool of that type, or an object that implements it), else InvalidCastException.
     *
     * @internal
     * @param class-string $interface
     */
    public static function castInterface(mixed $value, string $interface, string $argument): mixed
    {
        if ($value === null || TypeCheck::isInterface($value, $interface, $argument)) {
            return $value;
        }

        throw new InvalidCastException(sprintf(
            "Unable to cast object of type '%s' to type '%s[%s]'.",
            TypeName::of($value),
            TypeName::ofSpec($interface),
            TypeName::ofSpec(ltrim($argument, '?')),
        ));
    }

    /**
     * ICloneable's Clone(): a string's is the string itself.
     *
     * @internal
     */
    public static function cloneOf(System\ICloneable|string $value): mixed
    {
        return is_string($value) ? $value : $value->clone();
    }

    /**
     * (IList<int>)x, (IEnumerable)x: x when "x is IList<int>" (of the interface alone: type arguments are not kept),
     * else InvalidCastException. A string is an IEnumerable, and an IEnumerable<char> of its chars.
     *
     * @internal
     */
    public static function castSequence(mixed $value, string $interface, string $name, bool $chars = false): mixed
    {
        $ok = match (true) {
            $value === null => true,
            $interface === 'Collections.IEnumerable' => is_iterable($value) || is_string($value),
            $interface === 'IEnumerable' => is_iterable($value) || ($chars && is_string($value)),
            default => self::isCollection($value, $interface),
        };
        if (!$ok) {
            throw new InvalidCastException(sprintf("Unable to cast object of type '%s' to type '%s'.", TypeName::of($value), $name));
        }

        return $chars && is_string($value) ? System\String_::chars($value) : $value;
    }

    /**
     * Object initializer: new Person { Name = "Ann" }. A nested initializer (Items = { "a" },
     * Address = { City = "X" }) is applied to the member's current value, which must not be null.
     *
     * @template T of object
     * @param T $object
     * @param array<string, mixed> $values
     * @param array<string, \Closure(object): mixed> $nested
     * @return T
     */
    public static function init(object $object, array $values, array $nested = []): object
    {
        foreach ($values as $name => $value) {
            // The compiler checked that the setter is accessible where the initializer is written;
            // assign from the declaring class's scope so private(set)/protected(set) work too.
            $declaring = property_exists($object, $name) ? (new \ReflectionProperty($object, $name))->getDeclaringClass()->getName() : $object::class;
            (\Closure::bind(static function () use ($object, $name, $value): void {
                $object->$name = $value;
            }, null, $declaring))();
        }
        foreach ($nested as $name => $apply) {
            $current = $object->$name;
            if (!is_object($current)) {
                throw new System\NullReferenceException();
            }
            $apply($current);
        }

        return $object;
    }

    /**
     * d[key] += value / d[key]++ on a collection. PHP cannot change an ArrayAccess element in place
     * ("Indirect modification of overloaded element"), so the element is read, changed and written back.
     *
     * @param \ArrayAccess<mixed, mixed> $target
     * @param \Closure(mixed): mixed $change computes the new value from the old one
     * @param bool $returnOld true for postfix d[key]++ used as a value
     */
    public static function update(\ArrayAccess $target, mixed $key, \Closure $change, bool $returnOld = false): mixed
    {
        $old = $target[$key];
        $new = $change($old);
        $target[$key] = $new;

        return $returnOld ? $old : $new;
    }

    /**
     * The index of an array element that is written, checked: arr[i] = x compiles to
     * $arr[Op::index($arr, $i)] = $x. A C# array has a fixed length, so an index outside it throws
     * IndexOutOfRangeException, while PHP would add the element and make the array longer.
     *
     * The index is returned unchanged, so that the check sits inside the write and also covers
     * arr[i] += x, arr[i]++, arr[i] ??= x and out arr[i]. An element counts as present exactly when a
     * read finds it (a read of a missing one throws through ErrorHandler). The array is passed by
     * value, which PHP does without copying it.
     *
     * @param array<mixed> $array
     */
    public static function index(array $array, int|string $index): int|string
    {
        if (!\array_key_exists($index, $array)) {
            throw new System\IndexOutOfRangeException();
        }

        return $index;
    }

    /**
     * lock (gate): one thread runs SharpPHP code, so a lock is always free; the gate must be an object.
     *
     * @internal the compiler emits it for lock statements
     */
    public static function lockTarget(mixed $gate): void
    {
        if ($gate === null) {
            throw new System\ArgumentNullException('obj');
        }
    }

    /**
     * A number cut to a smaller integral type, as C# does without overflow checks: (byte)300 is 44,
     * (sbyte)200 is -56; also what byte b += 100 stores.
     *
     * @internal the compiler emits it for casts and for compound assignments to byte, short, ...
     */
    public static function narrow(int $value, string $type): int
    {
        return match ($type) {
            'byte' => $value & 0xFF,
            'sbyte' => (($value + 0x80) & 0xFF) - 0x80,
            'short' => (($value + 0x8000) & 0xFFFF) - 0x8000,
            'ushort' => $value & 0xFFFF,
            'int' => (($value + 0x80000000) & 0xFFFFFFFF) - 0x80000000,
            'uint' => $value & 0xFFFFFFFF,
            default => $value,
        };
    }

    /** The size of new T[n]: .NET throws OverflowException for a negative one. */
    public static function arraySize(int $size): int
    {
        if ($size < 0) {
            throw new System\OverflowException('Arithmetic operation resulted in an overflow.');
        }

        return $size;
    }

    /**
     * Collection initializer: new List<int> { 1, 2 } (calls Add for each element).
     *
     * @template T of object
     * @param T $collection
     * @param iterable<mixed> $items
     * @return T
     */
    public static function collect(object $collection, iterable $items): object
    {
        if (!method_exists($collection, 'Add')) {
            throw new System\InvalidOperationException('A collection initializer needs an Add method on ' . TypeName::of($collection));
        }
        foreach ($items as $item) {
            $collection->add($item);
        }

        return $collection;
    }

    /**
     * Collection initializer with pairs: new Dictionary<string, int> { { "a", 1 } }
     *
     * @template T of object
     * @param T $collection
     * @param list<list<mixed>> $pairs
     * @return T
     */
    public static function addPairs(object $collection, array $pairs): object
    {
        if (!method_exists($collection, 'Add')) {
            throw new System\InvalidOperationException('A collection initializer needs an Add method on ' . TypeName::of($collection));
        }
        foreach ($pairs as $pair) {
            $collection->add(...$pair);
        }

        return $collection;
    }

    /**
     * Index initializer: new Dictionary<string, int> { ["a"] = 1 }
     *
     * @template T of \ArrayAccess<mixed, mixed>
     * @param T $collection
     * @param list<array{0: mixed, 1: mixed}> $pairs
     * @return T
     */
    public static function setIndexes(\ArrayAccess $collection, array $pairs): \ArrayAccess
    {
        foreach ($pairs as [$key, $value]) {
            $collection[$key] = $value;
        }

        return $collection;
    }
}
