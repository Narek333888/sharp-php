<?php

declare(strict_types=1);

namespace SharpPhp\Parser;

use SharpPhp\Compiler\CompileError;
use SharpPhp\Compiler\SourceFile;
use SharpPhp\Lexer\Lexer;
use SharpPhp\Lexer\Token;
use SharpPhp\Lexer\TokenType;
use SharpPhp\Parser\Concerns\ParsesDeclarations;
use SharpPhp\Parser\Concerns\ParsesExpressions;
use SharpPhp\Parser\Concerns\ParsesLocalFunctions;
use SharpPhp\Parser\Concerns\ParsesMembers;
use SharpPhp\Parser\Concerns\ParsesPatterns;
use SharpPhp\Parser\Concerns\ParsesPrimaryExpressions;
use SharpPhp\Parser\Concerns\ParsesQueries;
use SharpPhp\Parser\Concerns\ParsesStatements;
use SharpPhp\Parser\Concerns\ParsesTypes;
use SharpPhp\Syntax\CompilationUnit;
use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\NamespaceDecl;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\Stmt;
use SharpPhp\Syntax\TypeDecl;
use SharpPhp\Syntax\VarDeclarator;

/**
 * Recursive-descent parser for SharpPHP (a C# subset). One class in parts, as Roslyn's parser is: this file holds the
 * token stream, the state of the parse, errors and the entry points, and each trait of Concerns one part of the
 * grammar.
 */
final class Parser
{
    use ParsesDeclarations;
    use ParsesMembers;
    use ParsesLocalFunctions;
    use ParsesTypes;
    use ParsesStatements;
    use ParsesExpressions;
    use ParsesPrimaryExpressions;
    use ParsesQueries;
    use ParsesPatterns;

    public const PREDEFINED_TYPES = [
        'bool', 'byte', 'char', 'decimal', 'double', 'float', 'int', 'long', 'object', 'sbyte', 'short',
        'string', 'uint', 'ulong', 'ushort',
    ];

    private int $pos = 0;

    /** Parsing the body of an async method or lambda (or top-level statements), where await is an operator. */
    private bool $inAsync = false;

    /** @var list<MethodDecl> local functions parsed in the current member (they become methods of the type) */
    private array $localFunctions = [];

    /** @var list<TypeDecl> the types declared in the type being parsed */
    private array $nestedTypes = [];

    /** @var list<TypeDecl> delegate types declared inside a class: types of the namespace (C# nests them) */
    private array $hoistedTypes = [];

    /** The member being parsed is static (or top-level code): its local functions are static methods. */
    private bool $inStaticMember = false;

    /** @var list<string> the type parameters of the methods around the code being parsed (local functions get them too) */
    private array $enclosingTypeParams = [];

    /**
     * @param list<Token> $tokens
     */
    public function __construct(
        private readonly SourceFile $file,
        private readonly array $tokens,
    ) {
    }

    public static function parseFile(SourceFile $file): CompilationUnit
    {
        return (new self($file, Lexer::tokenize($file)))->parseCompilationUnit();
    }

    public function parseCompilationUnit(): CompilationUnit
    {
        $start = $this->current();
        $usings = $this->parseUsings();
        $namespaces = [];
        $globalTypes = [];
        $topLevel = [];
        $topLevelFunctions = [];

        while (!$this->atEnd()) {
            if ($this->check('[') && $this->peek(1)->isIdentifier() && in_array($this->peek(1)->text(), ['assembly', 'module'], true) && $this->peek(2)->is(':')) {
                $this->skipBalanced();
                continue;
            }
            if ($this->check('namespace')) {
                $nsToken = $this->advance();
                $name = $this->parseQualifiedName();

                if ($this->accept(';')) {
                    $nsUsings = $this->parseUsings();
                    $types = [];
                    while (!$this->atEnd()) {
                        $types[] = $this->parseTypeDecl();
                        array_push($types, ...$this->takeHoistedTypes());
                    }
                    $namespaces[] = (new NamespaceDecl($name, $nsUsings, $types))->at($nsToken);
                    continue;
                }

                $this->expect('{');
                $nsUsings = $this->parseUsings();
                $types = [];
                while (!$this->check('}') && !$this->atEnd()) {
                    if ($this->check('namespace')) {
                        throw $this->error('Nested namespace blocks are not supported; use dotted names instead', $this->current(), 'SP1010');
                    }
                    $types[] = $this->parseTypeDecl();
                    array_push($types, ...$this->takeHoistedTypes());
                }
                $this->expect('}');
                $namespaces[] = (new NamespaceDecl($name, $nsUsings, $types))->at($nsToken);
                continue;
            }

            if ($this->isTypeDeclarationStart()) {
                $globalTypes[] = $this->parseTypeDecl();
                array_push($globalTypes, ...$this->takeHoistedTypes());
                continue;
            }

            if ($this->check('using') && !$this->isUsingStatement()) {
                throw $this->error('A using directive must precede all other elements defined in the file', $this->current());
            }

            // C# allows await in top-level statements: Main becomes async.
            $this->inStaticMember = true;
            $statement = $this->inAsyncContext(true, fn (): Stmt => $this->parseStatement());
            $topLevel[] = $statement;
            $topLevelFunctions = [...$topLevelFunctions, ...$this->localFunctions];
            $this->localFunctions = [];
        }

        if ($globalTypes !== []) {
            array_unshift($namespaces, (new NamespaceDecl('', [], $globalTypes))->at($start));
        }

        $statements = $this->withUsingDeclarations($topLevel);
        $this->localFunctions = $topLevelFunctions;
        $topLevelFunctions = $this->takeLocalFunctions([...$statements, new VarDeclarator('args', null)]);

        return (new CompilationUnit($this->file, $usings, $namespaces, $statements, $topLevelFunctions))->at($start);
    }

    /**
     * @template R
     * @param callable(): R $parse
     * @return R
     */
    private function inAsyncContext(bool $async, callable $parse): mixed
    {
        $outer = $this->inAsync;
        $this->inAsync = $async;
        try {
            return $parse();
        } finally {
            $this->inAsync = $outer;
        }
    }

    private function current(): Token
    {
        return $this->tokens[$this->pos];
    }

    /** @phpstan-impure reads the parser position */
    private function peek(int $ahead): Token
    {
        return $this->tokens[min($this->pos + $ahead, count($this->tokens) - 1)];
    }

    /** @phpstan-impure reads the parser position */
    private function advance(): Token
    {
        $token = $this->tokens[$this->pos];
        if ($token->type !== TokenType::EndOfFile) {
            $this->pos++;
        }

        return $token;
    }

    /** @phpstan-impure reads the parser position */
    private function atEnd(): bool
    {
        return $this->current()->type === TokenType::EndOfFile;
    }

    /** @phpstan-impure reads the parser position */
    private function check(string $value): bool
    {
        return $this->current()->is($value);
    }

    /** @phpstan-impure reads the parser position */
    private function accept(string $value): ?Token
    {
        return $this->check($value) ? $this->advance() : null;
    }

    /** @phpstan-impure reads the parser position */
    private function expect(string $value): Token
    {
        if (!$this->check($value)) {
            throw $this->error("'$value' expected", $this->current(), 'SP1002');
        }

        return $this->advance();
    }

    private function expectIdentifier(string $what = 'identifier'): Token
    {
        $token = $this->current();
        if (!$token->isIdentifier()) {
            $hint = $token->type === TokenType::Keyword ? " ('{$token->text()}' is a keyword; use @{$token->text()})" : '';
            throw $this->error(ucfirst($what) . " expected, found {$token->describe()}$hint", $token, 'SP1002');
        }

        return $this->advance();
    }

    private function skipBalanced(): void
    {
        $this->pos += $this->skipBalancedFrom(0);
    }

    private function skipAttributes(): void
    {
        while ($this->check('[')) {
            $this->pos = $this->skipBalancedFrom(0) + $this->pos;
        }
    }

    /** Returns the relative index just after the bracket group starting at relative index $i. */
    private function skipBalancedFrom(int $i): int
    {
        $open = $this->peek($i)->text();
        $close = ['[' => ']', '(' => ')', '{' => '}', '<' => '>'][$open];
        $depth = 0;
        for (; ; $i++) {
            $token = $this->peek($i);
            if ($token->type === TokenType::EndOfFile) {
                throw $this->error("'$close' expected", $token);
            }
            if ($token->is($open)) {
                $depth++;
            } elseif ($token->is($close)) {
                $depth--;
                if ($depth === 0) {
                    return $i + 1;
                }
            }
        }
    }

    private function error(string $message, Token $token, string $code = 'SP1002'): CompileError
    {
        return CompileError::at($code, $message, $this->file, $token->line, $token->column);
    }

    private function errorAt(string $message, Node $node, string $code): CompileError
    {
        return CompileError::at($code, $message, $this->file, $node->line, $node->column);
    }
}
