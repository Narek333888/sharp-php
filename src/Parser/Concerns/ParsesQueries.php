<?php

declare(strict_types=1);

namespace SharpPhp\Parser\Concerns;

use SharpPhp\Lexer\Token;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\LambdaExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Parameter;
use SharpPhp\Syntax\TupleExpr;
use SharpPhp\Syntax\TypeRef;

/**
 * LINQ query expressions (from x in xs where ... select ...), parsed into what C# defines them as: calls of
 * LINQ's methods (Where, Select, SelectMany, OrderBy, Join, GroupBy ...) with lambdas. With several range variables,
 * the elements between the clauses are tuples of them.
 *
 * @internal part of {@see \SharpPhp\Parser\Parser}
 */
trait ParsesQueries
{
    /** The number of queries parsed, for the names of their hidden variables. */
    private int $queries = 0;

    /** Inside a query, whose keywords end expressions. */
    private int $queryDepth = 0;

    /** "from x in" or "from int x in" */
    private function isQueryStart(): bool
    {
        if ($this->peek(1)->isIdentifier() && $this->peek(2)->is('in')) {
            return true;
        }
        $start = $this->pos;
        $this->advance();
        $isQuery = $this->tryParseType() !== null && $this->current()->isIdentifier() && $this->peek(1)->is('in');
        $this->pos = $start;

        return $isQuery;
    }

    /**
     * A query (from x in xs where ... select ...), as C# defines it: the calls of LINQ's methods. With several variables,
     * the elements between the clauses are tuples of them.
     */
    private function parseQuery(): Expr
    {
        $this->queryDepth++;
        try {
            [$source, $variables] = $this->parseFromClause();

            return $this->parseQueryBody($source, $variables);
        } finally {
            $this->queryDepth--;
        }
    }

    /** @return array{0: Expr, 1: list<string>} */
    private function parseFromClause(): array
    {
        $token = $this->advance();
        $type = $this->peek(1)->is('in') ? null : $this->parseType();
        $name = $this->expectIdentifier('range variable')->text();
        $this->expect('in');

        return [$this->castTo($this->parseExpression(), $type, $token), [$name]];
    }

    private function castTo(Expr $source, ?TypeRef $type, Token $at): Expr
    {
        return $type === null ? $source : (new InvocationExpr((new MemberAccessExpr($source, 'Cast', false, [$type]))->at($at), []))->at($at);
    }

    /** @param list<string> $variables */
    private function parseQueryBody(Expr $source, array $variables): Expr
    {
        $clauses = 0;
        while (true) {
            $token = $this->current();
            $keyword = $token->isIdentifier() ? $token->text() : ($token->is('join') ? 'join' : '');
            if ($keyword === 'from') {
                // from y in ...: for each x, each y.
                [$inner, [$name]] = $this->parseFromClause();
                $pairs = $this->queryCall($inner, 'Select', [$this->queryLambda([$name], $this->queryTuple([...$variables, $name], $token), $token)], $token);
                $source = $this->queryCall($source, 'SelectMany', [$this->queryLambda($variables, $pairs, $token)], $token);
                $variables[] = $name;
            } elseif ($keyword === 'where') {
                $this->advance();
                $source = $this->queryCall($source, 'Where', [$this->queryLambda($variables, $this->parseExpression(), $token)], $token);
            } elseif ($keyword === 'let') {
                $this->advance();
                $name = $this->expectIdentifier('range variable')->text();
                $this->expect('=');
                $value = $this->parseExpression();
                $source = $this->queryCall($source, 'Select', [$this->queryLambda($variables, $this->queryTuple($variables, $token, [$name, $value]), $token)], $token);
                $variables[] = $name;
            } elseif ($keyword === 'orderby') {
                $source = $this->parseOrderBy($source, $variables);
            } elseif ($keyword === 'join') {
                [$source, $variables] = $this->parseJoin($source, $variables);
            } elseif ($keyword === 'select' || $keyword === 'group') {
                break;
            } else {
                throw $this->error('A query body must end with a select clause or a group clause', $token, 'SP0742');
            }
            $clauses++;
        }
        $token = $this->advance();
        $element = $this->parseExpression();
        $isVariable = $element instanceof NameExpr && $variables === [$element->name];
        if ($token->isIdentifier('select')) {
            $result = $isVariable && $clauses > 0 ? $source : $this->queryCall($source, 'Select', [$this->queryLambda($variables, $element, $token)], $token);
        } else {
            if (!$this->current()->isIdentifier('by')) {
                throw $this->error("Expected contextual keyword 'by'", $this->current(), 'SP0744');
            }
            $this->advance();
            $key = $this->queryLambda($variables, $this->parseExpression(), $token);
            $result = $this->queryCall($source, 'GroupBy', $isVariable ? [$key] : [$key, $this->queryLambda($variables, $element, $token)], $token);
        }
        if ($this->current()->isIdentifier('into')) {
            $this->advance();

            return $this->parseQueryBody($result, [$this->expectIdentifier('range variable')->text()]);
        }

        return $result;
    }

    /** @param list<string> $variables */
    private function parseOrderBy(Expr $source, array $variables): Expr
    {
        $token = $this->advance();
        $method = 'OrderBy';
        do {
            $key = $this->parseExpression();
            $descending = $this->current()->isIdentifier('descending');
            if ($descending || $this->current()->isIdentifier('ascending')) {
                $this->advance();
            }
            $source = $this->queryCall($source, $method . ($descending ? 'Descending' : ''), [$this->queryLambda($variables, $key, $token)], $token);
            $method = 'ThenBy';
        } while ($this->accept(','));

        return $source;
    }

    /**
     * join y in ys on x.Id equals y.Id [into group]
     *
     * @param list<string> $variables
     * @return array{0: Expr, 1: list<string>}
     */
    private function parseJoin(Expr $source, array $variables): array
    {
        $token = $this->advance();
        $type = $this->peek(1)->is('in') ? null : $this->parseType();
        $name = $this->expectIdentifier('range variable')->text();
        $this->expect('in');
        $inner = $this->castTo($this->parseExpression(), $type, $token);
        foreach (['on', 'equals'] as $word) {
            if (!$this->current()->isIdentifier($word)) {
                throw $this->error("Expected contextual keyword '$word'", $this->current(), $word === 'on' ? 'SP0743' : 'SP0744');
            }
            $this->advance();
            $keys[] = $this->parseExpression();
        }
        $group = null;
        if ($this->current()->isIdentifier('into')) {
            $this->advance();
            $group = $this->expectIdentifier('range variable')->text();
        }
        $joined = $group ?? $name;
        $result = $this->queryCall($source, $group === null ? 'Join' : 'GroupJoin', [
            $inner,
            $this->queryLambda($variables, $keys[0], $token),
            $this->queryLambda([$name], $keys[1], $token),
            $this->queryLambda($variables, $this->queryTuple([...$variables, $joined], $token), $token, $joined),
        ], $token);

        return [$result, [...$variables, $joined]];
    }

    /**
     * @param list<string> $variables
     * @param array{0: string, 1: Expr}|null $last one more element, with its value
     */
    private function queryTuple(array $variables, Token $at, ?array $last = null): TupleExpr
    {
        $elements = array_map(static fn (string $v): Argument => (new Argument($v, null, (new NameExpr($v, []))->at($at)))->at($at), $variables);
        if ($last !== null) {
            $elements[] = (new Argument($last[0], null, $last[1]))->at($at);
        }

        return (new TupleExpr($elements))->at($at);
    }

    /** @param list<string> $variables */
    private function queryLambda(array $variables, Expr $body, Token $at, ?string $second = null): LambdaExpr
    {
        $first = count($variables) === 1 ? $variables[0] : 'query' . ++$this->queries;
        $params = [(new Parameter($first, null, null, null))->at($at)];
        if ($second !== null) {
            $params[] = (new Parameter($second, null, null, null))->at($at);
        }
        $lambda = (new LambdaExpr($params, $body, false, false))->at($at);
        $lambda->queryVariables = count($variables) === 1 ? [] : $variables;

        return $lambda;
    }

    /** @param list<Expr> $arguments */
    private function queryCall(Expr $source, string $method, array $arguments, Token $at): InvocationExpr
    {
        $call = new InvocationExpr((new MemberAccessExpr($source, $method, false, []))->at($at), array_map(static fn (Expr $a): Argument => (new Argument(null, null, $a))->at($a), $arguments));

        return $call->at($at);
    }

    private function isQueryKeyword(Token $token): bool
    {
        return $this->queryDepth > 0 && in_array($token->value, ['from', 'where', 'let', 'orderby', 'join', 'select', 'group', 'into', 'on', 'equals', 'by', 'ascending', 'descending'], true);
    }
}
