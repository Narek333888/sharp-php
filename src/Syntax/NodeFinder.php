<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * Generic traversal over syntax trees.
 */
final class NodeFinder
{
    /**
     * True when $predicate matches $root or any descendant.
     * Lambdas are not entered unless $enterLambdas is true.
     *
     * @param callable(Node): bool $predicate
     */
    public static function contains(Node $root, callable $predicate, bool $enterLambdas = false): bool
    {
        return self::find($root, $predicate, $enterLambdas) !== null;
    }

    /**
     * The first node, in source order, of $root and its descendants that $predicate matches.
     * Lambdas are not entered unless $enterLambdas is true.
     *
     * @param callable(Node): bool $predicate
     */
    public static function find(Node $root, callable $predicate, bool $enterLambdas = false): ?Node
    {
        if ($predicate($root)) {
            return $root;
        }
        if (!$enterLambdas && ($root instanceof LambdaExpr || $root instanceof LocalFunctionStmt)) {
            return null;
        }
        foreach (get_object_vars($root) as $value) {
            foreach ($value instanceof Node ? [$value] : (is_array($value) ? $value : []) as $item) {
                if ($item instanceof Node && ($found = self::find($item, $predicate, $enterLambdas)) !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * Every node in $roots and their descendants that $predicate matches, lambdas included.
     *
     * @param list<Node|null> $roots
     * @param callable(Node): bool $predicate
     * @return list<Node>
     */
    public static function all(array $roots, callable $predicate): array
    {
        $found = [];
        $stack = array_values(array_filter($roots, static fn(?Node $n): bool => $n !== null));
        while ($stack !== []) {
            $node = array_pop($stack);
            if ($predicate($node)) {
                $found[] = $node;
            }
            foreach (get_object_vars($node) as $value) {
                if ($value instanceof Node) {
                    $stack[] = $value;
                } elseif (is_array($value)) {
                    foreach ($value as $item) {
                        if ($item instanceof Node) {
                            $stack[] = $item;
                        }
                    }
                }
            }
        }

        return $found;
    }
}
