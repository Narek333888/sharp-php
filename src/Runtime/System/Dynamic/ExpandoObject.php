<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Dynamic;

use SharpPhp\Runtime\System\Collections\Generic\KeyValuePair;

/**
 * System.Dynamic.ExpandoObject: an object whose members are added as they are set.
 *
 *   dynamic person = new ExpandoObject();
 *   person.Name = "Ann";
 *
 * As IDictionary<string, object> it has its members by name.
 *
 * @implements \ArrayAccess<string, mixed>
 * @implements \IteratorAggregate<int, KeyValuePair<string, mixed>>
 */
final class ExpandoObject implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @var array<string, mixed> */
    private array $members = [];

    public function __get(string $name): mixed
    {
        if (!array_key_exists($name, $this->members)) {
            throw new \SharpPhp\Runtime\System\InvalidOperationException("'System.Dynamic.ExpandoObject' does not contain a definition for '$name'");
        }

        return $this->members[$name];
    }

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
     */
    public function __call(string $name, array $arguments): mixed
    {
        $member = $this->__get($name);

        return $member instanceof \Closure ? $member(...$arguments) : throw new \SharpPhp\Runtime\System\InvalidOperationException("'$name' is not a method");
    }

    public int $Count {
        get => count($this->members);
    }

    /** Whether it has a member of that name. */
    public function containsKey(string $key): bool
    {
        return array_key_exists($key, $this->members);
    }

    /** Removes a member. */
    public function remove(string $key): bool
    {
        $had = array_key_exists($key, $this->members);
        unset($this->members[$key]);

        return $had;
    }

    /** Adds a member. */
    public function add(string $key, mixed $value): void
    {
        $this->members[$key] = $value;
    }

    /** @param-out mixed $value */
    public function tryGetValue(string $key, mixed &$value): bool
    {
        $value = $this->members[$key] ?? null;

        return array_key_exists($key, $this->members);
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
