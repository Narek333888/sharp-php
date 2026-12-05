<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Dynamic;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Collections\Generic\IDictionary;
use SharpPhp\Runtime\System\Collections\Generic\KeyValuePair;
use SharpPhp\Runtime\System\Collections\Generic\List_;

/**
 * System.Dynamic.ExpandoObject: an object whose members are added as they are set.
 *
 *   dynamic person = new ExpandoObject();
 *   person.Name = "Ann";
 *
 * As an IDictionary<string, object> it has its members by name: ((IDictionary<string, object>)person).Add("Age", 5).
 *
 * @implements IDictionary<string, mixed>
 */
final class ExpandoObject implements IDictionary, \JsonSerializable
{
    /** @var array<string, mixed> */
    private array $members = [];

    /**
     * Members by name need dynamic, as in C#: dynamic o = new ExpandoObject();.
     *
     * @sharp-hidden
     */
    public function __get(string $name): mixed
    {
        if (!array_key_exists($name, $this->members)) {
            throw new \SharpPhp\Runtime\System\InvalidOperationException("'System.Dynamic.ExpandoObject' does not contain a definition for '$name'");
        }

        return $this->members[$name];
    }

    /** @sharp-hidden */
    public function __set(string $name, mixed $value): void
    {
        $this->members[$name] = $value;
    }

    public function __isset(string $name): bool
    {
        return isset($this->members[$name]);
    }

    public function __unset(string $name): void
    {
        unset($this->members[$name]);
    }

    /**
     * person.Greet(), of a delegate member.
     *
     * @param list<mixed> $arguments
     * @sharp-hidden
     */
    public function __call(string $name, array $arguments): mixed
    {
        $member = $this->__get($name);

        return $member instanceof \Closure ? $member(...$arguments) : throw new \SharpPhp\Runtime\System\InvalidOperationException("'$name' is not a method");
    }

    // ---- IDictionary<string, object>: explicit in .NET, so C# reaches these through that interface only ----

    /** @sharp-hidden */
    public int $Count {
        get => count($this->members);
    }

    /** @sharp-hidden */
    public bool $IsReadOnly {
        get => false;
    }

    /**
     * @var iterable<string>
     * @sharp-hidden
     */
    public iterable $Keys {
        get => new List_(array_map(strval(...), array_keys($this->members)), of: 'string');
    }

    /**
     * @var iterable<mixed>
     * @sharp-hidden
     */
    public iterable $Values {
        get => new List_(array_values($this->members));
    }

    /**
     * Adds a member; ArgumentException when it has one of that name, as in .NET.
     *
     * @sharp-hidden
     */
    public function add(mixed $key, mixed $value): void
    {
        $key = self::name($key);
        if (array_key_exists($key, $this->members)) {
            throw new ArgumentException("An element with the same key '$key' already exists in the ExpandoObject.", 'key');
        }
        $this->members[$key] = $value;
    }

    /**
     * Whether it has a member of that name.
     *
     * @sharp-hidden
     */
    public function containsKey(mixed $key): bool
    {
        return array_key_exists(self::name($key), $this->members);
    }

    /**
     * Removes a member; false when it has none of that name.
     *
     * @sharp-hidden
     */
    public function remove(mixed $key): bool
    {
        $key = self::name($key);
        $had = array_key_exists($key, $this->members);
        unset($this->members[$key]);

        return $had;
    }

    /**
     * The member of that name, if it has one.
     *
     * @param-out mixed $value
     * @sharp-hidden
     */
    public function tryGetValue(mixed $key, mixed &$value): bool
    {
        $key = self::name($key);
        $value = $this->members[$key] ?? null;

        return array_key_exists($key, $this->members);
    }

    /**
     * Removes every member.
     *
     * @sharp-hidden
     */
    public function clear(): void
    {
        $this->members = [];
    }

    /** A member's name: ArgumentNullException for null, as in .NET. */
    private static function name(mixed $key): string
    {
        return is_scalar($key) ? (string) $key : throw new ArgumentNullException('key');
    }

    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists((string) $offset, $this->members);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->__get((string) $offset);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->members[(string) $offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->members[(string) $offset]);
    }

    public function count(): int
    {
        return count($this->members);
    }

    /** @return \Iterator<int, KeyValuePair<string, mixed>> */
    public function getIterator(): \Iterator
    {
        foreach ($this->members as $name => $value) {
            yield new KeyValuePair($name, $value);
        }
    }

    public function jsonSerialize(): object
    {
        return (object) $this->members;
    }
}
