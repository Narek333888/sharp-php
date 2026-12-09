<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Math
 */
final class Math
{
    public const float PI = M_PI;
    public const float E = M_E;
    public const float Tau = 2 * M_PI;

    /**
     * Math.Abs(x): an int stays an int, a double a double (-0.0 gives 0.0). No OverflowException as in .NET:
     * Math.Abs(int.MinValue) is 2147483648, and Math.Abs(long.MinValue) a double. The overloads are .NET's, in its
     * order (that of C#'s errors); a decimal's are decimal's own.
     *
     * @sharp-overload fn(decimal $value): decimal
     * @sharp-overload fn(double $value): double
     * @sharp-overload fn(short $value): short
     * @sharp-overload fn(int32 $value): int32
     * @sharp-overload fn(long $value): long
     * @sharp-overload fn(sbyte $value): sbyte
     * @sharp-overload fn(single $value): single
     */
    public static function abs(int|float $value): int|float
    {
        $result = abs($value);
        if (is_float($result) && is_int($value)) {
            self::absOverflow(); // long.MinValue
        }

        return $result;
    }

    /**
     * Math.Abs(n) of an int, short or sbyte, whose least value has no positive counterpart: OverflowException for it.
     *
     * @internal the compiler calls it where the argument is of such a type
     */
    public static function absOf(int $value, int $min): int
    {
        return $value === $min ? self::absOverflow() : abs($value);
    }

    private static function absOverflow(): never
    {
        throw new OverflowException('Negating the minimum value of a twos complement number is invalid.');
    }

    /**
     * As .NET: NaN when either is NaN, and 0.0 is larger than -0.0.
     *
     * @sharp-overload fn(byte $val1, byte $val2): byte
     * @sharp-overload fn(decimal $val1, decimal $val2): decimal
     * @sharp-overload fn(double $val1, double $val2): double
     * @sharp-overload fn(short $val1, short $val2): short
     * @sharp-overload fn(int32 $val1, int32 $val2): int32
     * @sharp-overload fn(long $val1, long $val2): long
     * @sharp-overload fn(sbyte $val1, sbyte $val2): sbyte
     * @sharp-overload fn(single $val1, single $val2): single
     * @sharp-overload fn(ushort $val1, ushort $val2): ushort
     * @sharp-overload fn(uint $val1, uint $val2): uint
     * @sharp-overload fn(ulong $val1, ulong $val2): ulong
     */
    public static function max(int|float $a, int|float $b): int|float
    {
        if (is_int($a) && is_int($b)) {
            return $a >= $b ? $a : $b;
        }
        if (is_nan((float) $a) || is_nan((float) $b)) {
            return NAN;
        }
        if ($a == $b) {
            return self::isNegativeZero($a) ? $b : $a;
        }

        return $a > $b ? $a : $b;
    }

    /**
     * As .NET: NaN when either is NaN, and -0.0 is smaller than 0.0.
     *
     * @sharp-overload fn(byte $val1, byte $val2): byte
     * @sharp-overload fn(decimal $val1, decimal $val2): decimal
     * @sharp-overload fn(double $val1, double $val2): double
     * @sharp-overload fn(short $val1, short $val2): short
     * @sharp-overload fn(int32 $val1, int32 $val2): int32
     * @sharp-overload fn(long $val1, long $val2): long
     * @sharp-overload fn(sbyte $val1, sbyte $val2): sbyte
     * @sharp-overload fn(single $val1, single $val2): single
     * @sharp-overload fn(ushort $val1, ushort $val2): ushort
     * @sharp-overload fn(uint $val1, uint $val2): uint
     * @sharp-overload fn(ulong $val1, ulong $val2): ulong
     */
    public static function min(int|float $a, int|float $b): int|float
    {
        if (is_int($a) && is_int($b)) {
            return $a <= $b ? $a : $b;
        }
        if (is_nan((float) $a) || is_nan((float) $b)) {
            return NAN;
        }
        if ($a == $b) {
            return self::isNegativeZero($a) ? $a : $b;
        }

        return $a < $b ? $a : $b;
    }

    /**
     * ArgumentException when min > max, as in .NET; a NaN value stays NaN.
     *
     * @sharp-overload fn(byte $value, byte $min, byte $max): byte
     * @sharp-overload fn(decimal $value, decimal $min, decimal $max): decimal
     * @sharp-overload fn(double $value, double $min, double $max): double
     * @sharp-overload fn(short $value, short $min, short $max): short
     * @sharp-overload fn(int32 $value, int32 $min, int32 $max): int32
     * @sharp-overload fn(long $value, long $min, long $max): long
     * @sharp-overload fn(sbyte $value, sbyte $min, sbyte $max): sbyte
     * @sharp-overload fn(single $value, single $min, single $max): single
     * @sharp-overload fn(ushort $value, ushort $min, ushort $max): ushort
     * @sharp-overload fn(uint $value, uint $min, uint $max): uint
     * @sharp-overload fn(ulong $value, ulong $min, ulong $max): ulong
     */
    public static function clamp(int|float $value, int|float $min, int|float $max): int|float
    {
        if ($min > $max) {
            throw new ArgumentException(sprintf("'%s' cannot be greater than %s.", \SharpPhp\Runtime\Op::str($min), \SharpPhp\Runtime\Op::str($max)));
        }
        if (is_float($value) && is_nan($value)) {
            return NAN;
        }

        return $value < $min ? $min : ($value > $max ? $max : $value);
    }

    private static function isNegativeZero(int|float $x): bool
    {
        return is_float($x) && $x === 0.0 && fdiv(1.0, $x) < 0;
    }

    /** Math.Pow(x, y): IEEE results as in .NET: Pow(-8, 1.0 / 3) is NaN, Pow(0, -1) is ∞, Pow(1, NaN) is 1. */
    public static function pow(float $x, float $y): float
    {
        return fpow($x, $y); // IEEE 754's pow, as .NET's: "**" of a zero and a negative exponent is deprecated in PHP
    }

    /** Math.Sqrt(x): NaN for a negative x, as in .NET (-0.0 stays -0.0). */
    public static function sqrt(float $value): float
    {
        return $value < 0 ? NAN : sqrt($value);
    }

    /**
     * Math.Cbrt(x): the cube root, negative for a negative x (Cbrt(-8) is -2). Computed as x to the power 1/3, so
     * unlike .NET a perfect cube can be a last digit off (Cbrt(64) is 3.9999999999999996), and Cbrt(-0.0) is 0.0.
     */
    public static function cbrt(float $value): float
    {
        if ($value === 0.0 || !is_finite($value)) {
            return $value;
        }
        $x = abs($value);
        $root = $x ** (1 / 3);
        // One Newton step takes the power's rounding error away: Cbrt(64) is 4, not 3.9999999999999996.
        $root -= ($root - $x / ($root * $root)) / 3;

        return $value < 0 ? -$root : $root;
    }

    /**
     * Math.Floor(x): the largest whole number not above x (Floor(-2.5) is -3); NaN and ∞ are unchanged.
     *
     * @sharp-overload fn(decimal $d): decimal
     * @sharp-overload fn(double $d): double
     */
    public static function floor(float $value): float
    {
        return floor($value);
    }

    /**
     * Math.Ceiling(x): the smallest whole number not below x (Ceiling(-2.5) is -2); NaN and ∞ are unchanged.
     *
     * @sharp-overload fn(decimal $d): decimal
     * @sharp-overload fn(double $a): double
     */
    public static function ceiling(float $value): float
    {
        return ceil($value);
    }

    /**
     * Math.Truncate(x): x without its fraction, toward zero (Truncate(-2.7) is -2); NaN and ∞ are unchanged.
     *
     * @sharp-overload fn(decimal $d): decimal
     * @sharp-overload fn(double $d): double
     */
    public static function truncate(float $value): float
    {
        return $value < 0 ? ceil($value) : floor($value);
    }

    /**
     * Banker's rounding by default, like C#: Round(2.5) is 2. Round(x, digits), Round(x, mode),
     * Round(x, digits, mode) with a MidpointRounding (AwayFromZero: Round(2.5) is 3). A double is multiplied by
     * 10^digits, rounded and divided again, as in .NET; a decimal ($decimal) rounds its decimal digits.
     *
     * @sharp-overload fn(decimal $d): decimal
     * @sharp-overload fn(decimal $d, int32 $decimals): decimal
     * @sharp-overload fn(decimal $d, int32 $decimals, MidpointRounding $mode): decimal
     * @sharp-overload fn(decimal $d, MidpointRounding $mode): decimal
     * @sharp-overload fn(double $a): double
     * @sharp-overload fn(double $value, int32 $digits): double
     * @sharp-overload fn(double $value, int32 $digits, MidpointRounding $mode): double
     * @sharp-overload fn(double $value, MidpointRounding $mode): double
     */
    public static function round(float $value, int|MidpointRounding $digitsOrMode = 0, ?MidpointRounding $mode = null, bool $decimal = false): float
    {
        if ($digitsOrMode instanceof MidpointRounding) {
            [$digits, $mode] = [0, $digitsOrMode];
        } else {
            $digits = $digitsOrMode;
        }
        if ($digits < 0 || $digits > 15) {
            throw new ArgumentOutOfRangeException('digits', 'Rounding digits must be between 0 and 15, inclusive.');
        }

        // As .NET: the value times 10^digits, rounded, divided again (2.345 is 2.35, as 234.50000000000003 is 235).
        if ($digits > 0 && abs($value) < 1e16 && !$decimal) {
            $power = 10.0 ** $digits;

            return self::round($value * $power, $mode ?? MidpointRounding::ToEven) / $power;
        }

        return match ($mode ?? MidpointRounding::ToEven) {
            MidpointRounding::ToEven => round($value, $digits, PHP_ROUND_HALF_EVEN),
            MidpointRounding::AwayFromZero => round($value, $digits, PHP_ROUND_HALF_UP),
            MidpointRounding::ToZero => round($value, $digits, \RoundingMode::TowardsZero),
            MidpointRounding::ToNegativeInfinity => round($value, $digits, \RoundingMode::NegativeInfinity),
            MidpointRounding::ToPositiveInfinity => round($value, $digits, \RoundingMode::PositiveInfinity),
        };
    }

    /**
     * Math.Sign(x): -1, 0 or 1 (0 for -0.0); ArithmeticException for NaN, as in .NET.
     *
     * @sharp-overload fn(decimal $value): int32
     * @sharp-overload fn(double $value): int32
     * @sharp-overload fn(short $value): int32
     * @sharp-overload fn(int32 $value): int32
     * @sharp-overload fn(long $value): int32
     * @sharp-overload fn(sbyte $value): int32
     * @sharp-overload fn(single $value): int32
     */
    public static function sign(int|float $value): int
    {
        if (is_float($value) && is_nan($value)) {
            throw new ArithmeticException('Function does not accept floating point Not-a-Number values.');
        }

        return $value <=> 0;
    }

    /** Math.Sin(a): the sine of an angle in radians; NaN for an infinite angle or NaN. */
    public static function sin(float $a): float
    {
        return sin($a);
    }

    /** Math.Cos(a): the cosine of an angle in radians; NaN for an infinite angle or NaN. */
    public static function cos(float $a): float
    {
        return cos($a);
    }

    /** Math.Tan(a): the tangent of an angle in radians; NaN for an infinite angle or NaN. */
    public static function tan(float $a): float
    {
        return tan($a);
    }

    /** Math.Atan2(y, x), y first: the angle in radians, from -π to π, of the point (x, y). */
    public static function atan2(float $y, float $x): float
    {
        return atan2($y, $x);
    }

    /**
     * Math.Log(x): the natural logarithm, -∞ for 0 and NaN for a negative x; Math.Log(x, newBase) in another base
     * (NaN for base 1); a base of 0 or below throws PHP's ValueError (an ArgumentException), where .NET returns NaN.
     */
    public static function log(float $value, ?float $base = null): float
    {
        if ($base === null || is_nan($value)) {
            return log($value);
        }
        if (is_nan($base) || $base === 1.0 || ($value !== 1.0 && ($base === 0.0 || $base === INF))) {
            return NAN;
        }

        return fdiv(log($value), log($base));
    }

    /** Math.Log10(x): the base-10 logarithm (Log10(1000) is 3); -∞ for 0, NaN for a negative x. */
    public static function log10(float $value): float
    {
        return log10($value);
    }

    /** Math.Log2(x): the base-2 logarithm (Log2(8) is 3); -∞ for 0, NaN for a negative x. */
    public static function log2(float $value): float
    {
        return log($value, 2);
    }

    /** Math.Exp(x): e to the power x; ∞ when that is beyond double's range (Exp(710)). */
    public static function exp(float $value): float
    {
        return exp($value);
    }

    /**
     * Math.DivRem(a, b): the quotient and the remainder.
     *
     * @sharp-return object{Quotient: int, Remainder: int}
     */
    public static function divRem(int $left, int $right): ValueTuple
    {
        if ($right === 0) {
            throw new DivideByZeroException();
        }

        return new ValueTuple([intdiv($left, $right), $left % $right]);
    }

    /** Math.Asin(x): the angle in radians. */
    public static function asin(float $d): float
    {
        return asin($d);
    }

    /** Math.Acos(x): the angle in radians. */
    public static function acos(float $d): float
    {
        return acos($d);
    }

    /** Math.Atan(x): the angle in radians. */
    public static function atan(float $d): float
    {
        return atan($d);
    }

    /** Math.Sinh(x): the hyperbolic sine. */
    public static function sinh(float $value): float
    {
        return sinh($value);
    }

    /** Math.Cosh(x): the hyperbolic cosine. */
    public static function cosh(float $value): float
    {
        return cosh($value);
    }

    /** Math.Tanh(x): the hyperbolic tangent. */
    public static function tanh(float $value): float
    {
        return tanh($value);
    }

    /** Math.BigMul(a, b): the product as a long. */
    public static function bigMul(int $a, int $b): int
    {
        return $a * $b;
    }

    /** Math.CopySign(x, y): x with the sign of y. */
    public static function copySign(float $x, float $y): float
    {
        return $y < 0 || ($y === 0.0 && fdiv(1.0, $y) < 0) ? -abs($x) : abs($x);
    }

    /** Math.FusedMultiplyAdd(x, y, z): x * y + z. */
    public static function fusedMultiplyAdd(float $x, float $y, float $z): float
    {
        return $x * $y + $z;
    }

    /** Math.IEEERemainder(x, y): what is left of x after the nearest multiple of y. */
    public static function iEEERemainder(float $x, float $y): float
    {
        return $x - $y * round(fdiv($x, $y), 0, PHP_ROUND_HALF_EVEN);
    }
}
