<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * Base class of expressions.
 */
abstract class Expr extends Node
{
    /** Written in parentheses: (a?.b).c does not skip .c when a is null. */
    public bool $parenthesized = false;
}
