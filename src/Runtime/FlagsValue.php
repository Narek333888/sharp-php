<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

/**
 * A [Flags] enum: its values are any combination of its members (Access::from(Access::Read | Access::Write)), and
 * ToString() names the flags a value consists of.
 */
abstract class FlagsValue extends EnumValue implements FlagsEnum
{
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
}
