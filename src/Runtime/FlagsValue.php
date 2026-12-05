<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

/**
 * A [Flags] enum: its values are any combination of its members, which PHP's enums cannot hold. There is one object for
 * each number, so values compare with ===; the members are int constants (Access::Read), and Access::from(Access::Read |
 * Access::Write) is a value.
 */
abstract class FlagsValue implements FlagsEnum, \JsonSerializable
{
    /** @var array<class-string, array<int, static>> */
    private static array $instances = [];

    /** The names of the flags it consists of ("Read, Write"), or its number. */
    public string $name {
        get => $this->toString();
    }

    final private function __construct(public readonly int $value) {}

    /**
     * For the compiled code: not a member in C#.
     *
     * @sharp-hidden
     */
    public static function from(int $value): static
    {
        /** @var static */
        return self::$instances[static::class][$value] ??= new static($value);
    }

    /** @sharp-hidden */
    public static function tryFrom(int $value): static
    {
        return static::from($value);
    }

    /**
     * @return list<static> the members
     * @sharp-hidden
     */
    public static function cases(): array
    {
        return array_map(static::from(...), array_values(array_unique(static::members())));
    }

    /**
     * @return array<string, int> the members' values by name
     * @sharp-hidden
     */
    public static function members(): array
    {
        /** @var array<string, int> */
        return array_filter((new \ReflectionClass(static::class))->getConstants(), is_int(...));
    }

    /** As .NET writes it: "None", "Read, Write", or the number when bits have no name. */
    public function toString(): string
    {
        $members = static::members();
        $exact = array_search($this->value, $members, true);
        if ($exact !== false) {
            return $exact;
        }
        arsort($members);
        $rest = $this->value;
        $names = [];
        foreach ($members as $name => $value) {
            if ($value !== 0 && ($rest & $value) === $value) {
                $rest &= ~$value;
                array_unshift($names, $name);
            }
        }

        return $rest === 0 && $names !== [] ? implode(', ', $names) : (string) $this->value;
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /** value.HasFlag(flag) */
    public function hasFlag(self $flag): bool
    {
        return ($this->value & $flag->value) === $flag->value;
    }

    public function jsonSerialize(): int
    {
        return $this->value;
    }

    public function __clone()
    {
        throw new System\NotSupportedException();
    }
}
