<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * ref x: the variable itself, as a ref local, a ref return or a ref assignment takes it.
 */
final class RefExpr extends Expr
{
    public function __construct(public readonly Expr $target)
    {
    }
}
