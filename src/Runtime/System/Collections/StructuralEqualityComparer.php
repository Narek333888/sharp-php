<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\Array_;

/**
 * What StructuralComparisons.StructuralEqualityComparer is: arrays are equal when their elements are, one by one (and
 * so are arrays in them); other values as Equals compares them.
 *
 * @internal
 */
final class StructuralEqualityComparer
{
    public function equals(mixed $x, mixed $y): bool
    {
        if ($x instanceof Array_ && $y instanceof Array_) {
            if (count($x->lengths ?? [0]) > 1) {
                throw new \SharpPhp\Runtime\System\ArgumentException('Array was not a one-dimensional array.');
            }
            if (count($x->items) !== count($y->items) || ($x->lengths ?? []) !== ($y->lengths ?? [])) {
                return false;
            }
            foreach ($x->items as $i => $item) {
                if (!$this->equals($item, $y->items[$i])) {
                    return false;
                }
            }

            return true;
        }

        return Op::equals($x, $y);
    }

    public function getHashCode(mixed $obj): int
    {
        if ($obj instanceof Array_) {
            $hash = 17;
            foreach ($obj->items as $item) {
                $hash = ($hash * 31 + $this->getHashCode($item)) & 0x7FFFFFFF;
            }

            return $hash;
        }

        return Op::hashCode($obj);
    }
}
