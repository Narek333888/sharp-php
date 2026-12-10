<?php

declare(strict_types=1);

namespace SharpPhp\Parser\Concerns;

use SharpPhp\Lexer\Lexer;
use SharpPhp\Lexer\Token;
use SharpPhp\Lexer\TokenType;
use SharpPhp\Syntax\AnonymousObjectExpr;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\ArrayCreationExpr;
use SharpPhp\Syntax\BaseExpr;
use SharpPhp\Syntax\CheckedExpr;
use SharpPhp\Syntax\CollectionExpr;
use SharpPhp\Syntax\DeclarationExpr;
use SharpPhp\Syntax\DefaultExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\Initializer;
use SharpPhp\Syntax\InitializerItem;
use SharpPhp\Syntax\InterpolatedStringExpr;
use SharpPhp\Syntax\InterpolationHole;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\NameOfExpr;
use SharpPhp\Syntax\NewExpr;
use SharpPhp\Syntax\PredefinedTypeExpr;
use SharpPhp\Syntax\SpreadExpr;
use SharpPhp\Syntax\StackAllocExpr;
use SharpPhp\Syntax\ThisExpr;
use SharpPhp\Syntax\TupleExpr;
use SharpPhp\Syntax\TypeOfExpr;
use SharpPhp\Syntax\TypeRef;

/**
 * Primary expressions: literals, names, interpolated strings, the expressions a keyword starts (this, base, new,
 * typeof, default, sizeof, checked ...), parenthesized expressions and tuples, collection expressions, and what new
 * creates: objects, arrays, anonymous objects, and object and collection initializers.
 *
 * @internal part of {@see \SharpPhp\Parser\Parser}
 */
trait ParsesPrimaryExpressions
{
    /**
     * A primary expression: a literal (an integer typed by its value and suffix, a real number as float, decimal or
     * double by its suffix), an interpolated string, nameof(...), the variables a deconstruction declares
     * (var (a, b)), a name with optional type arguments, a keyword expression, a parenthesized expression or tuple, or
     * a collection expression ([1, 2, ..rest]); anything else is SP1525 ("Invalid expression term").
     */
    private function parsePrimary(): Expr
    {
        $token = $this->current();

        switch ($token->type) {
            case TokenType::Int:
                $this->advance();

                return (new LiteralExpr('int', $token->value, $this->integerLiteralType($token)))->at($token);
            case TokenType::Float:
                $this->advance();

                return $this->realLiteral($token);
            case TokenType::String:
                $this->advance();

                return (new LiteralExpr('string', $token->value))->at($token);
            case TokenType::Char:
                $this->advance();

                return (new LiteralExpr('char', $token->value))->at($token);
            case TokenType::InterpolatedString:
                $this->advance();

                return $this->parseInterpolatedString($token);
            case TokenType::Identifier:
                if ($token->value === 'nameof' && $this->peek(1)->is('(')) {
                    $this->advance();
                    $this->advance();
                    // nameof(List<>), nameof(Dictionary<,>): a generic type without type arguments (C# 14).
                    $start = $this->pos;
                    $unbound = $this->unboundGeneric();
                    if ($unbound !== null && !$this->check(')')) {
                        [$this->pos, $unbound] = [$start, null];
                    }
                    $expr = $unbound !== null ? $this->unboundName($unbound) : $this->parseExpression();
                    $this->expect(')');

                    return (new NameOfExpr($expr))->at($token);
                }
                if ($token->value === 'var' && $this->peek(1)->is('(') && $this->isDeclaredTuple()) {
                    $this->advance();

                    return $this->parseDeclaredTuple();
                }
                $this->advance();

                return (new NameExpr($token->text(), $this->tryParseGenericArgumentsInExpression()))->at($token);
            case TokenType::Keyword:
                return $this->parseKeywordPrimary($token);
            case TokenType::Punct:
                if ($token->value === '(') {
                    return $this->parseParenthesized();
                }
                if ($token->value === '[') {
                    return $this->parseCollectionExpression();
                }
                break;
            case TokenType::EndOfFile:
                throw $this->error('Unexpected end of file', $token);
        }

        throw $this->error("Invalid expression term {$token->describe()}", $token, 'SP1525');
    }

    /** A real number literal, as float (1.5f), decimal (1.5m) or double (1.5) by its suffix. */
    private function realLiteral(Token $token): LiteralExpr
    {
        $suffix = strtolower(substr($this->file->text, $token->offset + $token->length - 1, 1));

        $literal = (new LiteralExpr('float', $token->value, floating: match ($suffix) {
            'f' => 'float',
            'm' => 'decimal',
            default => 'double',
        }))->at($token);
        if ($suffix === 'm') {
            // A decimal keeps its digits: 1.50m is not 1.5m, and 0.1m is exact.
            $text = str_replace('_', '', substr($this->file->text, $token->offset, $token->length - 1));
            if (preg_match('/^(\d*)\.?(\d*)[eE]([+-]?\d+)$/', $text, $m) === 1) {
                // 1.0e-2m is 0.010m: the digits, with the point moved.
                $scale = strlen($m[2]) - (int) $m[3];
                $all = $m[1] . $m[2] . str_repeat('0', max(0, -$scale));
                $all = str_pad($all, max($scale, 0) + 1, '0', STR_PAD_LEFT);
                $text = $scale > 0 ? substr($all, 0, -$scale) . '.' . substr($all, -$scale) : $all;
            }
            $literal->digits = $text;
        }

        return $literal;
    }

    /**
     * After "(": a parenthesized expression, or a tuple when a name (x: 1), a declaration (int a) or a comma follows
     * the first element.
     */
    private function parseParenthesized(): Expr
    {
        $open = $this->advance();
        $element = $this->parseTupleElement();
        if ($element->name !== null || $element->value instanceof DeclarationExpr || $this->check(',')) {
            return $this->parseTuple($element, $open);
        }
        $expr = $element->value;
        $this->expect(')');
        $expr->parenthesized = true;

        return $expr;
    }

    /** [1, 2, ..rest]: a collection expression, whose elements may spread another collection (..xs). */
    private function parseCollectionExpression(): CollectionExpr
    {
        $open = $this->advance();
        $elements = [];
        while (!$this->check(']')) {
            $spread = $this->accept('..');
            $elements[] = $spread !== null ? (new SpreadExpr($this->parseExpression()))->at($spread) : $this->parseExpression();
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect(']');

        return (new CollectionExpr($elements))->at($open);
    }

    /**
     * The type of an integer literal, as in C#: 10L is a long, 10u a uint, 10UL a ulong; without a
     * suffix the first of int, uint, long that holds the value (3000000000 is a uint).
     */
    private function integerLiteralType(Token $token): string
    {
        $text = strtolower(substr($this->file->text, $token->offset, $token->length));
        $suffix = substr($text, strlen(rtrim($text, 'ul')));
        $value = is_int($token->value) ? $token->value : 0;
        $fits = static fn(string $type): bool => $value >= \SharpPhp\Semantics\Type::INTEGRAL_RANGES[$type][0] && $value <= \SharpPhp\Semantics\Type::INTEGRAL_RANGES[$type][1];

        return match (true) {
            str_contains($suffix, 'u') && str_contains($suffix, 'l') => 'ulong',
            $suffix === 'l' => 'long',
            $suffix === 'u' => $fits('uint') ? 'uint' : 'ulong',
            $fits('int') => 'int',
            $fits('uint') => 'uint',
            default => 'long',
        };
    }

    /**
     * A primary expression that starts with a keyword: true, false, null, this, base (only before "." or "["), new,
     * stackalloc, checked(...) and unchecked(...), sizeof(T), typeof(T) (typeof(void) and typeof(List<>) too), default
     * and default(T), a predefined type as a receiver (int.Parse, string.Empty) or an anonymous method
     * (delegate { ... }); any other keyword is SP1525.
     */
    private function parseKeywordPrimary(Token $token): Expr
    {
        switch ($token->value) {
            case 'true':
            case 'false':
                $this->advance();

                return (new LiteralExpr('bool', $token->value === 'true'))->at($token);
            case 'null':
                $this->advance();

                return (new LiteralExpr('null', null))->at($token);
            case 'this':
                $this->advance();

                return (new ThisExpr())->at($token);
            case 'base':
                $this->advance();
                if (!$this->check('.') && !$this->check('[')) {
                    throw $this->error("Use of keyword 'base' is not valid in this context", $token);
                }

                return (new BaseExpr())->at($token);
            case 'new':
                return $this->parseNew();
            case 'stackalloc':
                $array = $this->parseNew();
                if (!$array instanceof ArrayCreationExpr) {
                    throw $this->error('A stackalloc expression requires [] after type', $token, 'SP1575');
                }

                return (new StackAllocExpr($array))->at($token);
            case 'checked':
            case 'unchecked':
                $this->advance();
                $this->expect('(');
                $inner = $this->parseExpression();
                $this->expect(')');

                return (new CheckedExpr($token->value === 'checked', $inner))->at($token);
            case 'sizeof':
                $this->advance();
                $this->expect('(');
                $type = $this->parseType();
                $this->expect(')');
                $size = ['bool' => 1, 'byte' => 1, 'sbyte' => 1, 'short' => 2, 'ushort' => 2, 'char' => 2, 'int' => 4, 'uint' => 4, 'float' => 4, 'long' => 8, 'ulong' => 8, 'double' => 8, 'decimal' => 16][$type->nullable ? '' : $type->name] ?? null;
                if ($size === null) {
                    throw $this->error("'{$type->name}' does not have a predefined size, therefore sizeof can only be used in an unsafe context", $token, 'SP0233');
                }

                return (new LiteralExpr('int', $size))->at($token);
            case 'typeof':
                $this->advance();
                $this->expect('(');
                if ($this->check('void')) {
                    $voidToken = $this->advance();
                    $type = (new TypeRef('void', [], false))->at($voidToken);
                } else {
                    $type = $this->unboundGeneric() ?? $this->parseType();
                }
                $this->expect(')');

                return (new TypeOfExpr($type))->at($token);
            case 'default':
                $this->advance();
                if ($this->accept('(')) {
                    $type = $this->parseType();
                    $this->expect(')');

                    return (new DefaultExpr($type))->at($token);
                }

                return (new DefaultExpr(null))->at($token);
        }

        if (in_array($token->value, self::PREDEFINED_TYPES, true)) {
            $this->advance();

            return (new PredefinedTypeExpr($token->text()))->at($token);
        }

        if ($token->value === 'delegate') {
            return $this->parseAnonymousMethod($token, false);
        }

        throw $this->error("Invalid expression term '{$token->text()}'", $token, 'SP1525');
    }

    /**
     * An interpolated string from the parts the lexer found: the expression text of each hole is lexed and parsed again
     * by a new parser, at its place in the file so that errors point into the string, and kept with its alignment and
     * format. Tokens left after a hole's expression are an error.
     */
    private function parseInterpolatedString(Token $token): InterpolatedStringExpr
    {
        $parts = [];
        foreach ($token->interpolationParts() as $part) {
            if (is_string($part)) {
                $parts[] = $part;
                continue;
            }
            $lexer = new Lexer($this->file, $part['expr'], $part['line'], $part['column'], $part['offset']);
            $parser = new self($this->file, $lexer->all());
            $parser->inAsync = $this->inAsync; // $"{await GetAsync()}"
            $expr = $parser->parseExpression();
            if (!$parser->atEnd()) {
                throw $parser->error("Unexpected {$parser->current()->describe()} in interpolation", $parser->current());
            }
            $parts[] = (new InterpolationHole($expr, $part['format'], $part['alignment']))->at($expr);
        }

        return (new InterpolatedStringExpr($parts))->at($token);
    }

    /** An element of a tuple: an expression, "name: expression", or a variable declared by a deconstruction ("int x"). */
    private function parseTupleElement(): Argument
    {
        $token = $this->current();
        if ($token->isIdentifier() && $this->peek(1)->is(':') && !$this->peek(2)->is(':')) {
            $this->advance();
            $this->advance();

            return (new Argument($token->text(), null, $this->parseExpression()))->at($token);
        }
        if ($token->isIdentifier('var') && $this->peek(1)->isIdentifier() && ($this->peek(2)->is(',') || $this->peek(2)->is(')'))) {
            $this->advance();
            $name = $this->advance();

            return (new Argument(null, null, (new DeclarationExpr(null, $name->text()))->at($token)->named($name)))->at($token);
        }
        if ($token->isIdentifier('var') && $this->peek(1)->is('(')) {
            $this->advance();

            return (new Argument(null, null, $this->parseDeclaredTuple()))->at($token);
        }
        if ($token->isIdentifier() || $token->type === TokenType::Keyword || $token->is('(')) {
            $start = $this->pos;
            $type = $this->tryParseType();
            if ($type !== null && $this->current()->isIdentifier() && ($this->peek(1)->is(',') || $this->peek(1)->is(')'))) {
                $name = $this->advance();

                return (new Argument(null, null, (new DeclarationExpr($type, $name->text()))->at($token)->named($name)))->at($token);
            }
            $this->pos = $start;
        }

        return (new Argument(null, null, $this->parseExpression()))->at($token);
    }

    private function parseTuple(Argument $first, Token $at): Expr
    {
        $elements = [$first];
        while ($this->accept(',')) {
            $elements[] = $this->parseTupleElement();
        }
        $close = $this->expect(')');
        if (count($elements) === 1) {
            // (At the ")", where C# expects a second element.)
            throw $this->error('Tuple must contain at least two elements.', $close, 'SP8124');
        }

        return (new TupleExpr($elements))->at($at);
    }

    /** (a, (b, c)) after var: the variables a deconstruction declares. */
    private function isDeclaredTuple(): bool
    {
        $depth = 0;
        for ($i = 1; ; $i++) {
            $next = $this->peek($i);
            $depth += ($next->is('(') ? 1 : 0) - ($next->is(')') ? 1 : 0);
            if ($depth === 0) {
                return $this->peek($i + 1)->is('=') || $this->peek($i + 1)->is('in') || $this->peek($i + 1)->is(',') || $this->peek($i + 1)->is(')');
            }
            if (!$next->is('(') && !$next->is(')') && !$next->is(',') && !$next->isIdentifier()) {
                return false;
            }
        }
    }

    private function parseDeclaredTuple(): TupleExpr
    {
        $at = $this->expect('(');
        $elements = [];
        do {
            $token = $this->current();
            $value = $this->check('(') ? $this->parseDeclaredTuple() : (new DeclarationExpr(null, $this->expectIdentifier('variable name')->text()))->at($token);
            $elements[] = (new Argument(null, null, $value))->at($token);
        } while ($this->accept(','));
        $this->expect(')');

        return (new TupleExpr($elements))->at($at);
    }

    /**
     * After "new": an anonymous object (new { ... }), an implicitly typed array (new[] { 1, 2 }), a target-typed
     * new(...), an array (new int[] { 1, 2 }, new int[n]) or an object creation with arguments, an object or collection
     * initializer, or both (new List<int> { 1, 2 }). A type with none of (), [] and {} after it is an error.
     */
    private function parseNew(): Expr
    {
        $token = $this->advance();

        if ($this->check('{')) {
            return $this->parseAnonymousObject($token);
        }

        if ($this->check('[')) {
            $ranks = $this->parseRanks();

            return (new ArrayCreationExpr(null, [], $this->parseArrayInitializer(), $ranks[0] ?? 1))->at($token);
        }

        // new (int, int)[3]: an array of tuples, not new(...).
        $start = $this->pos;
        $isTupleArray = $this->check('(') && $this->tryParseType() !== null && ($this->check('[') || str_starts_with($this->tokens[$this->pos - 1]->describe(), "']"));
        $this->pos = $start;
        if ($this->check('(') && !$isTupleArray) {
            $open = $this->current();
            $args = $this->parseArgumentList();
            $init = $this->check('{') ? $this->parseObjectOrCollectionInitializer() : null;

            return (new NewExpr(null, $args, $init))->at($token)->argumentsAt($open);
        }

        $type = $this->parseType();

        if (str_starts_with($type->name, '[') && $this->check('{')) {
            return (new ArrayCreationExpr($type->args[0], [], $this->parseArrayInitializer(), strlen($type->name) - 1))->at($token);
        }
        if (str_starts_with($type->name, '[') && !$this->check('[')) {
            throw $this->error('Array creation must have array size or array initializer', $this->current(), 'SP1586');
        }
        if ($this->check('[')) {
            $this->advance();
            $sizes = [$this->parseExpression()];
            while ($this->accept(',')) {
                $sizes[] = $this->parseExpression();
            }
            $this->expect(']');
            // new int[2][]: two arrays of int.
            $ranks = $this->parseRanks();
            // new int[3][0]: after the sizes, brackets are ranks only; C# reads no index there (CS0178).
            if ($this->check('[')) {
                throw $this->error("Invalid rank specifier: expected ',' or ']'", $this->peek(1), 'SP0178');
            }
            $element = $this->arrayOf($type, $ranks, $token);
            $brace = $this->current();
            $elements = $this->check('{') ? $this->parseArrayInitializer() : null;
            $array = (new ArrayCreationExpr($element, $sizes, $elements, count($sizes)))->at($token);
            [$array->braceLine, $array->braceColumn] = [$brace->line, $brace->column];

            return $array;
        }

        $open = $this->current();
        $hasArgs = $this->check('(');
        $args = $hasArgs ? $this->parseArgumentList() : [];
        $init = $this->check('{') ? $this->parseObjectOrCollectionInitializer() : null;
        if (!$hasArgs && $init === null) {
            throw $this->error('A new expression requires (), [] or {} after the type', $this->current());
        }
        $new = (new NewExpr($type, $args, $init))->at($token);

        return $hasArgs ? $new->argumentsAt($open) : $new;
    }

    /** new { Id = 1, name, user.Email }: a property name is given, or taken from a name or member access. */
    private function parseAnonymousObject(Token $new): AnonymousObjectExpr
    {
        $this->expect('{');
        $names = [];
        $values = [];
        $starts = [];
        while (!$this->check('}')) {
            $token = $this->current();
            $starts[] = [$token->line, $token->column];
            if ($token->isIdentifier() && $this->peek(1)->is('=')) {
                $this->advance();
                $this->advance();
                $name = $token->text();
                $value = $this->parseExpression();
            } else {
                $value = $this->parseExpression();
                $name = match (true) {
                    $value instanceof NameExpr && $value->typeArgs === [] => $value->name,
                    $value instanceof MemberAccessExpr => $value->name,
                    default => throw $this->error('Invalid anonymous type member declarator. Anonymous type members must be declared with a member assignment, simple name or member access.', $token, 'SP0746'),
                };
            }
            if (in_array($name, $names, true)) {
                throw $this->error('An anonymous type cannot have multiple properties with the same name', $token, 'SP0833');
            }
            $names[] = $name;
            $values[] = $value;
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect('}');

        $anonymous = (new AnonymousObjectExpr($names, $values))->at($new);
        $anonymous->starts = $starts;

        return $anonymous;
    }

    private function parseVariableInitializer(): Expr
    {
        if ($this->check('{')) {
            $token = $this->current();

            return (new ArrayCreationExpr(null, [], $this->parseArrayInitializer()))->at($token);
        }

        return $this->parseExpression();
    }

    /** @return list<Expr> */
    private function parseArrayInitializer(): array
    {
        $this->expect('{');
        $elements = [];
        while (!$this->check('}')) {
            if ($this->check('{')) {
                $token = $this->current();
                $elements[] = (new ArrayCreationExpr(null, [], $this->parseArrayInitializer(), null, true))->at($token);
            } else {
                $elements[] = $this->parseExpression();
            }
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect('}');

        return $elements;
    }

    /**
     * The { ... } of an object or collection initializer, item by item: "Name = value", "Name = { ... }" (a nested
     * initializer), "[key] = value" (an index initializer), "{ key, value }" (an Add with several arguments) or a plain
     * element (an Add). Mixing member and element items is SP0747, reported by the emitter.
     */
    private function parseObjectOrCollectionInitializer(): Initializer
    {
        $start = $this->expect('{');
        $items = [];
        while (!$this->check('}')) {
            $token = $this->current();
            if ($token->isIdentifier() && $this->peek(1)->is('=')) {
                $this->advance();
                $this->advance();
                if ($this->check('{')) {
                    $items[] = (new InitializerItem('member', $token->text(), null, [], $this->parseObjectOrCollectionInitializer()))->at($token);
                } else {
                    $items[] = (new InitializerItem('member', $token->text(), null, [$this->parseExpression()]))->at($token);
                }
            } elseif ($token->is('[')) {
                $this->advance();
                $key = $this->parseExpression();
                $this->expect(']');
                $this->expect('=');
                $items[] = (new InitializerItem('index', null, $key, [$this->parseExpression()]))->at($token);
            } elseif ($token->is('{')) {
                $this->advance();
                $items[] = (new InitializerItem('pair', null, null, $this->parseExpressionList('}')))->at($token);
            } else {
                $items[] = (new InitializerItem('element', null, null, [$this->parseExpression()]))->at($token);
            }
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect('}');

        return (new Initializer($items))->at($start);
    }

    /** @return list<Expr> */
    private function parseExpressionList(string $close): array
    {
        $items = [];
        while (!$this->check($close)) {
            $items[] = $this->parseExpression();
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect($close);

        return $items;
    }

    /** nameof(System.Collections.Generic.List<>): the name, with object for each type argument (its name is "List"). */
    private function unboundName(TypeRef $type): Expr
    {
        $parts = explode('.', $type->name);
        $last = array_pop($parts);
        $target = null;
        foreach ($parts as $part) {
            $target = $target === null ? (new NameExpr($part, []))->at($type) : (new MemberAccessExpr($target, $part, false, []))->at($type);
        }

        return $target === null ? (new NameExpr($last, $type->args))->at($type) : (new MemberAccessExpr($target, $last, false, $type->args))->at($type);
    }
}
