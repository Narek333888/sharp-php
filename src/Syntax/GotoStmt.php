<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * goto name; goto case 2; goto default;
 */
final class GotoStmt extends Stmt
{
    public function __construct(
        public readonly ?string $label,
        public readonly ?Expr $case = null,
        public readonly bool $default = false,
    ) {
    }
}
