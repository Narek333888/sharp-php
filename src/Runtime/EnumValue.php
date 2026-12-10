<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

/**
 * An enum that is a class: its values are any numbers, as a C# enum's are, which PHP's enums cannot hold. There is one
 * object for each number, so values compare with ===; the members are int constants (HttpStatusCode::NotFound), and
 * HttpStatusCode::from(499) is a value. A [Flags] enum is a FlagsValue.
 */
abstract class EnumValue implements \JsonSerializable
{
    /** @var array<class-string, array<int, static>> */
    private static array $instances = [];

    /** Its name as ToString() writes it, or its number. */
    public string $name {
        get => $this->toString();
    }

    final protected function __construct(public readonly int $value) {}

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
     * @return list<static> the members by value, as Enum.GetValues gives them (a number with two names twice)
     * @sharp-hidden
     */
    public static function cases(): array
    {
        $members = static::members();
        asort($members);

        return array_map(static::from(...), array_values($members));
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

    /** As .NET writes it: the member's name, or the number when no member has it. */
    public function toString(): string
    {
        $name = array_search($this->value, static::members(), true);

        return $name !== false ? $name : (string) $this->value;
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
