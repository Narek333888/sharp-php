<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.ConsoleKeyInfo: a key that Console.ReadKey() read: the character it types, the key, and the modifier keys.
 *
 * @sharp-struct
 */
final class ConsoleKeyInfo
{
    /** @sharp-var char */
    public readonly string $KeyChar;

    public readonly ConsoleKey $Key;

    public readonly ConsoleModifiers $Modifiers;

    /** @sharp-param char $keyChar */
    public function __construct(string $keyChar = "\0", ConsoleKey $key = ConsoleKey::None, bool $shift = false, bool $alt = false, bool $control = false)
    {
        $this->KeyChar = $keyChar;
        $this->Key = $key;
        $this->Modifiers = ConsoleModifiers::from(($alt ? ConsoleModifiers::Alt : 0) | ($shift ? ConsoleModifiers::Shift : 0) | ($control ? ConsoleModifiers::Control : 0));
    }

    /** Whether the other is the same key with the same character and modifiers. */
    public function equals(mixed $obj): bool
    {
        return $obj instanceof self && $obj->KeyChar === $this->KeyChar && $obj->Key === $this->Key && $obj->Modifiers->value === $this->Modifiers->value;
    }

    public function getHashCode(): int
    {
        return (mb_ord($this->KeyChar) | ($this->Modifiers->value << 16)) ^ $this->Key->value;
    }
}
