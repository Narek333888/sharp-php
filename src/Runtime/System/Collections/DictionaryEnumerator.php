<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

use SharpPhp\Runtime\System\InvalidOperationException;

/**
 * The IDictionaryEnumerator of a Hashtable or of a dictionary seen as an IDictionary: the entries as they were when it
 * was made.
 *
 * @internal
 */
final class DictionaryEnumerator implements IDictionaryEnumerator
{
    private int $position = -1;

    /** @param list<DictionaryEntry> $entries */
    public function __construct(private readonly array $entries) {}

    public mixed $Current {
        get => $this->Entry;
    }

    public DictionaryEntry $Entry {
        get => $this->entries[$this->position] ?? throw new InvalidOperationException($this->position < 0
            ? 'Enumeration has not started. Call MoveNext.' : 'Enumeration already finished.');
    }

    public mixed $Key {
        get => $this->Entry->Key;
    }

    public mixed $Value {
        get => $this->Entry->Value;
    }

    public function moveNext(): bool
    {
        if ($this->position < count($this->entries)) {
            $this->position++;
        }

        return $this->position < count($this->entries);
    }

    public function reset(): void
    {
        $this->position = -1;
    }
}
