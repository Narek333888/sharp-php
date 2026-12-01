<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * checked { ... }, unchecked { ... }
 */
final class CheckedStmt extends Stmt
{
    public function __construct(
        public readonly bool $checked,
        public readonly Block $block,
    ) {
    }
}
