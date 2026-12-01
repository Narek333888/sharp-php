<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * (1, "a") and (x: 1, y: 2); as the target of an assignment also (a, b.X), (int x, var y) and var (x, y).
 */
final class TupleExpr extends Expr
{
    public function __construct(
        /** @var list<Argument> */
        public readonly array $elements,
    ) {
    }
}
