<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * a.b  /  a?.b
 */
final class MemberAccessExpr extends Expr
{
    public function __construct(
        public readonly Expr $target,
        public readonly string $name,
        public readonly bool $nullConditional,
        /** @var list<TypeRef> */
        public readonly array $typeArgs,
    ) {}

    /** Where the "?." of o?.Length is, its dot (where C# reports what it does not find). */
    public int $dotLine = 0;
    public int $dotColumn = 0;

    /** @return array{int, int} */
    public function start(): array
    {
        return $this->target->line > 0 ? $this->target->start() : [$this->line, $this->column];
    }
}
