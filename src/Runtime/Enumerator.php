<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\IEnumerator;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\System\NullReferenceException;

/**
 * The IEnumerator<T> of a collection or an iterator method, around PHP's own iterator.
 *
 * @internal
 * @template T
 * @implements IEnumerator<T>
 */
final class Enumerator implements IEnumerator
{
    private bool $started = false;

    private bool $valid = false;

    /** @var T */
    public mixed $Current {
        get {
            if (!$this->valid || $this->iterator === null) {
                throw new InvalidOperationException($this->started ? 'Enumeration already finished.' : 'Enumeration has not started. Call MoveNext.');
            }

            return $this->iterator->current();
        }
    }

    /** @param \Iterator<mixed, T>|null $iterator */
    public function __construct(private ?\Iterator $iterator) {}

    /** collection.GetEnumerator(): the collection's own enumerator, which may be a non-generic IEnumerator. */
    public static function of(mixed $source): System\Collections\IEnumerator
    {
        if ($source === null) {
            throw new NullReferenceException();
        }
        if (is_string($source)) {
            $source = mb_str_split($source);
        }
        if (is_array($source)) {
            return new self(new \ArrayIterator($source));
        }
        if ($source instanceof Array_) {
            return new self($source->getIterator());
        }
        if (is_object($source) && method_exists($source, 'getEnumerator')) {
            $enumerator = $source->getEnumerator();
            if ($enumerator instanceof System\Collections\IEnumerator) {
                return $enumerator;
            }
        }
        while ($source instanceof \IteratorAggregate) {
            $source = $source->getIterator();
        }

        return new self($source instanceof \Iterator ? $source : throw new System\InvalidCastException());
    }

    /**
     * What PHP's foreach goes through, for a class with GetEnumerator(); the enumerator is disposed at the end.
     *
     * @return \Iterator<mixed, mixed>
     */
    public static function iterate(?object $enumerator): \Iterator
    {
        if ($enumerator instanceof self && !$enumerator->started && $enumerator->iterator !== null) {
            return $enumerator->iterator;
        }

        return self::steps($enumerator ?? throw new NullReferenceException());
    }

    /** @return \Generator<int, mixed> */
    private static function steps(object $enumerator): \Generator
    {
        try {
            // An IEnumerator<T>, or a class with these members (foreach asks for no more).
            while (Dyn::call($enumerator, 'moveNext')) {
                yield Dyn::get($enumerator, 'Current');
            }
        } finally {
            if (method_exists($enumerator, 'dispose')) {
                Dyn::call($enumerator, 'dispose');
            }
        }
    }

    public function moveNext(): bool
    {
        if ($this->iterator === null) {
            return false;
        }
        if ($this->started) {
            $this->iterator->next();
        } else {
            $this->iterator->rewind();
            $this->started = true;
        }

        return $this->valid = $this->iterator->valid();
    }

    public function reset(): void
    {
        if ($this->iterator instanceof \Generator) {
            throw new NotSupportedException();
        }
        $this->started = $this->valid = false;
    }

    public function dispose(): void
    {
        $this->iterator = null;
        $this->valid = false;
    }
}
