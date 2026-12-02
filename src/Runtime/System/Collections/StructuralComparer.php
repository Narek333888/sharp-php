<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\Array_;

/**
 * What StructuralComparisons.StructuralComparer is: arrays compare by their first unequal elements; other values as
 * Comparer.Default compares them.
 *
 * @internal
 */
final class StructuralComparer
{
    public function compare(mixed $x, mixed $y): int
    {
        if ($x instanceof Array_ && $y instanceof Array_) {
            if (count($x->items) !== count($y->items)) {
                throw new ArgumentException('The object is not the correct length.', 'other');
            }
            foreach ($x->items as $i => $item) {
                $order = $this->compare($item, $y->items[$i]);
                if ($order !== 0) {
                    return $order;
                }
            }

            return 0;
        }

        return Op::compare($x, $y);
    }
}
