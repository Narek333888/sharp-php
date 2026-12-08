<?php

declare(strict_types=1);

namespace SharpPhp\Parser\Concerns;

use SharpPhp\Lexer\Token;
use SharpPhp\Lexer\TokenType;
use SharpPhp\Syntax\Block;
use SharpPhp\Syntax\BreakStmt;
use SharpPhp\Syntax\CatchClause;
use SharpPhp\Syntax\CheckedStmt;
use SharpPhp\Syntax\ContinueStmt;
use SharpPhp\Syntax\DoStmt;
use SharpPhp\Syntax\EmptyStmt;
use SharpPhp\Syntax\ExprStmt;
use SharpPhp\Syntax\ForeachStmt;
use SharpPhp\Syntax\ForStmt;
use SharpPhp\Syntax\GotoStmt;
use SharpPhp\Syntax\IfStmt;
use SharpPhp\Syntax\LabelStmt;
use SharpPhp\Syntax\LocalDecl;
use SharpPhp\Syntax\LockStmt;
use SharpPhp\Syntax\ReturnStmt;
use SharpPhp\Syntax\Stmt;
use SharpPhp\Syntax\SwitchLabel;
use SharpPhp\Syntax\SwitchSection;
use SharpPhp\Syntax\SwitchStmt;
use SharpPhp\Syntax\ThrowStmt;
use SharpPhp\Syntax\TryStmt;
use SharpPhp\Syntax\TupleExpr;
use SharpPhp\Syntax\UsingStmt;
use SharpPhp\Syntax\VarDeclarator;
use SharpPhp\Syntax\WhileStmt;
use SharpPhp\Syntax\YieldStmt;

/**
 * Statements: blocks, the statements a keyword starts (if, while, do, for, foreach, switch, try, using, lock,
 * goto, return ...), labeled statements, yield, local declarations and expression statements. A "using var" declaration
 * becomes a using statement over the rest of its block.
 *
 * @internal part of {@see \SharpPhp\Parser\Parser}
 */
trait ParsesStatements
{
    public function parseBlock(): Block
    {
        $start = $this->expect('{');
        $statements = [];
        while (!$this->check('}')) {
            if ($this->atEnd()) {
                throw $this->error("'}' expected", $this->current());
            }
            $statements[] = $this->parseStatement();
        }
        $this->expect('}');

        return (new Block($this->withUsingDeclarations($statements)))->at($start);
    }

    /**
     * One statement: a block, an empty statement, a statement a keyword starts (see parseKeywordStatement()), a labeled
     * statement, yield return or yield break, await foreach or await using, a local function, a local declaration, or
     * else an expression statement.
     */
    public function parseStatement(): Stmt
    {
        $token = $this->current();

        if ($token->type === TokenType::Punct) {
            if ($token->value === '{') {
                return $this->parseBlock();
            }
            if ($token->value === ';') {
                $this->advance();

                return (new EmptyStmt())->at($token);
            }
        }

        if ($token->type === TokenType::Keyword) {
            $statement = $this->parseKeywordStatement($token);
            if ($statement !== null) {
                return $statement;
            }
        }

        if ($token->isIdentifier() && $this->peek(1)->is(':') && !$this->peek(2)->is(':')) {
            $this->advance();
            $this->advance();

            return (new LabelStmt($token->text(), $this->check('}') ? (new EmptyStmt())->at($token) : $this->parseStatement()))->at($token);
        }
        if ($token->isIdentifier('yield') && ($this->peek(1)->is('return') || $this->peek(1)->is('break'))) {
            return $this->parseYield();
        }
        if ($token->isIdentifier('await') && ($this->peek(1)->is('foreach') || $this->peek(1)->is('using'))) {
            return $this->parseAwaitStatement();
        }
        $function = $this->tryParseLocalFunction();
        if ($function !== null) {
            return $function;
        }

        $declaration = $this->tryParseLocalDeclaration();
        if ($declaration !== null) {
            $this->expect(';');

            return $declaration;
        }

        $expr = $this->parseExpression();
        $this->expect(';');

        return (new ExprStmt($expr))->at($token);
    }

    /**
     * The statement the keyword $token starts (if, while, do, for, foreach, switch, return, break, continue, throw,
     * try, const, using, lock, goto, checked and unchecked blocks), or null for a keyword that starts an expression
     * statement or a declaration instead (new, this, int, checked(x) ...). unsafe and fixed statements are SP1010.
     */
    private function parseKeywordStatement(Token $token): ?Stmt
    {
        switch ($token->value) {
            case 'if':
                return $this->parseIf();
            case 'while':
                return $this->parseWhile();
            case 'do':
                return $this->parseDo();
            case 'for':
                return $this->parseFor();
            case 'foreach':
                return $this->parseForeach();
            case 'switch':
                return $this->parseSwitchStatement();
            case 'return':
                $this->advance();
                $value = $this->check(';') ? null : $this->parseExpression();
                $this->expect(';');

                return (new ReturnStmt($value))->at($token);
            case 'break':
                $this->advance();
                $this->expect(';');

                return (new BreakStmt())->at($token);
            case 'continue':
                $this->advance();
                $this->expect(';');

                return (new ContinueStmt())->at($token);
            case 'throw':
                $this->advance();
                $value = $this->check(';') ? null : $this->parseExpression();
                $this->expect(';');

                return (new ThrowStmt($value))->at($token);
            case 'try':
                return $this->parseTry();
            case 'const':
                return $this->parseLocalConstant();
            case 'using':
                return $this->parseUsingStatement();
            case 'lock':
                return $this->parseLock();
            case 'goto':
                return $this->parseGoto();
            case 'checked':
            case 'unchecked':
                if (!$this->peek(1)->is('{')) {
                    return null;
                }
                $this->advance();

                return (new CheckedStmt($token->value === 'checked', $this->parseBlock()))->at($token);
            case 'unsafe':
            case 'fixed':
                throw $this->error("'{$token->text()}' statements are not supported", $token, 'SP1010');
            case 'else':
                throw $this->error("Unexpected 'else' without matching 'if'", $token);
        }

        return null;
    }

    /** while (condition) body */
    private function parseWhile(): WhileStmt
    {
        $token = $this->advance();
        $this->expect('(');
        $condition = $this->parseExpression();
        $this->expect(')');

        return (new WhileStmt($condition, $this->parseEmbeddedStatement()))->at($token);
    }

    /** do body while (condition); */
    private function parseDo(): DoStmt
    {
        $token = $this->advance();
        $body = $this->parseEmbeddedStatement();
        $this->expect('while');
        $this->expect('(');
        $condition = $this->parseExpression();
        $this->expect(')');
        $this->expect(';');

        return (new DoStmt($body, $condition))->at($token);
    }

    /** const int Max = 10, Min = 0;  local constants. */
    private function parseLocalConstant(): LocalDecl
    {
        $token = $this->advance();
        $type = $this->parseType();
        $declarators = $this->parseDeclarators();
        $this->expect(';');

        return (new LocalDecl($type, $declarators, true))->at($token);
    }

    /** yield return value; or yield break; of an iterator. */
    private function parseYield(): YieldStmt
    {
        $token = $this->advance();
        if ($this->advance()->value === 'break') {
            $this->expect(';');

            return (new YieldStmt(null))->at($token);
        }
        $value = $this->parseExpression();
        $this->expect(';');

        return (new YieldStmt($value))->at($token);
    }

    /** await foreach (...) and await using ...: asynchronous iteration and disposal, only in async code (SP4033). */
    private function parseAwaitStatement(): ForeachStmt|UsingStmt
    {
        $token = $this->current();
        if (!$this->inAsync) {
            throw $this->error("The 'await' operator can only be used within an async method. Consider marking this method with the 'async' modifier and changing its return type to 'Task'.", $token, 'SP4033');
        }
        $this->advance();
        $statement = $this->check('foreach') ? $this->parseForeach() : $this->parseUsingStatement();
        $statement->isAwait = true;

        return $statement;
    }

    /** Statement used as a body of if/while/for; a bare declaration is not allowed there. */
    private function parseEmbeddedStatement(): Stmt
    {
        return $this->parseStatement();
    }

    private function parseIf(): IfStmt
    {
        $token = $this->advance();
        $this->expect('(');
        $condition = $this->parseExpression();
        $this->expect(')');
        $then = $this->parseEmbeddedStatement();
        $else = $this->accept('else') ? $this->parseEmbeddedStatement() : null;

        return (new IfStmt($condition, $then, $else))->at($token);
    }

    /**
     * for (initializer; condition; iterators) body: the initializer is a local declaration (var i = 0, j = 10) or a
     * comma-separated list of expressions, the iterators a list of expressions, and every part may be empty (for (;;)).
     */
    private function parseFor(): ForStmt
    {
        $token = $this->advance();
        $this->expect('(');

        $declaration = null;
        $initializers = [];
        if (!$this->check(';')) {
            $declaration = $this->tryParseLocalDeclaration();
            if ($declaration === null) {
                do {
                    $initializers[] = $this->parseExpression();
                } while ($this->accept(','));
            }
        }
        $this->expect(';');
        $condition = $this->check(';') ? null : $this->parseExpression();
        $this->expect(';');
        $iterators = [];
        if (!$this->check(')')) {
            do {
                $iterators[] = $this->parseExpression();
            } while ($this->accept(','));
        }
        $this->expect(')');

        return (new ForStmt($declaration, $initializers, $condition, $iterators, $this->parseEmbeddedStatement()))->at($token);
    }

    /**
     * foreach (var x in items), foreach (string s in names) and the deconstructing foreach, with var in front
     * (var (key, value) in pairs) or not ((int a, var b) in pairs).
     */
    private function parseForeach(): ForeachStmt
    {
        $token = $this->advance();
        $this->expect('(');
        $type = null;
        $variable = null;
        $deconstruction = null;
        $name = null;

        if ($this->current()->isIdentifier('var') && $this->peek(1)->is('(')) {
            $this->advance();
            $deconstruction = $this->parseDeclaredTuple();
        } elseif ($this->check('(') && ($deconstruction = $this->tryParseForeachTuple()) !== null) {
            // foreach ((int a, string b) in pairs)
        } else {
            if ($this->current()->isIdentifier('var') && $this->peek(1)->isIdentifier()) {
                $this->advance();
            } else {
                $type = $this->parseType();
            }
            $name = $this->expectIdentifier('variable name');
            $variable = $name->text();
        }

        $this->expect('in');
        $collection = $this->parseExpression();
        $this->expect(')');

        $foreach = (new ForeachStmt($type, $variable, $deconstruction, $collection, $this->parseEmbeddedStatement()))->at($token);

        return $name !== null ? $foreach->named($name) : $foreach;
    }

    /** (int a, var b) in a foreach; null, with the position restored, when it is the type of one variable. */
    private function tryParseForeachTuple(): ?TupleExpr
    {
        $start = $this->pos;
        $at = $this->advance();
        $tuple = $this->parseTuple($this->parseTupleElement(), $at);
        if ($tuple instanceof TupleExpr && $this->check('in')) {
            return $tuple;
        }
        $this->pos = $start;

        return null;
    }

    /**
     * switch (subject) { case pattern when guard: ... default: ... }: sections of one or more labels, each a pattern
     * with an optional when guard or default, and the statements up to the next label (default counts as a label only
     * before ':'). A "using var" declaration lasts to the end of its section.
     */
    private function parseSwitchStatement(): SwitchStmt
    {
        $token = $this->advance();
        $open = $this->expect('(');
        // switch (a, b) { ... }: a tuple.
        $element = $this->parseTupleElement();
        if ($element->name !== null || $this->check(',')) {
            $subject = $this->parseTuple($element, $open);
        } else {
            $subject = $element->value;
            $this->expect(')');
        }
        $this->expect('{');

        $sections = [];
        while (!$this->check('}')) {
            $sectionStart = $this->current();
            $labels = [];
            while ($this->check('case') || ($this->check('default') && $this->peek(1)->is(':'))) {
                $labelToken = $this->advance();
                if ($labelToken->value === 'default') {
                    $colon = $this->expect(':');
                    $labels[] = (new SwitchLabel(null, null))->at($labelToken)->written($this->textBetween($labelToken, $colon));
                    continue;
                }
                $pattern = $this->parsePattern();
                $when = null;
                if ($this->current()->isIdentifier('when')) {
                    $this->advance();
                    $when = $this->parseExpression();
                }
                $colon = $this->expect(':');
                $labels[] = (new SwitchLabel($pattern, $when))->at($labelToken)->written($this->textBetween($labelToken, $colon));
            }
            if ($labels === []) {
                throw $this->error("'case' or 'default' expected", $this->current());
            }
            $statements = [];
            while (!$this->check('case') && !($this->check('default') && $this->peek(1)->is(':')) && !$this->check('}')) {
                if ($this->atEnd()) {
                    throw $this->error("'}' expected", $this->current());
                }
                $statements[] = $this->parseStatement();
            }
            $sections[] = (new SwitchSection($labels, $this->withUsingDeclarations($statements)))->at($sectionStart);
        }
        $this->expect('}');

        return (new SwitchStmt($subject, $sections))->at($token);
    }

    /**
     * try { } with any number of catch clauses (catch, catch (IOException), catch (IOException e), each with an
     * optional when (filter)) and an optional finally block; a try with neither is an error ("Expected catch or
     * finally").
     */
    private function parseTry(): TryStmt
    {
        $token = $this->advance();
        $body = $this->parseBlock();
        $catches = [];
        while ($this->check('catch')) {
            $catchToken = $this->advance();
            $type = null;
            $variable = null;
            $name = null;
            if ($this->accept('(')) {
                $type = $this->parseType();
                if ($this->current()->isIdentifier()) {
                    $name = $this->advance();
                    $variable = $name->text();
                }
                $this->expect(')');
            }
            $when = null;
            if ($this->current()->isIdentifier('when')) {
                $this->advance();
                $this->expect('(');
                $when = $this->parseExpression();
                $this->expect(')');
            }
            $catch = (new CatchClause($type, $variable, $this->parseBlock(), $when))->at($catchToken);
            $catches[] = $name !== null ? $catch->named($name) : $catch;
        }
        $finally = $this->accept('finally') ? $this->parseBlock() : null;
        if ($catches === [] && $finally === null) {
            throw $this->error('Expected catch or finally', $this->current());
        }

        return (new TryStmt($body, $catches, $finally))->at($token);
    }

    private function parseGoto(): GotoStmt
    {
        $token = $this->advance();
        if ($this->accept('default')) {
            $goto = new GotoStmt(null, null, true);
        } elseif ($this->accept('case')) {
            $goto = new GotoStmt(null, $this->parseExpression());
        } else {
            $label = $this->expectIdentifier('label');
            $goto = (new GotoStmt($label->text()))->named($label);
        }
        $this->expect(';');

        return $goto->at($token);
    }

    /** lock (gate) { ... } */
    private function parseLock(): LockStmt
    {
        $token = $this->advance();
        $this->expect('(');
        $target = $this->parseExpression();
        $this->expect(')');

        return (new LockStmt($target, $this->parseEmbeddedStatement()))->at($token);
    }

    /** using (var r = ...) statement, using (expression) statement, or "using var r = ...;". */
    private function parseUsingStatement(): UsingStmt
    {
        $token = $this->advance();
        if ($this->accept('(')) {
            $declaration = $this->tryParseLocalDeclaration();
            $expression = $declaration === null ? $this->parseExpression() : null;
            $this->expect(')');

            return (new UsingStmt($declaration, $expression, $this->parseEmbeddedStatement(), false))->at($token);
        }
        $declaration = $this->tryParseLocalDeclaration()
            ?? throw $this->error("'(' or a variable declaration expected after 'using'", $this->current());
        $this->expect(';');

        return (new UsingStmt($declaration, null, null, true))->at($token);
    }

    /**
     * "using var r = ...;" disposes r at the end of the enclosing block: the statements after it
     * become the body of the using statement.
     *
     * @param list<Stmt> $statements
     * @return list<Stmt>
     */
    private function withUsingDeclarations(array $statements): array
    {
        foreach ($statements as $i => $statement) {
            if ($statement instanceof UsingStmt && $statement->body === null) {
                $rest = $this->withUsingDeclarations(array_slice($statements, $i + 1));
                $body = (new Block($rest))->at($statement);

                $using = (new UsingStmt($statement->declaration, null, $body, true))->at($statement);
                $using->isAwait = $statement->isAwait;

                return [...array_slice($statements, 0, $i), $using];
            }
        }

        return $statements;
    }

    /**
     * A local variable declaration without its ';': "var x = 1", "int a = 1, b" or "List<string>? names = null". Null,
     * with the position restored, when the tokens do not start one: an explicit type must be followed by a name and
     * "=", ";" or ",", and "await x" in async code is an expression. A deconstruction (var (a, b) = ...) is not one: it
     * is an assignment, parsed as an expression.
     */
    private function tryParseLocalDeclaration(): ?LocalDecl
    {
        $token = $this->current();
        // "await Fail();" in async code is an expression statement, not a declaration of a type "await".
        if ($this->inAsync && $token->isIdentifier('await') && $this->startsAwaitOperand($this->peek(1))) {
            return null;
        }

        if ($token->is('ref')) {
            $start = $this->pos;
            $this->advance();
            $this->accept('readonly');
            $type = $this->current()->isIdentifier('var') && $this->peek(1)->isIdentifier() ? null : $this->tryParseType();
            if ($type === null && $this->current()->isIdentifier('var')) {
                $this->advance();
            }
            if (!$this->current()->isIdentifier() || !$this->peek(1)->is('=')) {
                $this->pos = $start;

                return null;
            }
            $declaration = (new LocalDecl($type, $this->parseDeclarators(), false))->at($token);
            $declaration->isRef = true;

            return $declaration;
        }
        if ($token->isIdentifier('var') && $this->peek(1)->isIdentifier()) {
            $this->advance();

            return (new LocalDecl(null, $this->parseDeclarators(), false))->at($token);
        }
        if ($token->isIdentifier('var') && $this->peek(1)->is('(')) {
            return null; // var (a, b) = ...: an assignment
        }

        $start = $this->pos;
        $type = $this->tryParseType();
        if ($type !== null && $this->current()->isIdentifier()) {
            $after = $this->peek(1);
            if ($after->is('=') || $after->is(';') || $after->is(',')) {
                return (new LocalDecl($type, $this->parseDeclarators(), false))->at($token);
            }
        }
        $this->pos = $start;

        return null;
    }

    /** @return list<VarDeclarator> */
    private function parseDeclarators(): array
    {
        $declarators = [];
        do {
            $name = $this->expectIdentifier('variable name');
            $init = $this->accept('=') ? $this->parseVariableInitializer() : null;
            $declarators[] = (new VarDeclarator($name->text(), $init))->at($name);
        } while ($this->accept(','));

        return $declarators;
    }
}
