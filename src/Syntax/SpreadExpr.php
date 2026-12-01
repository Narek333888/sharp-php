<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * ..items in a collection expression: [0, ..items, 9].
 */
final class SpreadExpr extends Expr
{
    public function __construct(
        public readonly Expr $value,
    ) {
    }
}
