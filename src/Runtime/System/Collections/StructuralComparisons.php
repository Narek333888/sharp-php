<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

/**
 * System.Collections.StructuralComparisons: comparers that compare arrays (and tuples) by their elements, not by
 * reference: StructuralComparisons.StructuralEqualityComparer.Equals(a, b).
 */
final class StructuralComparisons
{
    /** @sharp-property */
    public static function getStructuralEqualityComparer(): StructuralEqualityComparer
    {
        return new StructuralEqualityComparer();
    }

    /** @sharp-property */
    public static function getStructuralComparer(): StructuralComparer
    {
        return new StructuralComparer();
    }
}
