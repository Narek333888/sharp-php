<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Version: 1.2.3.4. Immutable.
 * @implements IComparable<Version>
 * @implements IEquatable<Version>
 */
final class Version implements \JsonSerializable, IComparable, IEquatable
{
    public readonly int $Major;

    public readonly int $Minor;

    public readonly int $Build;

    public readonly int $Revision;

    /** (text), (major, minor[, build[, revision]]) */
    public function __construct(string|int $major = 0, int $minor = 0, int $build = -1, int $revision = -1)
    {
        if (is_string($major)) {
            $parts = explode('.', $major);
            if (count($parts) < 2 || count($parts) > 4) {
                throw new ArgumentException("Version string portion was too short or too long. (Parameter 'input')");
            }
            foreach ($parts as $part) {
                if (preg_match('/^\d+$/', $part) !== 1) {
                    throw new FormatException("The input string '$part' was not in a correct format.");
                }
            }
            [$major, $minor, $build, $revision] = [...array_map(intval(...), $parts), -1, -1];
        }
        [$this->Major, $this->Minor, $this->Build, $this->Revision] = [$major, $minor, $build, $revision];
    }

    /** Version.Parse("1.2.3") */
    public static function parse(string $input): self
    {
        return new self($input);
    }

    /** @param-out Version|null $result */
    public static function tryParse(?string $input, ?Version &$result): bool
    {
        try {
            $result = $input === null ? null : new self($input);
        } catch (Exception) {
            $result = null;
        }

        return $result !== null;
    }

    /** "1.2.3", or its first $fieldCount parts. */
    public function toString(?int $fieldCount = null): string
    {
        $parts = array_filter([$this->Major, $this->Minor, $this->Build, $this->Revision], static fn(int $part): bool => $part >= 0);

        return implode('.', array_slice($parts, 0, $fieldCount));
    }

    public function jsonSerialize(): string
    {
        return $this->toString();
    }

    /**
     * @internal
     * @sharp-operator compare
     */
    public static function compare(Version $a, Version $b): int
    {
        return [$a->Major, $a->Minor, $a->Build, $a->Revision] <=> [$b->Major, $b->Minor, $b->Build, $b->Revision];
    }

    /** -1, 0 or 1; 1 for null. */
    public function compareTo(mixed $value): int
    {
        return match (true) {
            $value === null => 1,
            $value instanceof self => self::compare($this, $value),
            default => throw new ArgumentException('Object must be of type Version.'),
        };
    }

    /** Whether the other is the same version. */
    public function equals(mixed $value): bool
    {
        return $value instanceof self && self::compare($this, $value) === 0;
    }

    /** A hash code: equal versions have equal ones. */
    public function getHashCode(): int
    {
        return HashCode::combine($this->Major, $this->Minor, $this->Build, $this->Revision);
    }
}
