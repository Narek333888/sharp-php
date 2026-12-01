<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * start..end in an indexer: a[1..^1], a[..2], a[2..]. An end from the back (^n) is a UnaryExpr '^'.
 */
final class RangeExpr extends Expr
{
    public function __construct(
        public readonly ?Expr $start,
        public readonly ?Expr $end,
    ) {
    }
}
