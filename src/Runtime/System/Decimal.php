<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\NumberFormat;
use SharpPhp\Runtime\NumberReader;
use SharpPhp\Runtime\Op;

/**
 * System.Decimal (C# decimal): an exact decimal number, as in .NET an integer of up to 96 bits with a scale of 0 to 28
 * decimal places. 0.1m + 0.2m is 0.3m, 1.50m keeps its zero, and 1m / 3m has 28 decimals. Immutable.
 *
 * PHP code gets one as an object: (string) $price is "12.50", Decimal::toDouble($price) a float, and
 * new Decimal('12.50') (or of an int or a float) makes one to pass to the program.
 *
 * @sharp-struct
 * @implements IComparable<Decimal>
 * @implements IEquatable<Decimal>
 */
final class Decimal implements \JsonSerializable, \Stringable, IComparable, IEquatable
{
    private const string MAX = '79228162514264337593543950335';

    private const array POWERS = [1, 10, 100, 1000, 10000, 100000, 1000000, 10000000, 100000000, 1000000000, 10000000000, 100000000000, 1000000000000,
        10000000000000, 100000000000000, 1000000000000000, 10000000000000000, 100000000000000000];

    /** @var array<string, self> */
    private static array $literals = [];

    /** The digits of the number without its sign and its decimal point: "1250" of 12.50. */
    private readonly string $digits;

    private readonly bool $negative;

    /** The number of decimal places: 2 of 12.50. */
    public readonly int $Scale;

    /**
     * new Decimal(5), new Decimal(12.5) (a double: 15 significant digits, as in .NET), new Decimal('12.50').
     *
     * @param int|null $scale for the class itself
     * @param bool $negative for the class itself
     * @sharp-overload fn(int $value)
     * @sharp-overload fn(float $value)
     */
    public function __construct(int|float|string $value = 0, ?int $scale = null, bool $negative = false)
    {
        if ($scale !== null) {
            // (Of the class itself: the digits as they are.)
            $this->digits = (string) $value;
            $this->Scale = $scale;
            $this->negative = $negative;

            return;
        }
        if (is_int($value)) {
            $this->digits = ltrim((string) $value, '-');
            $this->Scale = 0;
            $this->negative = $value < 0;

            return;
        }
        if (is_float($value)) {
            if (!is_finite($value) || abs($value) > 7.9228162514264337E+28) {
                throw new OverflowException('Value was either too large or too small for a Decimal.');
            }
            $value = self::plain(sprintf('%.15G', $value));
        }
        $text = $value;
        if (preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $text, $m) !== 1 || $m[2] . ($m[3] ?? '') === '') {
            throw new FormatException("The input string '$text' was not in a correct format.");
        }
        $fraction = $m[3] ?? '';
        $digits = ltrim($m[2] . $fraction, '0');
        [$digits, $scale] = self::fit($digits === '' ? '0' : $digits, strlen($fraction));
        $this->digits = $digits;
        $this->Scale = $scale;
        $this->negative = $m[1] === '-' && $digits !== '0';
    }

    /**
     * A literal: 12.50m.
     *
     * @internal
     */
    public static function lit(string $text): self
    {
        return self::$literals[$text] ??= new self($text);
    }

    /**
     * A value that PHP code passes for a decimal: an int, a float, or the text of a number.
     *
     * @internal
     */
    public static function from(mixed $value): ?self
    {
        return match (true) {
            $value === null, $value instanceof self => $value,
            is_int($value), is_float($value) => new self($value),
            is_string($value) => self::parse($value),
            default => throw new InvalidCastException('Unable to cast object of type \'' . \SharpPhp\Runtime\TypeName::of($value) . '\' to type \'System.Decimal\'.'),
        };
    }

    /** @sharp-property */
    public static function getZero(): self
    {
        return self::lit('0');
    }

    /** @sharp-property */
    public static function getOne(): self
    {
        return self::lit('1');
    }

    /** @sharp-property */
    public static function getMinusOne(): self
    {
        return self::lit('-1');
    }

    /** @sharp-property */
    public static function getMaxValue(): self
    {
        return self::lit(self::MAX);
    }

    /** @sharp-property */
    public static function getMinValue(): self
    {
        return self::lit('-' . self::MAX);
    }

    /**
     * decimal d = 5;
     *
     * @internal
     * @sharp-implicit
     * @sharp-param long $value
     */
    public static function fromInteger(int $value): self
    {
        return new self($value);
    }

    /**
     * decimal d = 5UL: a ulong (0 to long.MaxValue in PHP) converts as well, as in C#.
     *
     * @internal
     * @sharp-implicit
     * @sharp-param ulong $value
     */
    public static function fromUInt64(int $value): self
    {
        return new self($value);
    }

    /**
     * decimal d = 'A';
     *
     * @internal
     * @sharp-implicit
     * @sharp-param char $value
     */
    public static function fromChar(string $value): self
    {
        return new self(mb_ord($value));
    }

    /**
     * (decimal)1.5f: 7 significant digits, as in .NET.
     *
     * @internal
     * @sharp-explicit
     * @sharp-param single $value
     */
    public static function fromSingle(float $value): self
    {
        if (!is_finite($value) || abs($value) > 7.9228162514264337E+28) {
            throw new OverflowException('Value was either too large or too small for a Decimal.');
        }

        return new self(self::plain(sprintf('%.7G', $value)));
    }

    /**
     * (decimal)1.5
     *
     * @internal
     * @sharp-explicit
     * @sharp-param double $value
     */
    public static function fromDouble(float $value): self
    {
        return new self($value);
    }

    /**
     * (double)d
     *
     * @internal
     * @sharp-explicit
     * @sharp-return double
     */
    public static function asDouble(self $value): float
    {
        return self::toDouble($value);
    }

    /**
     * (long)d: without the decimals; OverflowException when it does not fit.
     *
     * @internal
     * @sharp-explicit
     * @sharp-return long
     */
    public static function asInt64(self $value): int
    {
        return $value->integer('long');
    }

    /**
     * @internal
     * @sharp-explicit
     * @sharp-return int32
     */
    public static function asInt32(self $value): int
    {
        return $value->integer('int');
    }

    /**
     * @internal
     * @sharp-explicit
     * @sharp-return short
     */
    public static function asInt16(self $value): int
    {
        return $value->integer('short');
    }

    /**
     * @internal
     * @sharp-explicit
     * @sharp-return byte
     */
    public static function asByte(self $value): int
    {
        return $value->integer('byte');
    }

    /**
     * @internal
     * @sharp-explicit
     * @sharp-return uint
     */
    public static function asUInt32(self $value): int
    {
        return $value->integer('uint');
    }

    /**
     * @internal
     * @sharp-explicit
     * @sharp-return ulong
     */
    public static function asUInt64(self $value): int
    {
        return $value->integer('ulong');
    }

    /**
     * (float)d
     *
     * @internal
     * @sharp-explicit
     * @sharp-return single
     */
    public static function asSingle(self $value): float
    {
        return self::toSingle($value);
    }

    /** decimal.ToDouble(d): the nearest double. */
    public static function toDouble(self $d): float
    {
        return (float) $d->invariantText();
    }

    /** decimal.ToSingle(d) */
    public static function toSingle(self $d): float
    {
        return (float) Op::single(self::toDouble($d));
    }

    /**
     * decimal.ToInt32(d): without the decimals; OverflowException when it does not fit.
     *
     * @sharp-return int32
     */
    public static function toInt32(self $d): int
    {
        return $d->integer('int');
    }

    /** @sharp-return long */
    public static function toInt64(self $d): int
    {
        return $d->integer('long');
    }

    /** @sharp-return short */
    public static function toInt16(self $d): int
    {
        return $d->integer('short');
    }

    /** @sharp-return ushort */
    public static function toUInt16(self $d): int
    {
        return $d->integer('ushort');
    }

    /** @sharp-return byte */
    public static function toByte(self $d): int
    {
        return $d->integer('byte');
    }

    /** @sharp-return sbyte */
    public static function toSByte(self $d): int
    {
        return $d->integer('sbyte');
    }

    /** @sharp-return uint */
    public static function toUInt32(self $d): int
    {
        return $d->integer('uint');
    }

    /** @sharp-return ulong */
    public static function toUInt64(self $d): int
    {
        return $d->integer('ulong');
    }

    /** Whether it is below zero. */
    public static function isNegative(self $d): bool
    {
        return $d->negative;
    }

    /** Whether it is zero or above. */
    public static function isPositive(self $d): bool
    {
        return !$d->negative;
    }

    /** Whether it has no decimals other than zeros: 2.0m. */
    public static function isInteger(self $d): bool
    {
        return trim(self::shift($d->digits, -$d->Scale)[1], '0') === '';
    }

    /** The integer part; OverflowException when the type does not hold it. */
    private function integer(string $type): int
    {
        $text = ($this->negative ? '-' : '') . self::shift($this->digits, -$this->Scale)[0];
        $value = filter_var($text === '-0' ? '0' : $text, FILTER_VALIDATE_INT);
        if ($value === false) {
            throw new OverflowException('Value was either too large or too small for ' . ($type === 'int' ? 'an Int32.' : 'an Int64.'));
        }

        return Op::checked($value, $type);
    }

    /**
     * A JSON number, with every digit of it: "19.90", "1.5e3".
     *
     * @internal
     */
    public static function ofJson(string $number): self
    {
        if (preg_match('/^(-?)(\d+)\.?(\d*)[eE]([+-]?\d+)$/', $number, $m) !== 1) {
            return new self($number);
        }
        $scale = strlen($m[3]) - (int) $m[4];
        $all = str_pad($m[2] . $m[3] . str_repeat('0', max(0, -$scale)), max($scale, 0) + 1, '0', STR_PAD_LEFT);

        return new self($m[1] . ($scale > 0 ? substr($all, 0, -$scale) . '.' . substr($all, -$scale) : $all));
    }

    // ---- arithmetic -------------------------------------------------------

    /**
     * @internal
     * @sharp-operator +
     * @sharp-param decimal $a
     * @sharp-param decimal $b
     */
    public static function opAddition(self|int $a, self|int $b): self
    {
        if (is_int($a)) {
            $a = new self($a);
        }
        if (is_int($b)) {
            $b = new self($b);
        }
        $scale = $a->Scale > $b->Scale ? $a->Scale : $b->Scale;
        // Numbers that PHP's own integers hold: most of them.
        if (strlen($a->digits) + $scale - $a->Scale <= 17 && strlen($b->digits) + $scale - $b->Scale <= 17) {
            $x = (int) $a->digits * self::POWERS[$scale - $a->Scale];
            $y = (int) $b->digits * self::POWERS[$scale - $b->Scale];
            $sum = ($a->negative ? -$x : $x) + ($b->negative ? -$y : $y);

            return new self((string) abs($sum), $scale, $sum < 0);
        }

        return self::make(self::addSigned(self::signed($a, $scale), self::signed($b, $scale)), $scale);
    }

    /**
     * @internal
     * @sharp-operator -
     * @sharp-param decimal $a
     * @sharp-param decimal $b
     */
    public static function opSubtraction(self|int $a, self|int $b): self
    {
        return self::opAddition($a, self::negate(self::of($b)));
    }

    /**
     * @internal
     * @sharp-operator *
     * @sharp-param decimal $a
     * @sharp-param decimal $b
     */
    public static function opMultiply(self|int $a, self|int $b): self
    {
        if (is_int($a)) {
            $a = new self($a);
        }
        if (is_int($b)) {
            $b = new self($b);
        }
        if ($a->digits === '0' || $b->digits === '0') {
            // As .NET: a zero keeps the decimals of two small operands (of 32 bits), and has none otherwise.
            $small = strlen($a->digits) <= 10 && strlen($b->digits) <= 10 && (int) $a->digits <= 0xFFFFFFFF && (int) $b->digits <= 0xFFFFFFFF;

            return $small && $a->Scale + $b->Scale <= 47 ? self::make('0', $a->Scale + $b->Scale) : self::lit('0');
        }

        if (strlen($a->digits) + strlen($b->digits) <= 18 && $a->Scale + $b->Scale <= 28) {
            return new self((string) ((int) $a->digits * (int) $b->digits), $a->Scale + $b->Scale, $a->negative !== $b->negative);
        }

        return self::make(($a->negative !== $b->negative ? '-' : '') . self::imul($a->digits, $b->digits), $a->Scale + $b->Scale);
    }

    /**
     * @internal
     * @sharp-operator /
     * @sharp-param decimal $a
     * @sharp-param decimal $b
     */
    public static function opDivision(self|int $a, self|int $b): self
    {
        [$a, $b] = [self::of($a), self::of($b)];
        if ($b->digits === '0') {
            throw new DivideByZeroException();
        }
        if ($a->digits === '0') {
            return new self('0', max($a->Scale - $b->Scale, 0), false);
        }
        // As .NET: as many digits as a decimal holds (96 bits, 28 decimals), rounded half to even; without the zeros
        // at the end that the scales of the operands do not ask for (6.00m / 2 is 3.00, 1m / 8 is 0.125).
        $preferred = max($a->Scale - $b->Scale, 0);
        $shift = $b->Scale - $a->Scale;
        $power = min(28 + $shift, 30 - strlen($a->digits) + strlen($b->digits));
        for (;; $power--) {
            if ($power < 0 || $power - $shift < 0) {
                throw new OverflowException('Value was either too large or too small for a Decimal.');
            }
            if (strlen($a->digits) <= 18 && strlen($b->digits) <= 9) {
                // Long division by PHP's own integers, 9 digits at a time.
                $divisor = (int) $b->digits;
                $number = (int) $a->digits;
                $quotient = (string) intdiv($number, $divisor);
                $left = $number % $divisor;
                for ($more = $power; $more > 0; $more -= $step) {
                    $step = $more < 9 ? $more : 9;
                    $left *= self::POWERS[$step];
                    $quotient .= str_pad((string) intdiv($left, $divisor), $step, '0', STR_PAD_LEFT);
                    $left %= $divisor;
                }
                $quotient = ltrim($quotient, '0');
                [$quotient, $rest] = [$quotient === '' ? '0' : $quotient, (string) $left];
            } else {
                [$quotient, $rest] = self::idivmod($power === 0 ? $a->digits : $a->digits . str_repeat('0', $power), $b->digits);
            }
            if (strlen($quotient) < 29 || self::icmp($quotient, self::MAX) <= 0) {
                break;
            }
        }
        $scale = $power - $shift;
        if ($rest !== '0') {
            $half = self::icmp(self::imul($rest, '2'), $b->digits);
            if ($half > 0 || ($half === 0 && (int) $quotient[-1] % 2 === 1)) {
                $up = self::iadd($quotient, '1');
                $quotient = strlen($up) < 29 || self::icmp($up, self::MAX) <= 0 ? $up : $quotient;
            }
        }
        if ($scale > $preferred && $quotient[-1] === '0') {
            $zeros = min(strlen($quotient) - strlen(rtrim($quotient, '0')), $scale - $preferred);
            $quotient = substr($quotient, 0, -$zeros);
            $scale -= $zeros;
        }

        return new self($quotient === '' ? '0' : $quotient, $scale, $a->negative !== $b->negative && $quotient !== '0');
    }

    /**
     * @internal
     * @sharp-operator %
     * @sharp-param decimal $a
     * @sharp-param decimal $b
     */
    public static function opModulus(self|int $a, self|int $b): self
    {
        [$a, $b] = [self::of($a), self::of($b)];
        if ($b->digits === '0') {
            throw new DivideByZeroException();
        }
        $scale = max($a->Scale, $b->Scale);
        if (self::icmp(self::imul($a->digits, self::power($scale - $a->Scale)), self::imul($b->digits, self::power($scale - $b->Scale))) < 0) {
            return $a; // the smaller one, as it is
        }
        [, $rest] = self::idivmod(self::imul($a->digits, self::power($scale - $a->Scale)), self::imul($b->digits, self::power($scale - $b->Scale)));

        return self::make(($a->negative ? '-' : '') . $rest, $scale);
    }

    /**
     * @internal
     * @sharp-operator -
     * @sharp-param decimal $value
     */
    public static function opUnaryNegation(self $value): self
    {
        return self::negate($value);
    }

    /**
     * decimal.Compare(a, b): negative, zero or positive; also what a < b and a == b compile to.
     *
     * @sharp-operator compare
     * @sharp-param decimal $d1
     * @sharp-param decimal $d2
     */
    public static function compare(self|int $d1, self|int $d2): int
    {
        $a = is_int($d1) ? new self($d1) : $d1;
        $b = is_int($d2) ? new self($d2) : $d2;
        if ($a->negative !== $b->negative) {
            return $a->negative ? -1 : 1;
        }
        [$x, $y] = [$a->digits, $b->digits];
        if ($a->Scale === $b->Scale) {
            $order = strlen($x) <=> strlen($y) ?: strcmp($x, $y) <=> 0;
        } elseif ($x === '0' || $y === '0') {
            $order = ($x !== '0') <=> ($y !== '0');
        } else {
            // By where the first digits are, then digit by digit.
            $order = strlen($x) - $a->Scale <=> strlen($y) - $b->Scale;
            if ($order === 0) {
                $length = max(strlen($x), strlen($y));
                $order = strcmp(str_pad($x, $length, '0'), str_pad($y, $length, '0')) <=> 0;
            }
        }

        return $a->negative ? -$order : $order;
    }

    /** a + b */
    public static function add(self $d1, self $d2): self
    {
        return self::opAddition($d1, $d2);
    }

    /** a - b */
    public static function subtract(self $d1, self $d2): self
    {
        return self::opSubtraction($d1, $d2);
    }

    /** a * b */
    public static function multiply(self $d1, self $d2): self
    {
        return self::opMultiply($d1, $d2);
    }

    /** a / b */
    public static function divide(self $d1, self $d2): self
    {
        return self::opDivision($d1, $d2);
    }

    /** a % b */
    public static function remainder(self $d1, self $d2): self
    {
        return self::opModulus($d1, $d2);
    }

    /** -d */
    public static function negate(self $d): self
    {
        return $d->digits === '0' ? $d : self::make(($d->negative ? '' : '-') . $d->digits, $d->Scale);
    }

    /** Without the sign. */
    public static function abs(self $d): self
    {
        return $d->negative ? self::negate($d) : $d;
    }

    /** -1, 0 or 1. */
    public static function sign(self $d): int
    {
        return $d->digits === '0' ? 0 : ($d->negative ? -1 : 1);
    }

    /** The larger. */
    public static function max(self $d1, self $d2): self
    {
        return self::compare($d1, $d2) >= 0 ? $d1 : $d2;
    }

    /** The smaller. */
    public static function min(self $d1, self $d2): self
    {
        return self::compare($d1, $d2) <= 0 ? $d1 : $d2;
    }

    /** The value, or the bound it is beyond. */
    public static function clamp(self $value, self $min, self $max): self
    {
        return self::max($min, self::min($max, $value));
    }

    /**
     * decimal.Round(d), Round(d, decimals), Round(d, mode), Round(d, decimals, mode): half to even unless the mode says
     * otherwise.
     */
    public static function round(self $d, int|MidpointRounding $decimals = 0, ?MidpointRounding $mode = null): self
    {
        if ($decimals instanceof MidpointRounding) {
            [$decimals, $mode] = [0, $decimals];
        }
        if ($decimals < 0 || $decimals > 28) {
            throw new ArgumentOutOfRangeException('decimals', 'Decimal can only round to between 0 and 28 digits of precision.');
        }

        return $d->Scale <= $decimals ? $d : self::make(($d->negative ? '-' : '') . self::drop($d->digits, $d->Scale - $decimals, $mode ?? MidpointRounding::ToEven, $d->negative), $decimals);
    }

    /** The integer below. */
    public static function floor(self $d): self
    {
        return self::round($d, 0, MidpointRounding::ToNegativeInfinity);
    }

    /** The integer above. */
    public static function ceiling(self $d): self
    {
        return self::round($d, 0, MidpointRounding::ToPositiveInfinity);
    }

    /** Without the decimals. */
    public static function truncate(self $d): self
    {
        return self::round($d, 0, MidpointRounding::ToZero);
    }

    // ---- text ----------------------------------------------------------------

    /** decimal.Parse("1,234.50"): white space around, a sign, group separators; no exponent. */
    public static function parse(string $s, mixed $style = null): self
    {
        $value = NumberReader::read($s, 'decimal', $style instanceof Globalization\NumberStyles ? $style : null);

        return $value instanceof self ? $value : throw new FormatException("The input string '$s' was not in a correct format.");
    }

    /** @param-out Decimal $result */
    public static function tryParse(?string $s, ?Decimal &$result, mixed $style = null): bool
    {
        try {
            $value = $s === null ? null : NumberReader::read($s, 'decimal', $style instanceof Globalization\NumberStyles ? $style : null);
        } catch (OverflowException) {
            $value = null;
        }
        $result = $value instanceof self ? $value : self::lit('0');

        return $value instanceof self;
    }

    /**
     * @internal the compiler calls it for Parse with NumberStyles or a culture
     */
    public static function parseStyle(string $s, ?Globalization\NumberStyles $style = null): self
    {
        return self::parse($s, $style);
    }

    /**
     * @internal
     * @param-out Decimal $result
     */
    public static function tryParseStyle(?string $s, ?Decimal &$result, ?Globalization\NumberStyles $style = null): bool
    {
        return self::tryParse($s, $result, $style);
    }

    /** "12.50": every digit it has; with a format, as .NET's formats write a decimal ("N2", "C", "0.00"). */
    public function toString(?string $format = null, mixed $provider = null): string
    {
        if ($provider instanceof IFormatProvider) {
            return Globalization\CultureInfo::using($provider, fn(): string => $this->toString($format));
        }
        if ($format === null || $format === '' || $format === 'G' || $format === 'g') {
            $text = $this->invariantText();
            $info = Globalization\CultureInfo::otherNumbers();

            return $info === null ? $text : strtr($text, ['.' => $info->NumberDecimalSeparator, '-' => $info->NegativeSign]);
        }
        $digits = rtrim($this->digits, '0');

        return NumberFormat::exact($digits, $digits === '' ? 0 : strlen($this->digits) - $this->Scale, $this->negative, $format);
    }

    /**
     * "12.50", whatever the culture.
     *
     * @internal
     */
    public function invariantText(): string
    {
        [$int, $fraction] = self::shift($this->digits, -$this->Scale);

        return ($this->negative ? '-' : '') . $int . ($this->Scale > 0 ? '.' . $fraction : '');
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /** As a number in JSON, for PHP's json_encode: a float (System.Text.Json writes every digit). */
    public function jsonSerialize(): float|int
    {
        return $this->Scale === 0 && strlen($this->digits) <= 18 ? (int) $this->invariantText() : self::toDouble($this);
    }

    /** -1, 0 or 1; 1 for null. */
    public function compareTo(mixed $value): int
    {
        return match (true) {
            $value === null => 1,
            $value instanceof self, is_int($value) => self::compare($this, $value) <=> 0,
            default => throw new ArgumentException('Object must be of type Decimal.'),
        };
    }

    /** Whether the other is the same number: 1.0m equals 1.00m. */
    public function equals(mixed $value): bool
    {
        return $value instanceof self && self::compare($this, $value) === 0;
    }

    /** A hash code: the same one for 1.0m and 1.00m. */
    public function getHashCode(): int
    {
        [$int, $fraction] = self::shift($this->digits, -$this->Scale);

        return Op::hashCode(($this->negative ? '-' : '') . $int . '.' . rtrim($fraction, '0'));
    }

    /**
     * Numbers that order as the decimals do, for PHP to sort them by; null when PHP's integers do not hold them all.
     *
     * @internal
     * @param array<int, mixed> $values
     * @return array<int, int>|null
     */
    public static function sortKeys(array $values): ?array
    {
        $scale = 0;
        foreach ($values as $value) {
            if (!$value instanceof self) {
                return null;
            }
            $scale = $value->Scale > $scale ? $value->Scale : $scale;
        }
        $keys = [];
        foreach ($values as $i => $value) {
            if (strlen($value->digits) + $scale - $value->Scale > 18) {
                return null;
            }
            $key = (int) $value->digits * self::POWERS[$scale - $value->Scale];
            $keys[$i] = $value->negative ? -$key : $key;
        }

        return $keys;
    }

    // ---- internals --------------------------------------------------------------

    private static function of(self|int $value): self
    {
        return $value instanceof self ? $value : new self($value);
    }

    /** A decimal of signed digits and a scale, cut to what a decimal holds. */
    private static function make(string $signed, int $scale): self
    {
        $negative = $signed[0] === '-';
        $digits = $negative ? substr($signed, 1) : $signed;
        if ($digits[0] === '0' && $digits !== '0') {
            $digits = ltrim($digits, '0');
            $digits = $digits === '' ? '0' : $digits;
        }
        if ($scale > 28 || strlen($digits) > 28) {
            [$digits, $scale] = self::fit($digits, $scale);
        }

        return new self($digits, $scale, $negative && $digits !== '0');
    }

    /**
     * The digits and the scale as a decimal can hold them: 96 bits and 28 decimals; what is beyond is rounded off
     * (half to even), and OverflowException when the integer part itself is too large.
     *
     * @return array{0: string, 1: int}
     */
    private static function fit(string $digits, int $scale): array
    {
        // Rounded once, from the exact digits: as few of them go as make it fit.
        $exact = $digits;
        for ($excess = max($scale - 28, 0); $excess <= $scale; $excess++) {
            $digits = $excess === 0 ? $exact : self::drop($exact, $excess, MidpointRounding::ToEven, false);
            if (self::icmp($digits, self::MAX) <= 0) {
                $scale -= $excess;
                break;
            }
        }
        if (self::icmp($digits, self::MAX) > 0) {
            throw new OverflowException('Value was either too large or too small for a Decimal.');
        }

        return [$digits, $scale];
    }

    /** The digits without their last $count, rounded as the mode says. */
    private static function drop(string $digits, int $count, MidpointRounding $mode, bool $negative): string
    {
        $kept = strlen($digits) > $count ? substr($digits, 0, -$count) : '0';
        $dropped = str_pad(strlen($digits) > $count ? substr($digits, -$count) : $digits, $count, '0', STR_PAD_LEFT);
        if (trim($dropped, '0') === '') {
            return $kept;
        }
        $half = strcmp($dropped, '5' . str_repeat('0', $count - 1));
        $up = match ($mode) {
            MidpointRounding::ToEven => $half > 0 || ($half === 0 && (int) substr($kept, -1) % 2 === 1),
            MidpointRounding::AwayFromZero => $half >= 0,
            MidpointRounding::ToZero => false,
            MidpointRounding::ToNegativeInfinity => $negative,
            MidpointRounding::ToPositiveInfinity => !$negative,
        };

        return $up ? self::iadd($kept, '1') : $kept;
    }

    /** The digits of a value at a scale, with its sign. */
    private static function signed(self $value, int $scale): string
    {
        return ($value->negative ? '-' : '') . self::imul($value->digits, self::power($scale - $value->Scale));
    }

    private static function addSigned(string $x, string $y): string
    {
        [$nx, $ny] = [str_starts_with($x, '-'), str_starts_with($y, '-')];
        [$ax, $ay] = [ltrim($x, '-'), ltrim($y, '-')];
        if ($nx === $ny) {
            return ($nx ? '-' : '') . self::iadd($ax, $ay);
        }
        $order = self::icmp($ax, $ay);

        return $order === 0 ? '0' : ($order > 0 ? ($nx ? '-' : '') . self::isub($ax, $ay) : ($ny ? '-' : '') . self::isub($ay, $ax));
    }

    private static function power(int $exponent): string
    {
        return '1' . str_repeat('0', max(0, $exponent));
    }

    /**
     * The digits with the decimal point moved: [the integer part, the decimals].
     *
     * @return array{0: string, 1: string}
     */
    private static function shift(string $digits, int $by): array
    {
        $scale = -$by;
        if ($scale <= 0) {
            return [$digits, ''];
        }
        $padded = str_pad($digits, $scale + 1, '0', STR_PAD_LEFT);

        return [substr($padded, 0, -$scale), substr($padded, -$scale)];
    }

    /** "1.5E+3" and such as plain digits. */
    private static function plain(string $text): string
    {
        if (preg_match('/^(-?)(\d+)\.?(\d*)E([+-]\d+)$/', $text, $m) !== 1) {
            return $text;
        }
        $fraction = $m[3];
        $exponent = (int) $m[4] - strlen($fraction);
        $digits = $m[2] . $fraction;

        return $m[1] . ($exponent >= 0 ? $digits . str_repeat('0', $exponent) : implode('.', self::shift($digits, $exponent)));
    }

    // Integers as digits: PHP's own while they fit 18 digits, bcmath or BigInteger beyond.

    private static function iadd(string $a, string $b): string
    {
        if (strlen($a) < 18 && strlen($b) < 18) {
            return (string) ((int) $a + (int) $b);
        }

        assert(is_numeric($a) && is_numeric($b));

        return function_exists('bcadd') ? bcadd($a, $b, 0) : Numerics\BigInteger::add(new Numerics\BigInteger($a), new Numerics\BigInteger($b))->toString();
    }

    /** $a - $b of $a >= $b */
    private static function isub(string $a, string $b): string
    {
        if (strlen($a) <= 18 && strlen($b) <= 18) {
            return (string) ((int) $a - (int) $b);
        }

        assert(is_numeric($a) && is_numeric($b));

        return function_exists('bcsub') ? bcsub($a, $b, 0) : Numerics\BigInteger::subtract(new Numerics\BigInteger($a), new Numerics\BigInteger($b))->toString();
    }

    private static function imul(string $a, string $b): string
    {
        if ($b === '1') {
            return $a;
        }
        if (strlen($a) + strlen($b) <= 18) {
            return (string) ((int) $a * (int) $b);
        }

        assert(is_numeric($a) && is_numeric($b));

        return function_exists('bcmul') ? bcmul($a, $b, 0) : Numerics\BigInteger::multiply(new Numerics\BigInteger($a), new Numerics\BigInteger($b))->toString();
    }

    /** @return array{0: string, 1: string} the quotient and the rest */
    private static function idivmod(string $a, string $b): array
    {
        if (strlen($a) <= 18 && strlen($b) <= 18) {
            return [(string) intdiv((int) $a, (int) $b), (string) ((int) $a % (int) $b)];
        }
        assert(is_numeric($a) && is_numeric($b));
        if (function_exists('bcdiv')) {
            return [bcdiv($a, $b, 0), bcmod($a, $b, 0)];
        }
        [$x, $y] = [new Numerics\BigInteger($a), new Numerics\BigInteger($b)];

        return [Numerics\BigInteger::divide($x, $y)->toString(), Numerics\BigInteger::remainder($x, $y)->toString()];
    }

    private static function icmp(string $a, string $b): int
    {
        return strlen($a) <=> strlen($b) ?: strcmp($a, $b) <=> 0;
    }
}
