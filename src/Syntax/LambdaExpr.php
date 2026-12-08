<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * x => x * 2, (a, b) => { ... }, static x => ...
 */
final class LambdaExpr extends Expr
{
    public function __construct(
        /** @var list<Parameter> */
        public readonly array $params,
        public readonly Block|Expr $body,
        public readonly bool $isStatic,
        /** async x => ...: the lambda returns a Task and may await. */
        public readonly bool $isAsync = false,
        /** delegate { ... }: fits a delegate with any parameters. */
        public readonly bool $anyParameters = false,
    ) {}

    /** Where its "=>" is (C# reports a body that does not return on every path there). */
    public int $arrowLine = 0;
    public int $arrowColumn = 0;

    /** @var list<string> in a query: the variables that the first parameter, a tuple, holds */
    public array $queryVariables = [];
}
