<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen;

use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\AssignExpr;
use SharpPhp\Syntax\LabelStmt;
use SharpPhp\Syntax\LambdaExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\NodeFinder;
use SharpPhp\Syntax\TupleExpr;
use SharpPhp\Syntax\UnaryExpr;

/**
 * What a function's body tells before it is emitted: the variables that it reassigns and those that its lambdas
 * use, which a lambda then captures by reference (C# lambdas capture variables, not values), and the labels that
 * goto may name.
 */
final class CaptureAnalysis
{
    /**
     * Finds the variables a lambda must capture by reference: C# lambdas capture variables, not
     * values, so "() => count" sees a later "count = 10". PHP's fn () => captures by value, which
     * stays right for variables that are never reassigned (a per-iteration "var item = ...").
     *
     * @param list<Node|null> $roots
     */
    public static function analyze(FunctionContext $context, array $roots): void
    {
        $reassigned = [];
        $inLambdas = [];
        foreach (NodeFinder::all($roots, static fn (Node $n): bool => $n instanceof AssignExpr || $n instanceof UnaryExpr
            || $n instanceof Argument || $n instanceof LambdaExpr) as $node) {
            $target = match (true) {
                $node instanceof AssignExpr => $node->target,
                $node instanceof UnaryExpr => in_array($node->operator, ['++', '--'], true) ? $node->operand : null,
                $node instanceof Argument => in_array($node->modifier, ['ref', 'out'], true) ? $node->value : null,
                default => null,
            };
            if ($target instanceof NameExpr) {
                $reassigned[$target->name] = true;
            }
            if ($target instanceof TupleExpr) {
                foreach (NodeFinder::all([$target], static fn (Node $n): bool => $n instanceof NameExpr) as $name) {
                    \assert($name instanceof NameExpr);
                    $reassigned[$name->name] = true;
                }
            }
            if ($node instanceof LambdaExpr) {
                foreach (NodeFinder::all([$node->body], static fn (Node $n): bool => $n instanceof NameExpr) as $name) {
                    \assert($name instanceof NameExpr);
                    $inLambdas[$name->name] = true;
                }
            }
        }
        $context->reassigned = $reassigned;
        $context->capturedByLambdas = $inLambdas;
        foreach (NodeFinder::all($roots, static fn (Node $n): bool => $n instanceof LabelStmt) as $label) {
            \assert($label instanceof LabelStmt);
            $context->labels[] = $label->name;
        }
    }
}
