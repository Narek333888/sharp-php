<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Lazy<T>: a value that is made when it is first asked for.
 *
 * @template T
 */
final class Lazy
{
    public private(set) bool $IsValueCreated = false;

    /** @sharp-var T */
    public mixed $Value {
        get {
            if (!$this->IsValueCreated) {
                $this->made = $this->factory !== null ? ($this->factory)() : throw new MissingMemberException('The lazily-initialized type does not have a public, parameterless constructor.');
                $this->IsValueCreated = true;
            }

            return $this->made;
        }
    }

    private mixed $made = null;

    private readonly ?\Closure $factory;

    /** @param \Closure(): T|null $valueFactory */
    public function __construct(?\Closure $valueFactory = null, mixed $mode = null)
    {
        unset($mode); // there is one thread
        $this->factory = $valueFactory;
    }

    /** The value's text, or that there is none yet. */
    public function toString(): string
    {
        return $this->IsValueCreated ? \SharpPhp\Runtime\Op::str($this->made) : 'Value is not created.';
    }
}
