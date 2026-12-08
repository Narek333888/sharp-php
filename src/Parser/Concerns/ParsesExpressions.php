<?php

declare(strict_types=1);

namespace SharpPhp\Parser\Concerns;

use SharpPhp\Lexer\Token;
use SharpPhp\Lexer\TokenType;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\AsExpr;
use SharpPhp\Syntax\AssignExpr;
use SharpPhp\Syntax\AwaitExpr;
use SharpPhp\Syntax\BinaryExpr;
use SharpPhp\Syntax\Block;
use SharpPhp\Syntax\CastExpr;
use SharpPhp\Syntax\ConditionalExpr;
use SharpPhp\Syntax\DeclarationExpr;
use SharpPhp\Syntax\ElementAccessExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\IsPatternExpr;
use SharpPhp\Syntax\LambdaExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\Parameter;
use SharpPhp\Syntax\RangeExpr;
use SharpPhp\Syntax\RefExpr;
use SharpPhp\Syntax\SwitchArm;
use SharpPhp\Syntax\SwitchExpr;
use SharpPhp\Syntax\ThrowExpr;
use SharpPhp\Syntax\UnaryExpr;
use SharpPhp\Syntax\WithExpr;

/**
 * Expressions down to their operands: assignments, lambdas and anonymous methods, the conditional, ?? and binary
 * operators by C#'s precedence, switch and with expressions, ranges, unary operators, casts and await, and the postfix
 * operators (member access, invocation with its argument list, element access, ++, -- and !).
 *
 * @internal part of {@see \SharpPhp\Parser\Parser}
 */
trait ParsesExpressions
{
    private const ASSIGNMENT_OPERATORS = ['=', '+=', '-=', '*=', '/=', '%=', '&=', '|=', '^=', '<<=', '??='];

    public function parseExpression(): Expr
    {
        $token = $this->current();

        if ($token->is('throw')) {
            $this->advance();

            return (new ThrowExpr($this->parseExpression()))->at($token);
        }

        if ($token->is('ref')) {
            $this->advance();

            return (new RefExpr($this->parseConditional()))->at($token);
        }
        if ($this->isLambdaStart()) {
            return $this->parseLambda();
        }
        if ($token->isIdentifier('from') && $this->isQueryStart()) {
            return $this->parseQuery();
        }

        $left = $this->parseConditional();

        $operator = $this->assignmentOperator();
        if ($operator !== null) {
            $opToken = $this->current();
            $this->advance();
            for ($i = 2; $i < strlen($operator) && str_starts_with($operator, '>>'); $i++) {
                $this->advance();
            }
            $value = $this->parseExpression();

            return (new AssignExpr($operator, $left, $value))->at($opToken);
        }

        return $left;
    }

    private function assignmentOperator(): ?string
    {
        $token = $this->current();
        if ($token->type !== TokenType::Punct) {
            return null;
        }
        if (in_array($token->value, self::ASSIGNMENT_OPERATORS, true)) {
            return $token->value;
        }
        if ($token->value === '>' && $this->peek(1)->is('>=') && $token->touches($this->peek(1))) {
            return '>>=';
        }
        if ($token->value === '>' && $this->peek(1)->is('>') && $token->touches($this->peek(1)) && $this->peek(2)->is('>=') && $this->peek(1)->touches($this->peek(2))) {
            return '>>>=';
        }

        return null;
    }

    /**
     * Whether a lambda starts at the current token, looking ahead only: a name or a balanced "( ... )" followed by
     * "=>", after an optional static and async (async x => ..., static (a, b) => ...).
     */
    private function isLambdaStart(): bool
    {
        $i = $this->current()->is('static') ? 1 : 0;
        // async x => ..., async (a, b) => ... ("async => ..." is a lambda whose parameter is named async)
        if ($this->peek($i)->isIdentifier('async') && !$this->peek($i + 1)->is('=>')) {
            $i++;
        }
        $token = $this->peek($i);

        if ($token->isIdentifier() && $this->peek($i + 1)->is('=>')) {
            return true;
        }
        if ($token->is('(')) {
            $depth = 0;
            for ($j = $i; ; $j++) {
                $t = $this->peek($j);
                if ($t->type === TokenType::EndOfFile) {
                    return false;
                }
                if ($t->is('(')) {
                    $depth++;
                } elseif ($t->is(')')) {
                    $depth--;
                    if ($depth === 0) {
                        return $this->peek($j + 1)->is('=>');
                    }
                }
            }
        }

        return false;
    }

    /**
     * A lambda: optional static and async, one bare parameter (x => ...) or a parenthesized list of implicitly typed
     * (a, b) and explicitly typed (int a, ref int b) parameters, then a block or an expression body. The body of an
     * async lambda is parsed as async code, where await is an operator.
     */
    private function parseLambda(): LambdaExpr
    {
        $start = $this->current();
        $isStatic = $this->accept('static') !== null;
        $isAsync = false;
        if ($this->current()->isIdentifier('async') && !$this->peek(1)->is('=>')) {
            $this->advance();
            $isAsync = true;
        }
        $params = [];

        if ($this->current()->isIdentifier()) {
            $name = $this->advance();
            $params[] = (new Parameter($name->text(), null, null, null))->at($name);
        } else {
            $this->expect('(');
            while (!$this->check(')')) {
                $paramStart = $this->current();
                $modifier = null;
                if ($this->check('ref') || $this->check('out') || $this->check('in') || $this->check('params')) {
                    $modifier = $this->advance()->text();
                }
                if ($modifier !== 'params' && $this->current()->isIdentifier() && ($this->peek(1)->is(',') || $this->peek(1)->is(')'))) {
                    $params[] = (new Parameter($this->advance()->text(), null, null, $modifier))->at($paramStart);
                } else {
                    $type = $this->parseType();
                    $name = $this->expectIdentifier('parameter name');
                    $default = $this->accept('=') ? $this->parseExpression() : null;
                    $params[] = (new Parameter($name->text(), $type, $default, $modifier))->at($paramStart);
                }
                if (!$this->accept(',')) {
                    break;
                }
            }
            $this->expect(')');
            // (a, int b): C# reports each parameter without a type.
            $implicit = array_filter($params, static fn(Parameter $p): bool => $p->type === null);
            if ($implicit !== [] && count($implicit) < count($params)) {
                throw $this->errorAt('Inconsistent lambda parameter usage; parameter types must be all explicit or all implicit', reset($implicit), 'SP0748');
            }
        }

        $arrow = $this->expect('=>');
        $body = $this->inAsyncContext($isAsync, fn(): Block|Expr => $this->check('{') ? $this->parseBlock() : $this->parseExpression());
        $lambda = (new LambdaExpr($params, $body, $isStatic, $isAsync))->at($start);
        [$lambda->arrowLine, $lambda->arrowColumn] = [$arrow->line, $arrow->column];

        return $lambda;
    }

    /** delegate (int x) { ... }: a lambda; without a parameter list it takes whatever the delegate passes. */
    private function parseAnonymousMethod(Token $start, bool $isAsync): LambdaExpr
    {
        $this->expect('delegate');
        $anyParameters = !$this->check('(');
        $params = $anyParameters ? [] : $this->parseParameterList();
        $body = $this->inAsyncContext($isAsync, fn(): Block => $this->parseBlock());

        return (new LambdaExpr($params, $body, false, $isAsync, $anyParameters))->at($start);
    }

    private function parseConditional(): Expr
    {
        $condition = $this->parseCoalesce();
        if (!$this->check('?')) {
            return $condition;
        }
        $token = $this->advance();
        $then = $this->parseExpression();
        $this->expect(':');
        $else = $this->parseExpression();

        return (new ConditionalExpr($condition, $then, $else))->at($token);
    }

    private function parseCoalesce(): Expr
    {
        $left = $this->parseBinary(0);
        if (!$this->check('??')) {
            return $left;
        }
        $token = $this->advance();
        if ($this->check('throw')) {
            $throwToken = $this->advance();
            $right = (new ThrowExpr($this->parseExpression()))->at($throwToken);
        } else {
            $right = $this->parseCoalesce();
        }

        return (new BinaryExpr('??', $left, $right))->at($token);
    }

    /**
     * Binary operators by C# precedence level (lowest first).
     */
    private function parseBinary(int $level): Expr
    {
        if ($level > 9) {
            return $this->parseSwitchLevel();
        }

        $left = $this->parseBinary($level + 1);

        while (true) {
            $token = $this->current();
            $operator = $this->binaryOperatorAt($level);
            if ($operator === null) {
                return $left;
            }

            if ($operator === 'is') {
                $this->advance();
                $left = (new IsPatternExpr($left, $this->parsePattern()))->at($token);
                continue;
            }
            if ($operator === 'as') {
                $this->advance();
                $left = (new AsExpr($left, $this->parseType()))->at($token);
                continue;
            }

            $this->advance();
            for ($i = 1; $i < strlen($operator) && str_starts_with($operator, '>>'); $i++) {
                $this->advance();
            }
            $right = $this->parseBinary($level + 1);
            $left = (new BinaryExpr($operator, $left, $right))->at($token);
        }
    }

    /**
     * The binary operator at the current token for precedence $level (0 is ||, 9 is * / %), or null; is and as belong
     * to level 6 with the relational operators. The lexer never produces ">>": two touching '>' tokens are the shift
     * (level 7), and a '>' touching ">=" (the start of ">>=") is not a relational operator.
     */
    private function binaryOperatorAt(int $level): ?string
    {
        $token = $this->current();
        $value = $token->value;

        if ($token->type === TokenType::Keyword) {
            return $level === 6 && ($value === 'is' || $value === 'as') ? $value : null;
        }
        if ($token->type !== TokenType::Punct) {
            return null;
        }

        $isShiftRight = $value === '>' && $this->peek(1)->is('>') && $token->touches($this->peek(1));
        $isUnsignedShift = $isShiftRight && $this->peek(2)->is('>') && $this->peek(1)->touches($this->peek(2));
        // ">>=" and ">>>=" are assignments.
        $isShiftAssign = $value === '>' && (($this->peek(1)->is('>=') && $token->touches($this->peek(1)))
            || ($isShiftRight && $this->peek(2)->is('>=') && $this->peek(1)->touches($this->peek(2))));

        return match ($level) {
            0 => $value === '||' ? $value : null,
            1 => $value === '&&' ? $value : null,
            2 => $value === '|' ? $value : null,
            3 => $value === '^' ? $value : null,
            4 => $value === '&' ? $value : null,
            5 => in_array($value, ['==', '!='], true) ? $value : null,
            6 => in_array($value, ['<', '<=', '>='], true) || ($value === '>' && !$isShiftRight && !$isShiftAssign) ? $value : null,
            7 => $value === '<<' ? $value : ($isShiftRight && !$isShiftAssign ? ($isUnsignedShift ? '>>>' : '>>') : null),
            8 => in_array($value, ['+', '-'], true) ? $value : null,
            9 => in_array($value, ['*', '/', '%'], true) ? $value : null,
            default => null,
        };
    }

    /**
     * A unary expression followed by any number of switch expressions (x switch { ... }) and with expressions of
     * records (p with { X = 1 }), which bind tighter than any binary operator. Each item of a with initializer must be
     * "Name = value" (SP0131).
     */
    private function parseSwitchLevel(): Expr
    {
        $expr = $this->parseUnary();
        while (true) {
            if ($this->check('switch')) {
                $expr = $this->parseSwitchExpression($expr);
            } elseif ($this->current()->isIdentifier('with') && $this->peek(1)->is('{')) {
                $token = $this->advance();
                $initializer = $this->parseObjectOrCollectionInitializer();
                foreach ($initializer->items as $item) {
                    if ($item->kind !== 'member') {
                        throw $this->error("Invalid 'with' member: expected 'Name = value'", $this->tokens[$this->pos - 1], 'SP0131');
                    }
                }
                $expr = (new WithExpr($expr, $initializer))->at($token);
            } else {
                return $expr;
            }
        }
    }

    /**
     * The arms of "subject switch { pattern when guard => value, ... }" after the subject: comma-separated, each with
     * an optional when guard, and an optional trailing comma.
     */
    private function parseSwitchExpression(Expr $subject): SwitchExpr
    {
        $token = $this->advance();
        $this->expect('{');
        $arms = [];
        while (!$this->check('}')) {
            $armStart = $this->current();
            $pattern = $this->parsePattern();
            $when = null;
            if ($this->current()->isIdentifier('when')) {
                $this->advance();
                $when = $this->parseExpression();
            }
            $this->expect('=>');
            $arms[] = (new SwitchArm($pattern, $when, $this->parseExpression()))->at($armStart);
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect('}');

        return (new SwitchExpr($subject, $arms))->at($token);
    }

    /** A unary expression, or a range of them: 1..^1, ..2, 3.. */
    private function parseUnary(): Expr
    {
        $token = $this->current();
        $start = $token->is('..') ? null : $this->parseOperand();
        if ($this->accept('..') === null) {
            return $start ?? throw new \LogicException('A range has ..');
        }
        $next = $this->current();
        $ends = $next->type === TokenType::EndOfFile || ($next->type === TokenType::Punct && in_array($next->value, [']', ')', ',', ';', '}', ':', '?', '??', '=', '==', '!='], true));

        return (new RangeExpr($start, $ends ? null : $this->parseOperand()))->at($token);
    }

    /**
     * A unary expression: a prefix operator (+ - ! ~ ++ --), a cast ((int)x, when isCast() says so) or await, which is
     * SP4033 outside async code; otherwise a primary expression with its postfix operators.
     */
    private function parseOperand(): Expr
    {
        $token = $this->current();

        if ($token->type === TokenType::Punct) {
            if (in_array($token->value, ['+', '-', '!', '~', '++', '--', '^'], true)) {
                $this->advance();

                return (new UnaryExpr($token->text(), $this->parseOperand(), false))->at($token);
            }
            if ($token->value === '(' && $this->isCast()) {
                $this->advance();
                $type = $this->parseType();
                $this->expect(')');

                return (new CastExpr($type, $this->parseOperand()))->at($token);
            }
        }
        if ($token->isIdentifier('async') && $this->peek(1)->is('delegate')) {
            $this->advance();

            return $this->parsePostfix($this->parseAnonymousMethod($token, true));
        }
        if ($token->isIdentifier('await') && $this->startsAwaitOperand($this->peek(1))) {
            if (!$this->inAsync) {
                throw $this->error("The 'await' operator can only be used within an async method. Consider marking this method with the 'async' modifier and changing its return type to 'Task'.", $token, 'SP4033');
            }
            $this->advance();

            return (new AwaitExpr($this->parseOperand()))->at($token);
        }

        return $this->parsePostfix($this->parsePrimary());
    }

    /**
     * After "await": the start of its operand. Outside async code "await" may still be a name
     * (await(x), await.Run(), var await = 1;), so only an operand that cannot follow a name counts.
     */
    private function startsAwaitOperand(Token $next): bool
    {
        if ($this->inAsync) {
            return !$next->is(';') && !$next->is(')') && !$next->is(',') && !$next->is('=') && !$next->is('.')
                && !$next->is(']') && !$next->is('}') && !$next->is('=>') && $next->type !== TokenType::EndOfFile;
        }

        return $next->isIdentifier() || $next->is('new') || $next->is('this') || $next->is('base');
    }

    /**
     * Whether the "(" at the current token starts a cast, looking ahead only, by C#'s rule: the parentheses hold a type
     * and the next token can start an operand (a name, a literal, "(", "!", "~", this, new, typeof ...). After a
     * predefined type ((int), (string[])) a keyword type or + - ++ -- may follow too: "(long)int.MaxValue" and
     * "(int)-x" are casts, "(a)-b" is a subtraction.
     */
    private function isCast(): bool
    {
        $start = $this->pos;
        $this->advance(); // (
        $type = $this->tryParseType();
        if ($type === null || !$this->check(')')) {
            $this->pos = $start;

            return false;
        }
        $this->advance(); // )
        $next = $this->current();
        $this->pos = $start;

        $base = $type;
        while ($base->name === '[]') {
            $base = $base->args[0];
        }
        $isKeyword = in_array($base->name, self::PREDEFINED_TYPES, true);

        if ($next->type === TokenType::Identifier || $next->type === TokenType::Int || $next->type === TokenType::Float
            || $next->type === TokenType::String || $next->type === TokenType::Char || $next->type === TokenType::InterpolatedString) {
            return true;
        }
        if ($next->type === TokenType::Keyword && in_array($next->value, ['this', 'base', 'new', 'typeof', 'default', 'true', 'false', 'null', 'sizeof', 'checked'], true)) {
            return true;
        }
        if ($next->is('(') || $next->is('!') || $next->is('~')) {
            return true;
        }
        if ($isKeyword && $next->type === TokenType::Keyword && in_array($next->value, self::PREDEFINED_TYPES, true)) {
            return true;
        }

        return $isKeyword && ($next->is('-') || $next->is('+') || $next->is('++') || $next->is('--'));
    }

    /**
     * The postfix operators after a primary expression, as many as follow: member access (. and ?.) with optional type
     * arguments, invocation, element access ([i], and ?[i] when the '?' touches the '['), x++ and x--, and the
     * null-forgiving x!, which is dropped.
     */
    private function parsePostfix(Expr $expr): Expr
    {
        while (true) {
            $token = $this->current();
            if ($token->type !== TokenType::Punct) {
                return $expr;
            }

            switch ($token->value) {
                case '.':
                case '?.':
                    $this->advance();
                    $name = $this->expectIdentifier('member name');
                    $typeArgs = $this->tryParseGenericArgumentsInExpression();
                    $expr = (new MemberAccessExpr($expr, $name->text(), $token->text() === '?.', $typeArgs))->at($name);
                    if ($token->text() === '?.') {
                        [$expr->dotLine, $expr->dotColumn] = [$token->line, $token->column + 1];
                    }
                    break;
                case '(':
                    $expr = (new InvocationExpr($expr, $this->parseArgumentList()))->at($token);
                    break;
                case '[':
                    $this->advance();
                    $expr = (new ElementAccessExpr($expr, $this->parseIndexes(), false))->at($token);
                    break;
                case '?':
                    if ($this->peek(1)->is('[') && $token->touches($this->peek(1))) {
                        $this->advance();
                        $this->advance();
                        $expr = (new ElementAccessExpr($expr, $this->parseIndexes(), true))->at($token);
                        break;
                    }

                    return $expr;
                case '++':
                case '--':
                    $this->advance();
                    $expr = (new UnaryExpr($token->text(), $expr, true))->at($token);
                    break;
                case '!':
                    // null-forgiving operator: x!
                    $this->advance();
                    break;
                default:
                    return $expr;
            }
        }
    }

    /**
     * The indexes of an element access, after "[": expressions, ^n from the end and ranges (1..^1).
     *
     * @return list<Expr>
     */
    private function parseIndexes(): array
    {
        $indexes = [];
        while (!$this->check(']')) {
            $token = $this->current();
            $indexes[] = $this->parseExpression();
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect(']');

        return $indexes;
    }

    /** @return list<Argument> */
    private function parseArgumentList(): array
    {
        $this->expect('(');
        $args = [];
        while (!$this->check(')')) {
            $start = $this->current();
            $name = null;
            if ($start->isIdentifier() && $this->peek(1)->is(':')) {
                $name = $this->advance()->text();
                $this->advance();
            }
            $modifier = null;
            if ($this->check('ref') || $this->check('out') || $this->check('in')) {
                $modifier = $this->advance()->text();
            }

            $value = null;
            if ($modifier === 'out') {
                $declStart = $this->current();
                if ($declStart->isIdentifier('var') && $this->peek(1)->isIdentifier()) {
                    $this->advance();
                    $variable = $this->advance();
                    $value = (new DeclarationExpr(null, $variable->text()))->at($declStart)->named($variable);
                } else {
                    $save = $this->pos;
                    $type = $this->tryParseType();
                    if ($type !== null && $this->current()->isIdentifier() && ($this->peek(1)->is(',') || $this->peek(1)->is(')'))) {
                        $variable = $this->advance();
                        $value = (new DeclarationExpr($type, $variable->text()))->at($declStart)->named($variable);
                    } else {
                        $this->pos = $save;
                    }
                }
            }
            $value ??= $this->parseExpression();
            $last = $this->tokens[$this->pos - 1];
            $text = substr($this->file->text, $start->offset, $last->offset + $last->length - $start->offset);

            $args[] = (new Argument($name, $modifier, $value, $text))->at($start);
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect(')');

        return $args;
    }
}
