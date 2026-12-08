<?php

declare(strict_types=1);

namespace SharpPhp\Parser\Concerns;

use SharpPhp\Lexer\Token;
use SharpPhp\Lexer\TokenType;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\BinaryExpr;
use SharpPhp\Syntax\DeclarationExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Pattern;
use SharpPhp\Syntax\TupleExpr;
use SharpPhp\Syntax\TypeRef;

/**
 * Patterns, of "is", switch statements and switch expressions: or, and, not, relational, type, var, discard,
 * constant, property ({ X: 0 }), positional ((a, b)) and list ([1, .., last]) patterns, with their designations.
 *
 * @internal part of {@see \SharpPhp\Parser\Parser}
 */
trait ParsesPatterns
{
    private function parsePattern(): Pattern
    {
        $left = $this->parseAndPattern();
        while ($this->current()->isIdentifier('or')) {
            $token = $this->advance();
            $left = (new Pattern('or', null, null, null, null, [$left, $this->parseAndPattern()]))->at($token);
        }

        return $left;
    }

    private function parseAndPattern(): Pattern
    {
        $left = $this->parseNotPattern();
        while ($this->current()->isIdentifier('and')) {
            $token = $this->advance();
            $left = (new Pattern('and', null, null, null, null, [$left, $this->parseNotPattern()]))->at($token);
        }

        return $left;
    }

    private function parseNotPattern(): Pattern
    {
        $token = $this->current();
        if ($token->isIdentifier('not')) {
            $this->advance();

            return (new Pattern('not', null, null, null, null, [$this->parseNotPattern()]))->at($token);
        }

        return $this->parsePrimaryPattern();
    }

    /**
     * One pattern below and/or/not: a relational pattern (> 0, <= max), a property pattern ({ Name: "x" }), a
     * parenthesized pattern, the discard _, var x, a type pattern (string s, int, List<int>, Point { X: 0 } p) or else
     * a constant pattern (null, 42, Color.Red) parsed at the precedence of the shift operators. A bare name (x is
     * Circle) stays a constant pattern, which the emitter recognizes as a type.
     */
    private function parsePrimaryPattern(): Pattern
    {
        $token = $this->current();

        if ($token->is('{')) {
            return $this->parsePropertyPattern(null, $token);
        }

        if ($token->is('(')) {
            return $this->parsePositionalPattern(null, $token);
        }

        if ($token->is('[')) {
            return $this->parseListPattern($token);
        }

        if ($token->isIdentifier('var') && $this->peek(1)->is('(')) {
            $this->advance();

            return $this->variablesPattern($this->parseDeclaredTuple());
        }

        if ($token->type === TokenType::Punct && in_array($token->value, ['<', '<=', '>', '>='], true)) {
            $this->advance();

            return (new Pattern('relational', $this->parseBinary(7), null, null, $token->text(), []))->at($token);
        }

        if ($token->isIdentifier('_') && !$this->peek(1)->is('.') && !$this->peek(1)->is('(')) {
            $this->advance();

            return (new Pattern('discard', null, null, null, null, []))->at($token);
        }

        if ($token->isIdentifier('var') && $this->peek(1)->isIdentifier()) {
            $this->advance();
            $name = $this->advance();

            return (new Pattern('var', null, null, $name->text(), null, []))->at($token)->named($name);
        }

        $isKeywordType = $token->type === TokenType::Keyword && in_array($token->value, self::PREDEFINED_TYPES, true) && !$this->peek(1)->is('.');
        if ($isKeywordType || $token->isIdentifier()) {
            $start = $this->pos;
            // A pattern's type is never nullable: in "x is int ? a : b" the "?" is the conditional operator.
            $type = $this->tryParseType(allowNullable: false);
            if ($type !== null && $this->check('{')) {
                return $this->parsePropertyPattern($type, $token);
            }
            if ($type !== null && $this->check('(')) {
                return $this->parsePositionalPattern($type, $token);
            }
            if ($type !== null) {
                $next = $this->current();
                $hasDesignation = $next->isIdentifier() && !in_array($next->value, ['and', 'or', 'when'], true) && !$this->isQueryKeyword($next);
                // A generic or array type (x is IList<int>, x is Point[]) cannot be a constant.
                $onlyAType = $type->args !== [] || str_starts_with($type->name, '[');
                if ($hasDesignation || $isKeywordType || $onlyAType) {
                    $name = $hasDesignation ? $this->advance() : null;
                    $pattern = (new Pattern('type', null, $type, $name?->text(), null, []))->at($token);

                    return $name !== null ? $pattern->named($name) : $pattern;
                }
            }
            $this->pos = $start;
        }

        $constant = $this->parseBinary(7);
        while ($this->check('|') || $this->check('&') || $this->check('^')) {
            // A combination of [Flags] members.
            $operator = $this->advance();
            $constant = (new BinaryExpr($operator->text(), $constant, $this->parseBinary(7)))->at($operator);
        }

        return (new Pattern('constant', $constant, null, null, null, []))->at($token);
    }

    /** (pattern, name: pattern) { ... } designation; with one pattern and nothing else, a parenthesized pattern. */
    private function parsePositionalPattern(?TypeRef $type, Token $start): Pattern
    {
        $this->expect('(');
        $patterns = [];
        $names = [];
        while (!$this->check(')')) {
            $named = $this->current()->isIdentifier() && $this->peek(1)->is(':');
            $names[] = $named ? $this->advance()->text() : '';
            if ($named) {
                $this->expect(':');
            }
            $patterns[] = $this->parsePattern();
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect(')');
        $properties = $this->check('{') ? $this->parsePropertyPattern(null, $this->current()) : null;
        $designation = $properties === null ? $this->patternDesignation() : null;
        if ($type === null && count($patterns) === 1 && $names === [''] && $properties === null && $designation === null) {
            return $patterns[0];
        }
        $pattern = (new Pattern('positional', null, $type, $designation, null, $patterns, $names))->at($start);

        return $properties === null ? $pattern : (new Pattern('and', null, null, null, null, [$pattern, $properties]))->at($start);
    }

    /** [1, .., var last] designation */
    private function parseListPattern(Token $start): Pattern
    {
        $this->expect('[');
        $patterns = [];
        while (!$this->check(']')) {
            $token = $this->current();
            if ($token->is('..')) {
                $this->advance();
                $slice = $this->check(',') || $this->check(']') ? [] : [$this->parsePattern()];
                $patterns[] = (new Pattern('slice', null, null, null, null, $slice))->at($token);
            } else {
                $patterns[] = $this->parsePattern();
            }
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect(']');
        $slices = array_values(array_filter($patterns, static fn(Pattern $p): bool => $p->kind === 'slice'));
        if (count($slices) > 1) {
            // (At the second one, as C# reports it.)
            throw $this->errorAt('Slice patterns may only be used once and directly inside a list pattern.', $slices[1], 'SP8980');
        }

        return (new Pattern('list', null, null, $this->patternDesignation(), null, $patterns))->at($start);
    }

    /** "{ Name: pattern, Address.City: pattern } designation" after an optional type. */
    private function parsePropertyPattern(?TypeRef $type, Token $start): Pattern
    {
        $this->expect('{');
        $members = [];
        $memberNodes = [];
        $patterns = [];
        while (!$this->check('}')) {
            $nameToken = $this->expectIdentifier('property name');
            $memberNodes[] = (new NameExpr($nameToken->text(), []))->at($nameToken);
            $path = [$nameToken->text()];
            while ($this->accept('.')) {
                $path[] = $this->expectIdentifier('property name')->text();
            }
            $this->expect(':');
            $pattern = $this->parsePattern();
            // Extended property pattern: { A.B: p } is { A: { B: p } }
            for ($i = count($path) - 1; $i > 0; $i--) {
                $pattern = (new Pattern('property', null, null, null, null, [$pattern], [$path[$i]], [(new NameExpr($path[$i], []))->at($nameToken)]))->at($nameToken);
            }
            $members[] = $path[0];
            $patterns[] = $pattern;
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect('}');

        $next = $this->current();
        $designation = $next->isIdentifier() && !in_array($next->text(), ['and', 'or', 'when'], true) ? $this->advance()->text() : null;

        return (new Pattern('property', null, $type, $designation, null, $patterns, $members, $memberNodes))->at($start);
    }

    private function patternDesignation(): ?string
    {
        $next = $this->current();

        return $next->isIdentifier() && !in_array($next->value, ['and', 'or', 'when'], true) && !$this->isQueryKeyword($next) ? $this->advance()->text() : null;
    }

    /** var (x, (y, _)) */
    private function variablesPattern(TupleExpr $tuple): Pattern
    {
        $patterns = array_map(fn(Argument $e): Pattern => match (true) {
            $e->value instanceof TupleExpr => $this->variablesPattern($e->value),
            $e->value instanceof DeclarationExpr && $e->value->name === '_' => (new Pattern('discard', null, null, null, null, []))->at($e),
            default => (new Pattern('var', null, null, $e->value instanceof DeclarationExpr ? $e->value->name : '_', null, []))->at($e),
        }, $tuple->elements);

        return (new Pattern('positional', null, null, null, null, $patterns, array_fill(0, count($patterns), '')))->at($tuple);
    }
}
