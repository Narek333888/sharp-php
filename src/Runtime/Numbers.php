<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

use SharpPhp\Runtime\System\DivideByZeroException;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\System\OverflowException;

/**
 * The static members of a number type that generic code knows as T (T.Zero, T.Parse(text)), and the operators of T.
 *
 * @internal
 * @template T
 */
final class Numbers
{
    private const array RANGES = [
        'byte' => [0, 255], 'sbyte' => [-128, 127], 'short' => [-32768, 32767], 'ushort' => [0, 65535],
        'int' => [-2147483648, 2147483647], 'uint' => [0, 4294967295], 'long' => [PHP_INT_MIN, PHP_INT_MAX], 'ulong' => [0, PHP_INT_MAX],
    ];

    /** @var array<string, self<mixed>> */
    private static array $types = [];

    /** @sharp-var T */
    public int|float|System\Decimal $Zero {
        get => $this->of(0);
    }

    /** @sharp-var T */
    public int|float|System\Decimal $One {
        get => $this->of(1);
    }

    /** @sharp-var T */
    public int|float|System\Decimal $NegativeOne {
        get => $this->of(-1);
    }

    /** @sharp-var T */
    public int|float|System\Decimal $AdditiveIdentity {
        get => $this->of(0);
    }

    /** @sharp-var T */
    public int|float|System\Decimal $MultiplicativeIdentity {
        get => $this->of(1);
    }

    /** @sharp-var T */
    public int|float|System\Decimal $MaxValue {
        get => match ($this->type) {
            'double' => PHP_FLOAT_MAX,
            'float' => 3.4028234663852886e38,
            'decimal' => System\Decimal::getMaxValue(),
            default => $this->range()[1],
        };
    }

    /** @sharp-var T */
    public int|float|System\Decimal $MinValue {
        get => match ($this->type) {
            'double' => -PHP_FLOAT_MAX,
            'float' => -3.4028234663852886e38,
            'decimal' => System\Decimal::getMinValue(),
            default => $this->range()[0],
        };
    }

    /** @sharp-var T */
    public float $Pi {
        get => M_PI;
    }

    /** @sharp-var T */
    public float $E {
        get => M_E;
    }

    /** @sharp-var T */
    public float $NaN {
        get => NAN;
    }

    /** @sharp-var T */
    public float $PositiveInfinity {
        get => INF;
    }

    /** @sharp-var T */
    public float $NegativeInfinity {
        get => -INF;
    }

    private readonly string $type;

    private function __construct(string $type)
    {
        $this->type = ltrim($type, '\\') === System\Decimal::class ? 'decimal' : $type;
    }

    /** @return self<mixed> */
    public static function type(?string $type): self
    {
        $type ??= 'double';

        return self::$types[$type] ??= new self($type);
    }

    /** a + b of a T. */
    public static function operate(string $operator, mixed $a, mixed $b): mixed
    {
        if (is_object($a) || is_object($b)) {
            return Op::callOperator($operator, $a, $b);
        }
        if (is_string($a) || is_string($b)) {
            [$a, $b] = [is_string($a) ? mb_ord($a) : $a, is_string($b) ? mb_ord($b) : $b];
        }
        if (is_int($a) && is_int($b)) {
            return match ($operator) {
                '+' => $a + $b,
                '-' => $a - $b,
                '*' => $a * $b,
                '/' => $b === 0 ? throw new DivideByZeroException() : intdiv($a, $b),
                '%' => $b === 0 ? throw new DivideByZeroException() : $a % $b,
                '&' => $a & $b,
                '|' => $a | $b,
                '^' => $a ^ $b,
                '<<' => $a << ($b & 63),
                '>>', '>>>' => $a >> ($b & 63),
                default => self::compare($operator, $a, $b),
            };
        }
        $x = is_numeric($a) ? (float) $a : 0.0;
        $y = is_numeric($b) ? (float) $b : 0.0;

        return match ($operator) {
            '+' => $x + $y,
            '-' => $x - $y,
            '*' => $x * $y,
            '/' => fdiv($x, $y),
            '%' => fmod($x, $y),
            default => self::compare($operator, $x, $y),
        };
    }

    private static function compare(string $operator, int|float $a, int|float $b): bool
    {
        return match ($operator) {
            '<' => $a < $b,
            '>' => $a > $b,
            '<=' => $a <= $b,
            '>=' => $a >= $b,
            '==' => $a == $b,
            '!=' => $a != $b,
            default => throw new NotSupportedException(),
        };
    }

    /**
     * T.Parse(text)
     *
     * @sharp-return T
     */
    public function parse(string $s, mixed $style = null, mixed $provider = null): int|float|System\Decimal
    {
        return match ($this->type) {
            'double' => System\Double::parse($s),
            'float' => System\Single::parse($s),
            'decimal' => System\Decimal::parse($s),
            default => IntegerParser::parse($s, $this->range()[0], $this->range()[1], 'an ' . ucfirst($this->type)),
        };
    }

    /**
     * T.CreateChecked(number): the number as a T, OverflowException when it does not fit.
     *
     * @sharp-return T
     */
    public function createChecked(int|float $value): int|float
    {
        if ($this->isReal()) {
            return (float) $value;
        }
        [$min, $max] = $this->range();
        if (is_nan((float) $value) || $value < $min || $value > $max) {
            throw new OverflowException('Arithmetic operation resulted in an overflow.');
        }

        return (int) $value;
    }

    /**
     * T.CreateSaturating(number): the nearest T.
     *
     * @sharp-return T
     */
    public function createSaturating(int|float $value): int|float
    {
        return $this->isReal() ? (float) $value : (int) max($this->range()[0], min($this->range()[1], $value));
    }

    /**
     * T.CreateTruncating(number): the low bits of the number.
     *
     * @sharp-return T
     */
    public function createTruncating(int|float $value): int|float
    {
        return $this->isReal() ? (float) $value : Op::narrow((int) $value, $this->type);
    }

    /**
     * @param T $x
     * @param T $y
     * @return T
     */
    public function max(mixed $x, mixed $y): mixed
    {
        return max($x, $y);
    }

    /**
     * @param T $x
     * @param T $y
     * @return T
     */
    public function min(mixed $x, mixed $y): mixed
    {
        return min($x, $y);
    }

    /**
     * @param T $value
     * @param T $min
     * @param T $max
     * @return T
     */
    public function clamp(mixed $value, mixed $min, mixed $max): mixed
    {
        return max($min, min($max, $value));
    }

    /**
     * @sharp-param T $value
     * @sharp-return T
     */
    public function abs(int|float $value): int|float
    {
        return abs($value);
    }

    /** @sharp-param T $value */
    public function sign(int|float $value): int
    {
        return $value <=> 0;
    }

    /** @sharp-param T $value */
    public function isZero(int|float $value): bool
    {
        return $value == 0;
    }

    /** @sharp-param T $value */
    public function isNegative(int|float $value): bool
    {
        return $value < 0;
    }

    /** @sharp-param T $value */
    public function isPositive(int|float $value): bool
    {
        return $value >= 0;
    }

    /** @sharp-param T $value */
    public function isInteger(int|float $value): bool
    {
        return is_int($value) || (is_finite($value) && floor($value) === $value);
    }

    /** @sharp-param T $value */
    public function isEvenInteger(int|float $value): bool
    {
        return $this->isInteger($value) && fmod((float) $value, 2.0) === 0.0;
    }

    /** @sharp-param T $value */
    public function isOddInteger(int|float $value): bool
    {
        return $this->isInteger($value) && fmod((float) $value, 2.0) !== 0.0;
    }

    /** @sharp-param T $value */
    public function isNaN(int|float $value): bool
    {
        return is_nan((float) $value);
    }

    /**
     * @sharp-param T $x
     * @sharp-return T
     */
    public function sqrt(int|float $x): float
    {
        return sqrt($x);
    }

    /**
     * @sharp-param T $x
     * @sharp-param T $y
     * @sharp-return T
     */
    public function pow(int|float $x, int|float $y): float
    {
        return (float) ($x ** $y);
    }

    /**
     * @sharp-param T $x
     * @sharp-return T
     */
    public function floor(int|float $x): float
    {
        return floor($x);
    }

    /**
     * @sharp-param T $x
     * @sharp-return T
     */
    public function ceiling(int|float $x): float
    {
        return ceil($x);
    }

    /**
     * @sharp-param T $x
     * @sharp-return T
     */
    public function truncate(int|float $x): float
    {
        return $x < 0 ? ceil($x) : floor($x);
    }

    /**
     * @sharp-param T $x
     * @sharp-return T
     */
    public function round(int|float $x, int $digits = 0): float
    {
        return System\Math::round((float) $x, $digits);
    }

    /**
     * @sharp-param T $x
     * @sharp-return T
     */
    public function exp(int|float $x): float
    {
        return exp($x);
    }

    /**
     * @sharp-param T $x
     * @sharp-return T
     */
    public function log(int|float $x): float
    {
        return log($x);
    }

    /**
     * @sharp-param T $x
     * @sharp-return T
     */
    public function sin(int|float $x): float
    {
        return sin($x);
    }

    /**
     * @sharp-param T $x
     * @sharp-return T
     */
    public function cos(int|float $x): float
    {
        return cos($x);
    }

    private function isReal(): bool
    {
        return in_array($this->type, ['double', 'float', 'decimal'], true);
    }

    private function of(int $value): int|float|System\Decimal
    {
        return $this->type === 'decimal' ? new System\Decimal($value) : ($this->isReal() ? (float) $value : $value);
    }

    /** @return array{0: int, 1: int} */
    private function range(): array
    {
        return self::RANGES[$this->type] ?? self::RANGES['int'];
    }
}
