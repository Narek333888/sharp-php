<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Numerics;

use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\DivideByZeroException;
use SharpPhp\Runtime\System\FormatException;
use SharpPhp\Runtime\System\OverflowException;

/**
 * System.Numerics.BigInteger: an integer of any size. Immutable; a + b, a * b, a / b, a % b, -a and the comparisons
 * work, also with an int or a long on one side.
 *
 * The digits are kept in limbs of 9 decimal digits, the least significant first.
 *
 * @sharp-struct
 * @implements \SharpPhp\Runtime\System\IComparable<BigInteger>
 * @implements \SharpPhp\Runtime\System\IEquatable<BigInteger>
 */
final class BigInteger implements \JsonSerializable, \Stringable, \SharpPhp\Runtime\System\IComparable, \SharpPhp\Runtime\System\IEquatable
{
    private const int BASE = 1_000_000_000;

    /** @var list<int> */
    private array $limbs;

    private bool $negative;

    public int $Sign {
        get => $this->isZeroValue() ? 0 : ($this->negative ? -1 : 1);
    }

    public bool $IsZero {
        get => $this->isZeroValue();
    }

    public bool $IsOne {
        get => !$this->negative && $this->limbs === [1];
    }

    public bool $IsEven {
        get => ($this->limbs[0] ?? 0) % 2 === 0;
    }

    public bool $IsPowerOfTwo {
        get => !$this->negative && !$this->isZeroValue() && self::isPowerOfTwo($this);
    }

    /** (a long), (a double, its integer part), (a decimal) */
    public function __construct(int|float|string $value = 0)
    {
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new OverflowException('Value was either too large or too small for a BigInteger.');
            }
            $value = number_format($value < 0 ? ceil($value) : floor($value), 0, '', '');
        }
        $text = (string) $value;
        $this->negative = str_starts_with($text, '-');
        $digits = ltrim(ltrim($text, '-+'), '0');
        $this->limbs = [];
        for ($end = strlen($digits); $end > 0; $end -= 9) {
            $this->limbs[] = (int) substr($digits, max(0, $end - 9), min(9, $end));
        }
        $this->normalize();
    }

    /** @sharp-property */
    public static function getZero(): self
    {
        return new self(0);
    }

    /** @sharp-property */
    public static function getOne(): self
    {
        return new self(1);
    }

    /** @sharp-property */
    public static function getMinusOne(): self
    {
        return new self(-1);
    }

    /**
     * BigInteger x = 5;
     *
     * @internal
     * @sharp-implicit
     */
    public static function fromInteger(int $value): self
    {
        return new self($value);
    }

    /**
     * (long)big: OverflowException when it does not fit.
     *
     * @internal
     * @sharp-explicit
     */
    public static function toInteger(self $value): int
    {
        $result = filter_var($value->toString(), FILTER_VALIDATE_INT);

        return $result !== false ? $result : throw new OverflowException('Value was either too large or too small for an Int64.');
    }

    /**
     * (double)big
     *
     * @internal
     * @sharp-explicit
     */
    public static function toDouble(self $value): float
    {
        return (float) $value->toString();
    }

    /**
     * (BigInteger)2.5
     *
     * @internal
     * @sharp-explicit
     */
    public static function fromDouble(float $value): self
    {
        return new self($value);
    }

    /** BigInteger.Parse("123456789012345678901234567890") */
    public static function parse(string $value, mixed $style = null, mixed $provider = null): self
    {
        $text = trim($value);
        if (preg_match('/^[+-]?\d+$/', $text) !== 1) {
            throw new FormatException("The value could not be parsed.");
        }

        return new self($text);
    }

    /** @param-out BigInteger $result */
    public static function tryParse(?string $value, ?BigInteger &$result): bool
    {
        $text = trim((string) $value);
        $ok = preg_match('/^[+-]?\d+$/', $text) === 1;
        $result = new self($ok ? $text : 0);

        return $ok;
    }

    /** a + b */
    public static function add(self|int $left, self|int $right): self
    {
        $a = self::of($left);
        $b = self::of($right);
        if ($a->negative === $b->negative) {
            return self::make(self::addLimbs($a->limbs, $b->limbs), $a->negative);
        }
        $order = self::compareLimbs($a->limbs, $b->limbs);
        if ($order === 0) {
            return new self(0);
        }

        return $order > 0 ? self::make(self::subtractLimbs($a->limbs, $b->limbs), $a->negative) : self::make(self::subtractLimbs($b->limbs, $a->limbs), $b->negative);
    }

    /** a - b */
    public static function subtract(self|int $left, self|int $right): self
    {
        return self::add($left, self::negate(self::of($right)));
    }

    /** a * b */
    public static function multiply(self|int $left, self|int $right): self
    {
        $a = self::of($left);
        $b = self::of($right);
        $result = array_fill(0, count($a->limbs) + count($b->limbs), 0);
        foreach ($a->limbs as $i => $x) {
            $carry = 0;
            foreach ($b->limbs as $j => $y) {
                $sum = $result[$i + $j] + $x * $y + $carry;
                $carry = intdiv($sum, self::BASE);
                $result[$i + $j] = $sum % self::BASE;
            }
            for ($k = $i + count($b->limbs); $carry > 0; $k++) {
                $sum = $result[$k] + $carry;
                $carry = intdiv($sum, self::BASE);
                $result[$k] = $sum % self::BASE;
            }
        }

        return self::make(array_values($result), $a->negative !== $b->negative);
    }

    /** a / b, toward zero. */
    public static function divide(self|int $dividend, self|int $divisor): self
    {
        $pair = self::divRem($dividend, $divisor)->items[0];

        return $pair instanceof self ? $pair : new self(0);
    }

    /** a % b, with the sign of a. */
    public static function remainder(self|int $dividend, self|int $divisor): self
    {
        $pair = self::divRem($dividend, $divisor)->items[1];

        return $pair instanceof self ? $pair : new self(0);
    }

    /**
     * The quotient and the remainder.
     *
     * @sharp-return object{Quotient: BigInteger, Remainder: BigInteger}
     */
    public static function divRem(self|int $dividend, self|int $divisor): \SharpPhp\Runtime\System\ValueTuple
    {
        $a = self::of($dividend);
        $b = self::of($divisor);
        if ($b->isZeroValue()) {
            throw new DivideByZeroException();
        }
        if (self::compareLimbs($a->limbs, $b->limbs) < 0) {
            return self::pair(new self(0), $a);
        }
        // Long division, one decimal digit of the quotient at a time over the limbs.
        $quotient = '';
        $rest = new self(0);
        $divisorAbs = self::make($b->limbs, false);
        foreach (str_split(ltrim(self::make($a->limbs, false)->toString(), '-')) as $digit) {
            $rest = self::add(self::multiply($rest, 10), (int) $digit);
            $count = 0;
            while (self::compareLimbs($rest->limbs, $divisorAbs->limbs) >= 0) {
                $rest = self::subtract($rest, $divisorAbs);
                $count++;
            }
            $quotient .= $count;
        }

        return self::pair(self::make((new self($quotient))->limbs, $a->negative !== $b->negative), self::make($rest->limbs, $a->negative));
    }

    /** -a */
    public static function negate(self $value): self
    {
        return self::make($value->limbs, !$value->negative);
    }

    /** Without the sign. */
    public static function abs(self $value): self
    {
        return self::make($value->limbs, false);
    }

    /** value ** exponent */
    public static function pow(self|int $value, int $exponent): self
    {
        if ($exponent < 0) {
            throw new ArgumentOutOfRangeException('exponent');
        }
        $result = new self(1);
        $base = self::of($value);
        for (; $exponent > 0; $exponent >>= 1) {
            if ($exponent & 1) {
                $result = self::multiply($result, $base);
            }
            if ($exponent > 1) {
                $base = self::multiply($base, $base);
            }
        }

        return $result;
    }

    /** value ** exponent % modulus */
    public static function modPow(self|int $value, self|int $exponent, self|int $modulus): self
    {
        $result = new self(1);
        $base = self::remainder($value, $modulus);
        $e = self::of($exponent);
        while (!$e->isZeroValue()) {
            if (!$e->IsEven) {
                $result = self::remainder(self::multiply($result, $base), $modulus);
            }
            $e = self::divide($e, 2);
            $base = self::remainder(self::multiply($base, $base), $modulus);
        }

        return $result;
    }

    /** The largest number that divides both. */
    public static function greatestCommonDivisor(self|int $left, self|int $right): self
    {
        $a = self::abs(self::of($left));
        $b = self::abs(self::of($right));
        while (!$b->isZeroValue()) {
            [$a, $b] = [$b, self::remainder($a, $b)];
        }

        return $a;
    }

    /** The larger. */
    public static function max(self $left, self $right): self
    {
        return self::compare($left, $right) >= 0 ? $left : $right;
    }

    /** The smaller. */
    public static function min(self $left, self $right): self
    {
        return self::compare($left, $right) <= 0 ? $left : $right;
    }

    /** The base 10 logarithm. */
    public static function log10(self $value): float
    {
        $text = $value->toString();

        return log10((float) ('0.' . substr($text, 0, 17))) + strlen($text);
    }

    /** The natural logarithm. */
    public static function log(self $value, ?float $baseValue = null): float
    {
        $ln = self::log10($value) * M_LN10;

        return $baseValue === null ? $ln : $ln / log($baseValue);
    }

    /**
     * @internal
     * @sharp-operator compare
     */
    public static function compare(self|int $left, self|int $right): int
    {
        $a = self::of($left);
        $b = self::of($right);
        if ($a->negative !== $b->negative) {
            return $a->negative ? -1 : 1;
        }
        $order = self::compareLimbs($a->limbs, $b->limbs);

        return $a->negative ? -$order : $order;
    }

    /**
     * @internal
     * @sharp-operator +
     */
    public static function opAddition(self|int $left, self|int $right): self
    {
        return self::add($left, $right);
    }

    /**
     * @internal
     * @sharp-operator -
     */
    public static function opSubtraction(self|int $left, self|int $right): self
    {
        return self::subtract($left, $right);
    }

    /**
     * @internal
     * @sharp-operator *
     */
    public static function opMultiply(self|int $left, self|int $right): self
    {
        return self::multiply($left, $right);
    }

    /**
     * @internal
     * @sharp-operator /
     */
    public static function opDivision(self|int $left, self|int $right): self
    {
        return self::divide($left, $right);
    }

    /**
     * @internal
     * @sharp-operator %
     */
    public static function opModulus(self|int $left, self|int $right): self
    {
        return self::remainder($left, $right);
    }

    /**
     * @internal
     * @sharp-operator -
     */
    public static function opUnaryNegation(self $value): self
    {
        return self::negate($value);
    }

    /** -1, 0 or 1. */
    public function compareTo(mixed $other): int
    {
        return $other === null ? 1 : self::compare($this, $other instanceof self ? $other : self::of(is_int($other) ? $other : 0));
    }

    /** Whether the other is the same number. */
    public function equals(mixed $obj): bool
    {
        return ($obj instanceof self || is_int($obj)) && self::compare($this, $obj) === 0;
    }

    /** A hash code: equal numbers have equal ones. */
    public function getHashCode(): int
    {
        return \SharpPhp\Runtime\Op::hashCode($this->toString());
    }

    /** "-123", or in a format: "N0", "X". */
    public function toString(?string $format = null, mixed $provider = null): string
    {
        $text = ($this->negative ? '-' : '') . ($this->limbs === [] ? '0' : (string) $this->limbs[count($this->limbs) - 1] . implode('', array_map(static fn(int $l): string => sprintf('%09d', $l), array_reverse(array_slice($this->limbs, 0, -1)))));
        if ($format === null || $format === '' || strtoupper($format) === 'D' || strtoupper($format) === 'R' || strtoupper($format) === 'G') {
            return $text;
        }
        $fits = filter_var($text, FILTER_VALIDATE_INT);

        return $fits !== false ? \SharpPhp\Runtime\Op::format($fits, $format) : $text;
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    public function jsonSerialize(): int|string
    {
        $fits = filter_var($this->toString(), FILTER_VALIDATE_INT);

        return $fits !== false ? $fits : $this->toString();
    }

    private static function of(self|int $value): self
    {
        return $value instanceof self ? $value : new self($value);
    }

    /** @param list<int> $limbs */
    private static function make(array $limbs, bool $negative): self
    {
        $value = new self(0);
        $value->limbs = $limbs;
        $value->negative = $negative;
        $value->normalize();

        return $value;
    }

    private static function pair(self $quotient, self $remainder): \SharpPhp\Runtime\System\ValueTuple
    {
        return new \SharpPhp\Runtime\System\ValueTuple([$quotient, $remainder]);
    }

    private function normalize(): void
    {
        while ($this->limbs !== [] && $this->limbs[count($this->limbs) - 1] === 0) {
            array_pop($this->limbs);
        }
        if ($this->limbs === []) {
            $this->negative = false;
        }
    }

    private function isZeroValue(): bool
    {
        return $this->limbs === [];
    }

    private static function isPowerOfTwo(self $value): bool
    {
        for ($v = $value; !$v->IsOne; $v = self::divide($v, 2)) {
            if (!$v->IsEven) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     */
    private static function compareLimbs(array $a, array $b): int
    {
        if (count($a) !== count($b)) {
            return count($a) <=> count($b);
        }
        for ($i = count($a) - 1; $i >= 0; $i--) {
            if ($a[$i] !== $b[$i]) {
                return $a[$i] <=> $b[$i];
            }
        }

        return 0;
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     * @return list<int>
     */
    private static function addLimbs(array $a, array $b): array
    {
        $result = [];
        $carry = 0;
        for ($i = 0, $n = max(count($a), count($b)); $i < $n || $carry > 0; $i++) {
            $sum = ($a[$i] ?? 0) + ($b[$i] ?? 0) + $carry;
            $result[] = $sum % self::BASE;
            $carry = intdiv($sum, self::BASE);
        }

        return $result;
    }

    /**
     * $a - $b of |a| >= |b|
     *
     * @param list<int> $a
     * @param list<int> $b
     * @return list<int>
     */
    private static function subtractLimbs(array $a, array $b): array
    {
        $result = [];
        $borrow = 0;
        foreach ($a as $i => $x) {
            $diff = $x - ($b[$i] ?? 0) - $borrow;
            $borrow = $diff < 0 ? 1 : 0;
            $result[] = $diff + $borrow * self::BASE;
        }

        return $result;
    }
}
