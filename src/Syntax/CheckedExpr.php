<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * checked(a + b), unchecked(a + b): whether integer arithmetic in it throws OverflowException or wraps.
 */
final class CheckedExpr extends Expr
{
    public function __construct(
        public readonly bool $checked,
        public readonly Expr $expr,
    ) {
    }
}
