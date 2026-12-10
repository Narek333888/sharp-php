<?php

declare(strict_types=1);

namespace SharpPhp\Parser\Concerns;

use SharpPhp\Lexer\Token;
use SharpPhp\Lexer\TokenType;
use SharpPhp\Syntax\TypeRef;

/**
 * Type references: predefined and (dotted, generic) named types, tuple types, the nullable and array suffixes,
 * type argument lists, the type arguments of a generic name in an expression (with C#'s disambiguation rule) and the
 * unbound generic types of typeof (List<>).
 *
 * @internal part of {@see \SharpPhp\Parser\Parser}
 */
trait ParsesTypes
{
    /** Tokens that may follow a generic argument list in an expression (C# spec §6.2.5). */
    private const GENERIC_FOLLOWERS = ['(', ')', ']', '}', ':', ';', ',', '.', '?', '==', '!=', '|', '^', '&&', '||', '&', '['];

    public function parseType(): TypeRef
    {
        $token = $this->current();
        $type = $this->tryParseType();
        if ($type === null) {
            throw $this->error('Type expected', $token);
        }

        return $type;
    }

    /**
     * A type at the current token: a predefined type (int, string ...) or a dotted name with optional type arguments
     * (List<int>), or a tuple type, then "?" (where a nullable marker can be) and array suffixes ([], [,]) in any order
     * (int?[], string[]?, int[][,]). Null, with the position restored, when no type starts here.
     */
    private function tryParseType(bool $allowNullable = true): ?TypeRef
    {
        $start = $this->pos;
        $token = $this->current();

        if ($token->type === TokenType::Keyword && in_array($token->value, self::PREDEFINED_TYPES, true)) {
            $this->advance();
            $type = (new TypeRef($token->text(), [], false))->at($token);
        } elseif ($token->isIdentifier()) {
            $name = $this->advance()->text();
            while ($this->check('.') && $this->peek(1)->isIdentifier()) {
                $this->advance();
                $name .= '.' . $this->advance()->text();
            }
            $args = [];
            if ($this->check('<')) {
                $args = $this->tryParseTypeArgumentList() ?? [];
            }
            // Tree<int>.Node, Dictionary<string, int>.KeyCollection: a type nested in a generic one.
            while ($args !== [] && $this->check('.') && $this->peek(1)->isIdentifier() && !$this->peek(2)->is('(')) {
                $this->advance();
                $name .= '.' . $this->advance()->text();
                if ($this->check('<')) {
                    array_push($args, ...($this->tryParseTypeArgumentList() ?? []));
                }
            }
            $type = (new TypeRef($name, $args, false))->at($token);
        } elseif ($token->is('(')) {
            $type = $this->tryParseTupleType();
            if ($type === null) {
                $this->pos = $start;

                return null;
            }
        } else {
            $this->pos = $start;

            return null;
        }

        while (true) {
            if ($allowNullable && $this->check('?') && $this->nullableMarkerFollows()) {
                $this->advance();
                $type = (new TypeRef($type->name, $type->args, true, $type->names))->at($token);
                continue;
            }
            if ($this->check('[') && ($this->peek(1)->is(']') || $this->peek(1)->is(','))) {
                $type = $this->arrayOf($type, $this->parseRanks(), $token);
                continue;
            }
            break;
        }

        return $type;
    }

    /** (int x, string y): null when the parentheses hold something else. */
    private function tryParseTupleType(): ?TypeRef
    {
        $at = $this->advance();
        $types = [];
        $names = [];
        do {
            $type = $this->tryParseType();
            if ($type === null) {
                return null;
            }
            $types[] = $type;
            $names[] = $this->current()->isIdentifier() ? $this->advance()->text() : null;
        } while ($this->accept(','));
        if (count($types) < 2 || !$this->accept(')')) {
            return null;
        }

        return (new TypeRef('()', $types, false, $names))->at($at);
    }

    /**
     * The brackets of an array type: [][,] as [1, 2].
     *
     * @return list<int>
     */
    private function parseRanks(): array
    {
        $ranks = [];
        while ($this->check('[') && ($this->peek(1)->is(']') || $this->peek(1)->is(','))) {
            $this->advance();
            $rank = 1;
            while ($this->accept(',')) {
                $rank++;
            }
            $this->expect(']');
            $ranks[] = $rank;
        }

        return $ranks;
    }

    /**
     * int[][,] is an array of int[,]: the first brackets are the outermost.
     *
     * @param list<int> $ranks
     */
    private function arrayOf(TypeRef $element, array $ranks, Token $at): TypeRef
    {
        foreach (array_reverse($ranks) as $rank) {
            $element = (new TypeRef('[' . str_repeat(',', $rank - 1) . ']', [$element], false))->at($at);
        }

        return $element;
    }

    private function nullableMarkerFollows(): bool
    {
        $next = $this->peek(1);

        return $next->isIdentifier() || $next->is('[') || $next->is(')') || $next->is('>') || $next->is(',') || $next->is('this') || $next->is('operator')
            || $next->is(';') || $next->is('=') || $next->is('{') || $next->is('?') || $next->type === TokenType::EndOfFile
            // o as int? ?? -1, o as Color? == null: an operator that starts no expression, so no conditional operator's.
            || $next->is('??') || $next->is('||') || $next->is('&&') || $next->is('==') || $next->is('!=') || $next->is(']') || $next->is('}');
    }

    /**
     * Parses "<T, U>" and returns null (restoring the position) when the tokens are not a type argument list.
     *
     * @return list<TypeRef>|null
     */
    private function tryParseTypeArgumentList(): ?array
    {
        $start = $this->pos;
        $this->expect('<');
        $args = [];
        while (true) {
            $type = $this->tryParseType();
            if ($type === null) {
                $this->pos = $start;

                return null;
            }
            $args[] = $type;
            if ($this->accept(',')) {
                continue;
            }
            if ($this->check('>')) {
                $this->advance();

                return $args;
            }
            $this->pos = $start;

            return null;
        }
    }

    /**
     * Generic arguments in expression context (e.g. Method<int>(x)), with C#'s disambiguation rule.
     *
     * @return list<TypeRef>
     */
    private function tryParseGenericArgumentsInExpression(): array
    {
        if (!$this->check('<')) {
            return [];
        }
        $start = $this->pos;
        $args = $this->tryParseTypeArgumentList();
        if ($args === null) {
            return [];
        }
        $next = $this->current();
        if ($next->type === TokenType::EndOfFile || ($next->type === TokenType::Punct && in_array($next->value, self::GENERIC_FOLLOWERS, true))) {
            return $args;
        }
        $this->pos = $start;

        return [];
    }

    /** typeof(List<>), typeof(Dictionary<,>): a generic type without type arguments, or null (nothing read). */
    private function unboundGeneric(): ?TypeRef
    {
        $start = $this->pos;
        $first = $this->current();
        $name = '';
        while ($this->current()->type === TokenType::Identifier) {
            $name .= $this->advance()->text();
            if (!$this->check('.')) {
                break;
            }
            $this->advance();
            $name .= '.';
        }
        if ($name === '' || !$this->check('<')) {
            $this->pos = $start;

            return null;
        }
        $this->advance();
        $arity = 1;
        while ($this->check(',')) {
            $this->advance();
            $arity++;
        }
        if (!$this->check('>')) {
            $this->pos = $start;

            return null;
        }
        $this->advance();
        $args = array_map(static fn(): TypeRef => (new TypeRef('object', [], false))->at($first), range(1, $arity));
        $type = (new TypeRef($name, $args, false))->at($first);
        $type->unbound = $arity;

        return $type;
    }
}
