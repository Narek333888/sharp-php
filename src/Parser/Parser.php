<?php

declare(strict_types=1);

namespace SharpPhp\Parser;

use SharpPhp\Compiler\CompileError;
use SharpPhp\Compiler\SourceFile;
use SharpPhp\Lexer\Lexer;
use SharpPhp\Lexer\Token;
use SharpPhp\Lexer\TokenType;
use SharpPhp\Syntax\Accessor;
use SharpPhp\Syntax\AnonymousObjectExpr;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\ArrayCreationExpr;
use SharpPhp\Syntax\AsExpr;
use SharpPhp\Syntax\AssignExpr;
use SharpPhp\Syntax\AttributeNode;
use SharpPhp\Syntax\AwaitExpr;
use SharpPhp\Syntax\BaseExpr;
use SharpPhp\Syntax\BinaryExpr;
use SharpPhp\Syntax\Block;
use SharpPhp\Syntax\BreakStmt;
use SharpPhp\Syntax\CastExpr;
use SharpPhp\Syntax\CatchClause;
use SharpPhp\Syntax\CollectionExpr;
use SharpPhp\Syntax\CompilationUnit;
use SharpPhp\Syntax\ConditionalExpr;
use SharpPhp\Syntax\ContinueStmt;
use SharpPhp\Syntax\DeclarationExpr;
use SharpPhp\Syntax\DefaultExpr;
use SharpPhp\Syntax\DoStmt;
use SharpPhp\Syntax\ElementAccessExpr;
use SharpPhp\Syntax\EmptyStmt;
use SharpPhp\Syntax\EnumMember;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\ExprStmt;
use SharpPhp\Syntax\ExtensionBlock;
use SharpPhp\Syntax\FieldDecl;
use SharpPhp\Syntax\ForeachStmt;
use SharpPhp\Syntax\ForStmt;
use SharpPhp\Syntax\IfStmt;
use SharpPhp\Syntax\Initializer;
use SharpPhp\Syntax\InitializerItem;
use SharpPhp\Syntax\InterpolatedStringExpr;
use SharpPhp\Syntax\InterpolationHole;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\IsPatternExpr;
use SharpPhp\Syntax\LambdaExpr;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\LocalDecl;
use SharpPhp\Syntax\LockStmt;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\LocalFunctionStmt;
use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\NameOfExpr;
use SharpPhp\Syntax\NamespaceDecl;
use SharpPhp\Syntax\NewExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\NodeFinder;
use SharpPhp\Syntax\Parameter;
use SharpPhp\Syntax\Pattern;
use SharpPhp\Syntax\PredefinedTypeExpr;
use SharpPhp\Syntax\PropertyDecl;
use SharpPhp\Syntax\RangeExpr;
use SharpPhp\Syntax\RefExpr;
use SharpPhp\Syntax\ReturnStmt;
use SharpPhp\Syntax\SpreadExpr;
use SharpPhp\Syntax\StackAllocExpr;
use SharpPhp\Syntax\Stmt;
use SharpPhp\Syntax\SwitchArm;
use SharpPhp\Syntax\SwitchExpr;
use SharpPhp\Syntax\SwitchLabel;
use SharpPhp\Syntax\SwitchSection;
use SharpPhp\Syntax\SwitchStmt;
use SharpPhp\Syntax\ThisExpr;
use SharpPhp\Syntax\ThrowExpr;
use SharpPhp\Syntax\ThrowStmt;
use SharpPhp\Syntax\TryStmt;
use SharpPhp\Syntax\TypeDecl;
use SharpPhp\Syntax\TypeOfExpr;
use SharpPhp\Syntax\TupleExpr;
use SharpPhp\Syntax\CheckedExpr;
use SharpPhp\Syntax\CheckedStmt;
use SharpPhp\Syntax\GotoStmt;
use SharpPhp\Syntax\LabelStmt;
use SharpPhp\Syntax\EventDecl;
use SharpPhp\Syntax\TypeRef;
use SharpPhp\Syntax\UnaryExpr;
use SharpPhp\Syntax\UsingDirective;
use SharpPhp\Syntax\UsingStmt;
use SharpPhp\Syntax\VarDeclarator;
use SharpPhp\Syntax\WhileStmt;
use SharpPhp\Syntax\WithExpr;
use SharpPhp\Syntax\YieldStmt;

/**
 * Recursive-descent parser for SharpPHP (a C# subset).
 */
final class Parser
{
    public const PREDEFINED_TYPES = [
        'bool', 'byte', 'char', 'decimal', 'double', 'float', 'int', 'long', 'object', 'sbyte', 'short',
        'string', 'uint', 'ulong', 'ushort',
    ];

    private const MODIFIERS = [
        'public', 'private', 'protected', 'internal', 'static', 'abstract', 'sealed', 'readonly', 'override',
        'virtual', 'const', 'extern', 'unsafe', 'volatile', 'new',
    ];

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

    private const CONTEXTUAL_MODIFIERS = ['partial', 'async', 'required', 'file'];

    private const ASSIGNMENT_OPERATORS = ['=', '+=', '-=', '*=', '/=', '%=', '&=', '|=', '^=', '<<=', '??='];

    /** Tokens that may follow a generic argument list in an expression (C# spec §6.2.5). */
    private const GENERIC_FOLLOWERS = ['(', ')', ']', '}', ':', ';', ',', '.', '?', '==', '!=', '|', '^', '&&', '||', '&', '['];

    private int $pos = 0;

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

    // ------------------------------------------------------------------
    // Compilation unit & declarations
    // ------------------------------------------------------------------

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

    /** @var array<int, LocalFunctionStmt> the statement of each local function, by the function's object id */
    private array $localStatements = [];

    /**
     * Local functions that would become methods of the same name as another (two methods with a local function F):
     * closures where they are declared instead.
     *
     * @param list<Node> $members
     * @return list<Node>
     */
    private function closuresOfClashes(array $members): array
    {
        $count = [];
        foreach ($members as $member) {
            $name = $member instanceof MethodDecl || $member instanceof PropertyDecl ? strtolower($member->name) : null;
            if ($name !== null) {
                $count[$name] = ($count[$name] ?? 0) + 1;
            }
        }
        $kept = [];
        foreach ($members as $member) {
            $statement = $member instanceof MethodDecl ? $this->localStatements[spl_object_id($member)] ?? null : null;
            if ($statement !== null && $member->isLocalFunction && ($count[strtolower($member->name)] ?? 0) > 1) {
                $statement->closure = $member;
                continue;
            }
            $kept[] = $member;
        }

        return $kept;
    }

    /**
     * The local functions parsed since the last call, which become methods of the type. $enclosing
     * is the code around them: they cannot use its variables.
     *
     * @param list<Node> $enclosing
     * @return list<MethodDecl>
     */
    private function takeLocalFunctions(array $enclosing): array
    {
        $functions = $this->localFunctions;
        $this->localFunctions = [];
        if ($functions === []) {
            return [];
        }
        $names = self::declaredNames($enclosing);
        foreach ($functions as $function) {
            $function->enclosingLocals = $names;
        }
        $closures = self::closures($functions, $enclosing, $names);

        return array_values(array_filter($functions, static fn (MethodDecl $f): bool => !isset($closures[spl_object_id($f)])));
    }

    /**
     * The local functions that use variables of the code around them (or other such functions): they become closures
     * where they are declared, while the others become methods.
     *
     * @param list<MethodDecl> $functions
     * @param list<Node> $enclosing
     * @param list<string> $outerNames
     * @return array<int, true> by object id
     */
    private static function closures(array $functions, array $enclosing, array $outerNames): array
    {
        $bodyOf = static fn (MethodDecl $f): array => [$f->body, $f->exprBody, ...$f->params];
        $statements = [];
        $inside = [];
        foreach ($functions as $f) {
            $inside[spl_object_id($f)] = [];
            foreach (NodeFinder::all($bodyOf($f), static fn (Node $n): bool => $n instanceof LocalFunctionStmt) as $stmt) {
                \assert($stmt instanceof LocalFunctionStmt);
                $inside[spl_object_id($f)][] = $stmt->function();
                $statements[spl_object_id($stmt->function())] = $stmt;
            }
        }
        foreach (NodeFinder::all($enclosing, static fn (Node $n): bool => $n instanceof LocalFunctionStmt) as $stmt) {
            \assert($stmt instanceof LocalFunctionStmt);
            $statements[spl_object_id($stmt->function())] = $stmt;
        }
        $own = [];
        $visible = [];
        foreach ($functions as $f) {
            $own[spl_object_id($f)] = self::declaredNames(array_values(array_filter($bodyOf($f))));
            $visible[spl_object_id($f)] = $outerNames;
        }
        $see = static function (MethodDecl $f) use (&$see, &$visible, $inside, $own): void {
            foreach ($inside[spl_object_id($f)] as $inner) {
                $visible[spl_object_id($inner)] = [...$visible[spl_object_id($f)], ...$own[spl_object_id($f)]];
                $see($inner);
            }
        };
        $isInner = array_merge(...array_values($inside));
        foreach ($functions as $f) {
            if (!in_array($f, $isInner, true)) {
                $see($f);
            }
        }
        $captured = [];
        $used = [];
        foreach ($functions as $f) {
            $id = spl_object_id($f);
            $used[$id] = array_map(static fn (Node $n): string => $n instanceof NameExpr ? $n->name : '', NodeFinder::all($bodyOf($f), static fn (Node $n): bool => $n instanceof NameExpr));
            $captured[$id] = array_values(array_diff(array_intersect($visible[$id], $used[$id]), $own[$id]));
            $f->enclosingLocals = array_values(array_unique($visible[$id]));
        }
        do {
            $changed = false;
            foreach ($functions as $f) {
                $id = spl_object_id($f);
                foreach ($functions as $other) {
                    $otherId = spl_object_id($other);
                    // What a function inside it captures, unless it is its own; another function that is a closure.
                    $more = in_array($other, $inside[$id], true) ? array_diff($captured[$otherId], $own[$id]) : [];
                    if ($other !== $f && $captured[$otherId] !== [] && in_array($other->name, $used[$id], true) && !in_array($other, $inside[$id], true)) {
                        $more[] = $other->name;
                    }
                    foreach (array_diff($more, $captured[$id]) as $name) {
                        $captured[$id][] = $name;
                        $changed = true;
                    }
                }
            }
        } while ($changed);

        $closures = [];
        foreach ($functions as $f) {
            $id = spl_object_id($f);
            if ($captured[$id] !== [] && !$f->isDeclaredStatic && isset($statements[$id])) {
                $statements[$id]->closure = $f;
                $closures[$id] = true;
            }
        }

        return $closures;
    }

    /**
     * The names of the variables and parameters declared in $roots.
     *
     * @param list<Node> $roots
     * @return list<string>
     */
    private static function declaredNames(array $roots): array
    {
        $names = [];
        foreach (NodeFinder::all($roots, static fn (Node $n): bool => true) as $node) {
            $name = match (true) {
                $node instanceof VarDeclarator, $node instanceof Parameter, $node instanceof DeclarationExpr => $node->name,
                $node instanceof ForeachStmt, $node instanceof CatchClause => $node->variable,
                $node instanceof Pattern => $node->designation,
                default => null,
            };
            if ($name !== null && $name !== '_') {
                $names[$name] = true;
            }
        }

        return array_keys($names);
    }

    /** @return list<UsingDirective> */
    private function parseUsings(): array
    {
        $usings = [];
        while (($this->check('using') && !$this->peek(1)->is('(') && !$this->peek(1)->isIdentifier('var')) || ($this->current()->isIdentifier('global') && $this->peek(1)->is('using'))) {
            $global = $this->current()->isIdentifier('global');
            if ($global) {
                $this->advance();
            }
            $token = $this->advance();
            $static = $this->accept('static') !== null;
            $alias = null;
            if ($this->current()->isIdentifier() && $this->peek(1)->is('=')) {
                $alias = $this->advance()->text();
                $this->advance();
            }
            $type = null;
            if ($alias !== null) {
                $type = $this->parseType();
                $name = $type->name;
                $type = $type->args !== [] || $type->nullable ? $type : null;
            } else {
                $name = $this->parseQualifiedName();
            }
            $this->expect(';');
            $usings[] = (new UsingDirective($name, $alias, $static, $global, $type))->at($token);
        }

        return $usings;
    }

    private function parseQualifiedName(): string
    {
        $name = $this->expectIdentifier()->text();
        while ($this->check('.') && $this->peek(1)->isIdentifier()) {
            $this->advance();
            $name .= '.' . $this->advance()->text();
        }

        return $name;
    }

    /**
     * "using var r = ...;", "using (...)" and "using Stream s = ...;" are statements (also in top-level
     * code after other statements); "using System;" and "using A = B;" are directives.
     */
    private function isUsingStatement(): bool
    {
        if ($this->peek(1)->is('(') || ($this->peek(1)->isIdentifier('var') && $this->peek(2)->isIdentifier())) {
            return true;
        }
        $start = $this->pos;
        $this->advance();
        try {
            return $this->tryParseType() !== null && $this->current()->isIdentifier();
        } finally {
            $this->pos = $start;
        }
    }

    /** @return list<TypeDecl> */
    private function takeHoistedTypes(): array
    {
        $types = $this->hoistedTypes;
        $this->hoistedTypes = [];

        return $types;
    }

    private function isTypeDeclarationStart(): bool
    {
        $i = 0;
        while ($this->peek($i)->is('[')) {
            $i = $this->skipBalancedFrom($i);
        }
        while ($this->isModifierAt($i)) {
            $i++;
        }
        $token = $this->peek($i);

        return $token->is('class') || $token->is('struct') || $token->is('interface') || $token->is('enum')
            || ($token->isIdentifier('record') && ($this->peek($i + 1)->isIdentifier() || $this->peek($i + 1)->is('class') || $this->peek($i + 1)->is('struct')))
            // delegate int Transform(int x); (not an anonymous method: delegate (int x) { ... })
            || ($token->is('delegate') && !$this->peek($i + 1)->is('(') && !$this->peek($i + 1)->is('{'));
    }

    private function isModifierAt(int $i): bool
    {
        $token = $this->peek($i);
        if ($token->type === TokenType::Keyword && in_array($token->value, self::MODIFIERS, true)) {
            return true;
        }

        return $token->type === TokenType::Identifier
            && in_array($token->value, self::CONTEXTUAL_MODIFIERS, true)
            && ($this->peek($i + 1)->type === TokenType::Keyword || $this->peek($i + 1)->isIdentifier());
    }

    /** @return list<string> */
    private function parseModifiers(): array
    {
        $modifiers = [];
        while ($this->isModifierAt(0)) {
            $token = $this->advance();
            if (in_array($token->value, ['extern', 'unsafe', 'volatile'], true)) {
                throw $this->error("The '{$token->value}' modifier is not supported", $token, 'SP1010');
            }
            $modifiers[] = $token->text();
        }

        return $modifiers;
    }

    /**
     * [Obsolete("text"), Table(Name = "users")] [property: JsonIgnore]
     *
     * @return list<AttributeNode>
     */
    private function parseAttributes(): array
    {
        $attributes = [];
        while ($this->check('[')) {
            $this->advance();
            $target = null;
            if ($this->peek(1)->is(':')) {
                $target = $this->advance()->text();
                $this->advance();
            }
            while (!$this->check(']')) {
                $token = $this->current();
                $name = $this->parseType();
                $args = [];
                $properties = [];
                foreach ($this->check('(') ? $this->parseArgumentList() : [] as $argument) {
                    if ($argument->value instanceof AssignExpr && $argument->value->operator === '=' && $argument->value->target instanceof NameExpr) {
                        $properties[$argument->value->target->name] = $argument->value->value;
                    } else {
                        $args[] = $argument;
                    }
                }
                $attributes[] = (new AttributeNode($name, $args, $properties, $target))->at($token);
                if (!$this->accept(',')) {
                    break;
                }
            }
            $this->expect(']');
        }

        return $attributes;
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

    /**
     * delegate TResult Transform<in T, out TResult>(T value);  a type that is a function of that signature,
     * the same as Func<T, TResult> to the compiler (see TypeResolver). Its one member is Invoke.
     *
     * @param list<string> $modifiers
     */
    private function parseDelegate(Token $start, array $modifiers): TypeDecl
    {
        $this->expect('delegate');
        if ($this->check('void')) {
            $voidToken = $this->advance();
            $returnType = (new TypeRef('void', [], false))->at($voidToken);
        } else {
            $returnType = $this->parseType();
        }
        $name = $this->expectIdentifier('delegate name');
        $variance = [];
        $typeParams = $this->check('<') ? $this->parseTypeParameterList(true, $variance) : [];
        $params = $this->parseParameterList();
        $constraints = $this->parseConstraints();
        $this->expect(';');
        $invoke = (new MethodDecl(['public'], $returnType, 'Invoke', [], $params, null, null, 'method', null, [], []))->at($name);

        $type = (new TypeDecl('delegate', $name->text(), $modifiers, $typeParams, [], [$invoke], [], [], $constraints, $variance))->at($start)->named($name);
        $type->doc = $start->doc;

        return $type;
    }

    /**
     * A primary constructor as what it stands for: a constructor, and a private field for each parameter that the
     * members use (field and property initializers see the parameter itself).
     *
     * @param list<Parameter> $params
     * @param list<Argument>|null $baseArgs
     * @param list<Node> $members
     * @return list<Node>
     */
    private function primaryConstructor(string $type, array $params, ?array $baseArgs, array $members, Token $at): array
    {
        $declared = [];
        $bodies = [];
        foreach ($members as $member) {
            if ($member instanceof MethodDecl && $member->kind === 'constructor' && $member->initializer !== 'this') {
                throw $this->error("A constructor declared in a type with parameter list must have 'this' constructor initializer.", $at, 'SP8862');
            }
            foreach ($member instanceof FieldDecl ? $member->declarators : [$member] as $declaration) {
                $declared[] = $declaration->name ?? '';
            }
            // Everything but the initializers.
            if ($member instanceof MethodDecl) {
                $bodies[] = $member;
            } elseif ($member instanceof PropertyDecl) {
                $bodies[] = $member->exprBody;
                array_push($bodies, ...$member->accessors);
            }
        }
        $fields = [];
        $assignments = [];
        foreach ($params as $param) {
            $used = array_filter($bodies, static fn (?Node $body): bool => $body !== null && NodeFinder::contains($body, static fn (Node $n): bool => $n instanceof NameExpr && $n->name === $param->name, true)
                && !($body instanceof MethodDecl && in_array($param->name, array_map(static fn (Parameter $p): string => $p->name, $body->params), true)));
            if ($used === [] || in_array($param->name, $declared, true)) {
                continue;
            }
            $fieldType = $param->type ?? throw new \LogicException('Parameters are typed');
            $fields[] = (new FieldDecl(['private'], $fieldType, [(new VarDeclarator($param->name, null))->at($param)], false))->at($param);
            $target = (new MemberAccessExpr((new ThisExpr())->at($param), $param->name, false, []))->at($param);
            $assignments[] = (new ExprStmt((new AssignExpr('=', $target, (new NameExpr($param->name, []))->at($param)))->at($param)))->at($param);
        }
        $constructor = new MethodDecl(['public'], null, $type, [], $params, (new Block($assignments))->at($at), null, 'constructor', $baseArgs !== null ? 'base' : null, $baseArgs ?? [], []);

        return [...$fields, $constructor->at($at)];
    }

    /**
     * One type declaration (attributes skipped): its modifiers, then a class, struct, interface, enum, record (record
     * class) or delegate, with type parameters (in/out only on interfaces), a record's positional parameters, the base
     * list, where constraints and the body. Members of extension blocks and local functions become members of the type.
     * A record struct and arguments to a base record are SP1010.
     */
    private function parseTypeDecl(): TypeDecl
    {
        $doc = $this->current()->doc;
        $attributes = $this->parseAttributes();
        $start = $this->current();
        $start->doc ??= $doc;
        $modifiers = $this->parseModifiers();
        $kindToken = $this->current();

        if ($kindToken->is('delegate')) {
            return $this->parseDelegate($start, $modifiers);
        }
        $isRecordStruct = false;
        if ($kindToken->isIdentifier('record')) {
            $this->advance();
            $kind = 'record';
            if ($this->accept('struct')) {
                $kind = 'struct';
                $isRecordStruct = true;
            }
            $this->accept('class');
        } elseif ($kindToken->is('class') || $kindToken->is('struct') || $kindToken->is('interface') || $kindToken->is('enum')) {
            $this->advance();
            $kind = $kindToken->text();
        } else {
            throw $this->error('Type declaration expected (class, interface, enum, struct or record)', $kindToken);
        }

        $nested = [];
        $nameToken = $this->expectIdentifier('type name');
        $name = $nameToken->text();
        $variance = [];
        $typeParams = $this->check('<') ? $this->parseTypeParameterList($kind === 'interface', $variance) : [];
        $recordParams = ($kind === 'record' || $isRecordStruct) && $this->check('(') ? $this->parseParameterList() : [];
        // class Service(IRepo repo): a primary constructor.
        $primary = in_array($kind, ['class', 'struct'], true) && $this->check('(') ? $this->parseParameterList() : null;
        $baseArgs = null;

        $baseTypes = [];
        if ($this->accept(':')) {
            do {
                $baseTypes[] = $this->parseType();
                if ($this->check('(') && count($baseTypes) === 1 && ($kind === 'record' || $primary !== null)) {
                    $baseArgs = $this->parseArgumentList(); // record B(int X) : A(X), class B(int x) : A(x)
                }
            } while ($this->accept(','));
        }
        $constraints = $this->parseConstraints();

        $members = [];
        $enumMembers = [];
        if ($kind === 'enum') {
            $enumMembers = $this->parseEnumBody();
        } elseif (($kind === 'record' || $isRecordStruct || $primary !== null) && $this->accept(';')) {
            // positional record, or a class with a primary constructor, without body
        } else {
            $this->expect('{');
            $outerNested = $this->nestedTypes;
            $this->nestedTypes = [];
            while (!$this->check('}') && !$this->atEnd()) {
                $member = $this->parseMember($name, $kind);
                if ($member instanceof ExtensionBlock) {
                    array_push($members, ...$member->members);
                } else {
                    $members[] = $member;
                }
                array_push($members, ...$this->takeLocalFunctions([$member]));
            }
            $members = $this->closuresOfClashes($members);
            $this->expect('}');
            $this->accept(';');
            $nested = $this->nestedTypes;
            $this->nestedTypes = $outerNested;
        }

        if ($primary !== null) {
            $members = [...$this->primaryConstructor($name, $primary, $baseArgs, $members, $start), ...$members];
        }

        $type = (new TypeDecl($kind, $name, $modifiers, $typeParams, $baseTypes, $members, $recordParams, $enumMembers, $constraints, $variance, $kind === 'record' ? $baseArgs : null))->at($start)->named($nameToken);
        $type->doc = $start->doc;
        $type->attributes = $attributes;
        $type->nested = $nested;
        $type->isFlags = $type->attribute('Flags') !== null && $kind === 'enum';
        $type->isRecordStruct = $isRecordStruct;

        return $type;
    }

    /**
     * <T, in TIn, out TOut>. Variance (in/out) is allowed only where $variant (interfaces), as in C#.
     *
     * @param array<string, 'in'|'out'> $variance the variant parameters, by name
     * @return list<string>
     */
    private function parseTypeParameterList(bool $variant = false, array &$variance = []): array
    {
        $this->expect('<');
        $names = [];
        do {
            $this->skipAttributes();
            $modifier = null;
            if ($this->check('in') || $this->check('out')) {
                $token = $this->advance();
                if (!$variant) {
                    throw $this->error('Invalid variance modifier. Only interface and delegate type parameters can be specified as variant.', $token, 'SP1960');
                }
                $modifier = $token->text() === 'in' ? 'in' : 'out';
            }
            $name = $this->expectIdentifier('type parameter')->text();
            $names[] = $name;
            if ($modifier !== null) {
                $variance[$name] = $modifier;
            }
        } while ($this->accept(','));
        $this->expect('>');

        return $names;
    }

    /**
     * where T : class, IComparable<T>, new()
     *
     * @return array<string, list<TypeRef>> constraints per type parameter; class, struct, new(), notnull
     *     and unmanaged as TypeRefs of those names (see Declarator::SPECIAL_CONSTRAINTS)
     */
    private function parseConstraints(): array
    {
        $constraints = [];
        while ($this->current()->isIdentifier('where')) {
            $this->advance();
            $param = $this->expectIdentifier('type parameter')->text();
            $this->expect(':');
            $constraints[$param] = [];
            do {
                $at = $this->current();
                if ($this->check('class') || $this->check('struct')) {
                    $keyword = $this->advance()->text();
                    $this->accept('?');
                    $constraints[$param][] = (new TypeRef($keyword, [], false))->at($at);
                } elseif ($this->check('new')) {
                    $this->advance();
                    $this->expect('(');
                    $this->expect(')');
                    $constraints[$param][] = (new TypeRef('new()', [], false))->at($at);
                } elseif ($this->current()->isIdentifier('notnull') || $this->current()->isIdentifier('unmanaged')) {
                    $constraints[$param][] = (new TypeRef($this->advance()->text(), [], false))->at($at);
                } else {
                    $constraints[$param][] = $this->parseType();
                }
            } while ($this->accept(','));
        }

        return $constraints;
    }

    /** @return list<EnumMember> */
    private function parseEnumBody(): array
    {
        $this->expect('{');
        $members = [];
        while (!$this->check('}')) {
            $memberDoc = $this->current()->doc;
            $attributes = $this->parseAttributes();
            $token = $this->expectIdentifier('enum member name');
            $value = $this->accept('=') ? $this->parseExpression() : null;
            $member = (new EnumMember($token->text(), $value))->at($token);
            $member->doc = $memberDoc;
            $member->attributes = $attributes;
            $members[] = $member;
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect('}');
        $this->accept(';');

        return $members;
    }

    /**
     * ~Name() { ... }: runs when the object is freed (compiled to PHP's __destruct).
     *
     * @param list<string> $modifiers
     */
    private function parseFinalizer(Token $start, array $modifiers, string $typeName, string $typeKind): MethodDecl
    {
        $tilde = $this->advance();
        if ($modifiers !== []) {
            throw $this->error("The modifier '{$modifiers[0]}' is not valid for this item", $start, 'SP0106');
        }
        $name = $this->expectIdentifier('type name');
        if ($name->text() !== $typeName) {
            throw $this->error('Name of destructor must match name of type', $name, 'SP0574');
        }
        if ($typeKind === 'struct' || $typeKind === 'interface') {
            throw $this->error('Only class types can contain destructors', $tilde, 'SP0575');
        }
        $this->expect('(');
        if (!$this->check(')')) {
            throw $this->error("')' expected (a finalizer has no parameters)", $this->current(), 'SP1026');
        }
        $this->expect(')');
        [$body, $exprBody] = $this->parseMethodBody();

        return (new MethodDecl([], null, '~' . $typeName, [], [], $body, $exprBody, 'finalizer', null, [], []))->at($tilde);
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

            return (new Argument(null, null, (new DeclarationExpr(null, $this->advance()->text()))->at($token)))->at($token);
        }
        if ($token->isIdentifier('var') && $this->peek(1)->is('(')) {
            $this->advance();

            return (new Argument(null, null, $this->parseDeclaredTuple()))->at($token);
        }
        if ($token->isIdentifier() || $token->type === TokenType::Keyword || $token->is('(')) {
            $start = $this->pos;
            $type = $this->tryParseType();
            if ($type !== null && $this->current()->isIdentifier() && ($this->peek(1)->is(',') || $this->peek(1)->is(')'))) {
                return (new Argument(null, null, (new DeclarationExpr($type, $this->advance()->text()))->at($token)))->at($token);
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
        $this->expect(')');
        if (count($elements) === 1) {
            throw $this->error('Tuple must contain at least two elements.', $at, 'SP8124');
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

    /** "IShape." or "IEnumerable<int>." before the name of a member: the interface it implements explicitly. */
    private function parseExplicitInterface(): ?TypeRef
    {
        $at = $this->current();
        $name = '';
        $args = [];
        while ($this->current()->isIdentifier()) {
            $start = $this->pos;
            $segment = $this->advance()->text();
            $segmentArgs = $this->check('<') ? $this->tryParseTypeArgumentList() ?? [] : [];
            if (!$this->accept('.')) {
                $this->pos = $start;
                break;
            }
            $name .= ($name === '' ? '' : '.') . $segment;
            $args = $segmentArgs;
        }

        return $name === '' ? null : (new TypeRef($name, $args, false))->at($at);
    }

    /**
     * T this[int i] { get { ... } set { ... } }: the methods it stands for, get_Item(int i) and set_Item(int i, T value).
     *
     * @param list<string> $modifiers
     */
    private function parseIndexer(Token $start, array $modifiers, TypeRef $type, string $typeKind): ExtensionBlock
    {
        $this->expect('this');
        $params = $this->parseParameterList('[', ']');
        if ($params === []) {
            throw $this->error('Indexers must have at least one parameter', $start, 'SP1551');
        }
        if (in_array('static', $modifiers, true)) {
            throw $this->error("The modifier 'static' is not valid for this item", $start, 'SP0106');
        }
        if ($this->accept('=>')) {
            $expression = $this->parseExpression();
            $this->expect(';');

            return (new ExtensionBlock([$this->indexerGetter($modifiers, $type, $params, null, $expression, $start)]))->at($start);
        }
        $methods = [];
        foreach ($this->parseAccessors() as $accessor) {
            // A modifier of the accessor (private set) replaces the indexer's.
            $own = $accessor->modifiers === [] ? $modifiers : [...array_diff($modifiers, ['public', 'private', 'protected', 'internal']), ...$accessor->modifiers];
            if ($accessor->body === null && $accessor->exprBody === null && $typeKind !== 'interface' && !in_array('abstract', $modifiers, true)) {
                throw $this->error("'this[].{$accessor->kind}' must declare a body because it is not marked abstract, extern, or partial", $start, 'SP0501');
            }
            $methods[] = $accessor->kind === 'get'
                ? $this->indexerGetter($own, $type, $params, $accessor->body, $accessor->exprBody, $accessor)
                : (new MethodDecl($own, (new TypeRef('void', [], false))->at($accessor), 'set_Item', [], [...$params, (new Parameter('value', $type, null, null))->at($accessor)], $accessor->body, $accessor->exprBody, 'method', null, [], []))->at($accessor);
        }

        return (new ExtensionBlock($methods))->at($start);
    }

    /**
     * @param list<string> $modifiers
     * @param list<Parameter> $params
     */
    private function indexerGetter(array $modifiers, TypeRef $type, array $params, ?Block $body, ?Expr $expression, Token|Node $at): MethodDecl
    {
        return (new MethodDecl($modifiers, $type, 'get_Item', [], $params, $body, $expression, 'method', null, [], []))->at($at);
    }

    /** Operators by their number of operands and token => the method C# compiles them to. */
    private const OPERATOR_METHODS = [
        1 => ['+' => 'op_UnaryPlus', '-' => 'op_UnaryNegation', '!' => 'op_LogicalNot', '~' => 'op_OnesComplement', '++' => 'op_Increment', '--' => 'op_Decrement', 'true' => 'op_True', 'false' => 'op_False'],
        2 => [
            '+' => 'op_Addition', '-' => 'op_Subtraction', '*' => 'op_Multiply', '/' => 'op_Division', '%' => 'op_Modulus',
            '&' => 'op_BitwiseAnd', '|' => 'op_BitwiseOr', '^' => 'op_ExclusiveOr', '<<' => 'op_LeftShift', '>>' => 'op_RightShift', '>>>' => 'op_UnsignedRightShift',
            '==' => 'op_Equality', '!=' => 'op_Inequality', '<' => 'op_LessThan', '>' => 'op_GreaterThan', '<=' => 'op_LessThanOrEqual', '>=' => 'op_GreaterThanOrEqual',
        ],
    ];

    /** @param list<string> $modifiers */
    private function parseEventAccessors(Token $start, array $modifiers, TypeRef $type, Token $name): ExtensionBlock
    {
        $this->expect('{');
        $members = [(new EventDecl($modifiers, $type, $name->text()))->at($name)->named($name)];
        while (!$this->check('}')) {
            $this->skipAttributes();
            $kind = $this->expectIdentifier('add or remove');
            if (!in_array($kind->text(), ['add', 'remove'], true)) {
                throw $this->error('An add or remove accessor expected', $kind, 'SP1055');
            }
            [$body, $exprBody] = $this->parseMethodBody();
            $value = (new Parameter('value', $type, null, null))->at($kind);
            $members[] = (new MethodDecl($modifiers, (new TypeRef('void', [], false))->at($kind), $kind->text() . '_' . $name->text(), [], [$value], $body, $exprBody, 'method', null, [], []))->at($kind);
        }
        $this->expect('}');
        if (count($members) < 3) {
            throw $this->error("'{$name->text()}': event property must have both add and remove accessors", $name, 'SP0065');
        }

        return (new ExtensionBlock($members))->at($start);
    }

    /**
     * static T operator +(T a, T b) and static implicit operator int(T a): the static method it stands for.
     *
     * @param list<string> $modifiers
     */
    private function parseOperator(Token $start, array $modifiers, ?string $conversion, TypeRef $type, string $typeName, string $typeKind): MethodDecl
    {
        $token = $this->current();
        $symbol = '';
        if ($conversion === null) {
            $symbol = $this->advance()->text();
            while (in_array($symbol, ['>', '>>'], true) && $this->check('>') && $token->touches($this->current())) {
                $token = $this->advance();
                $symbol .= '>';
            }
        }
        $params = $this->parseParameterList();
        $name = $conversion ?? self::OPERATOR_METHODS[count($params)][$symbol] ?? null;
        if ($name === null) {
            throw isset(self::OPERATOR_METHODS[1][$symbol]) || isset(self::OPERATOR_METHODS[2][$symbol])
                ? $this->error("Overloaded operator '$symbol' takes one or two parameters", $token, isset(self::OPERATOR_METHODS[2][$symbol]) ? 'SP1534' : 'SP1535')
                : $this->error('Overloadable operator expected', $token, 'SP1020');
        }
        $shown = $conversion === null ? $symbol : 'conversion';
        if (!in_array('static', $modifiers, true) || (!in_array('public', $modifiers, true) && $typeKind !== 'interface')) {
            throw $this->error("User-defined operator '$typeName.operator $shown' must be declared static and public", $start, 'SP0558');
        }
        foreach ($params as $param) {
            if ($param->modifier !== null && $param->modifier !== 'in') {
                throw $this->errorAt('ref and out are not valid in this context', $param, 'SP0631');
            }
        }
        $own = static fn (?TypeRef $t): bool => $t !== null && ($t->name === $typeName || str_ends_with($t->name, '.' . $typeName));
        $mentions = $typeKind === 'interface' || array_filter($params, static fn (Parameter $p): bool => $own($p->type)) !== [];
        if (!$mentions && !($conversion !== null && $own($type))) {
            throw $conversion !== null
                ? $this->error('User-defined conversion must convert to or from the enclosing type', $start, 'SP0556')
                : $this->error('One of the parameters of a ' . (count($params) === 1 ? 'unary' : 'binary') . ' operator must be the containing type', $start, count($params) === 1 ? 'SP0562' : 'SP0563');
        }
        [$body, $exprBody] = $this->parseMethodBody();

        return (new MethodDecl($modifiers, $type, $name, [], $params, $body, $exprBody, 'method', null, [], []))->at($start);
    }

    /**
     * extension(string s) { ... } / extension<T>(IEnumerable<T> items) { ... } / extension(string) { ... }:
     * C# 14 extension members, lowered to static methods of the enclosing class (see ExtensionBlock).
     */
    private function parseExtensionBlock(string $typeName): ExtensionBlock
    {
        $keyword = $this->advance();
        $typeParams = $this->check('<') ? $this->parseTypeParameterList() : [];
        $this->expect('(');
        $receiverType = $this->parseType();
        $receiverName = $this->current()->isIdentifier() ? $this->advance()->text() : null;
        $this->expect(')');
        $constraints = $this->parseConstraints();
        $this->expect('{');
        $members = [];
        while (!$this->check('}') && !$this->atEnd()) {
            $member = $this->parseMember($typeName, 'extension');
            $members[] = $this->lowerExtensionMember($member, $receiverType, $receiverName, $typeParams, $constraints);
        }
        $this->expect('}');

        return (new ExtensionBlock($members))->at($keyword);
    }

    /**
     * @param list<string> $typeParams the extension block's type parameters
     * @param array<string, list<TypeRef>> $constraints
     */
    private function lowerExtensionMember(Node $member, TypeRef $receiverType, ?string $receiverName, array $typeParams, array $constraints): MethodDecl
    {
        if ($member instanceof MethodDecl && $member->kind === 'method') {
            $static = in_array('static', $member->modifiers, true);
            $allTypeParams = [...$typeParams, ...$member->typeParams];
            $allConstraints = [...$constraints, ...$member->constraints];
            if ($static) {
                return (new MethodDecl($member->modifiers, $member->returnType, $member->name, $allTypeParams, $member->params, $member->body, $member->exprBody, 'method', null, [], $allConstraints, $receiverType))->at($member);
            }
            $receiver = $this->extensionReceiver($receiverType, $receiverName, $member);

            return (new MethodDecl([...$member->modifiers, 'static'], $member->returnType, $member->name, $allTypeParams, [$receiver, ...$member->params], $member->body, $member->exprBody, 'method', null, [], $allConstraints))->at($member);
        }
        if ($member instanceof PropertyDecl) {
            if ($member->init !== null) {
                throw $this->errorAt('An extension property cannot have an initializer: it has no storage', $member, 'SP9282');
            }
            [$body, $exprBody] = [null, $member->exprBody];
            foreach ($member->accessors as $accessor) {
                if ($accessor->kind !== 'get') {
                    throw $this->errorAt("Extension properties with a '{$accessor->kind}' accessor are not supported; declare a method instead", $accessor, 'SP1010');
                }
                if ($accessor->body === null && $accessor->exprBody === null) {
                    throw $this->errorAt('An extension property must have a get accessor with a body: it has no storage for an auto-property', $member, 'SP9282');
                }
                [$body, $exprBody] = [$accessor->body, $accessor->exprBody];
            }
            if ($body === null && $exprBody === null) {
                throw $this->errorAt('An extension property must have a get accessor with a body', $member, 'SP9282');
            }
            $static = in_array('static', $member->modifiers, true);
            $params = $static ? [] : [$this->extensionReceiver($receiverType, $receiverName, $member)];
            $modifiers = $static ? $member->modifiers : [...$member->modifiers, 'static'];

            return (new MethodDecl($modifiers, $member->type, 'get_' . $member->name, $typeParams, $params, $body, $exprBody, 'method', null, [], $constraints, $static ? $receiverType : null, $member->name))->at($member);
        }

        throw $this->errorAt('Only methods and properties can be declared in an extension block', $member, 'SP9282');
    }

    private function extensionReceiver(TypeRef $type, ?string $name, Node $member): Parameter
    {
        if ($name === null) {
            throw $this->errorAt('An extension block without a receiver name can only declare static members: extension(Type name) { ... }', $member, 'SP9303');
        }

        return (new Parameter($name, $type, null, 'this'))->at($type);
    }

    /**
     * One member of a type or extension block: a constructor (with a base(...) or this(...) initializer), method,
     * property (accessors and an optional initializer, or an expression body), field(s), field-like event, finalizer, a
     * C# 14 extension block, or a delegate type, which is hoisted to the namespace (an empty ExtensionBlock stands in
     * for it). Nested types, conversion operators, operator overloading, indexers, explicit interface implementations
     * and event accessors are SP1010; a body in an interface method is SP8701.
     */
    private function parseMember(string $typeName, string $typeKind): Node
    {
        $doc = $this->current()->doc;
        $hoisted = count($this->hoistedTypes);
        $first = $this->pos;
        $attributes = $this->parseAttributes();
        $this->pos = $first;
        $member = $this->parseMemberDeclaration($typeName, $typeKind);
        if ($attributes !== [] && $member instanceof ExtensionBlock) {
            foreach ($member->members as $lowered) {
                $lowered->attributes = $attributes;
            }
        } elseif ($attributes !== []) {
            $member->attributes = $attributes;
        }
        if ($doc !== null) {
            $member->doc ??= $doc;
            if ($member instanceof ExtensionBlock) {
                foreach ($member->members as $lowered) {
                    $lowered->doc ??= $doc;
                }
                if (count($this->hoistedTypes) > $hoisted) {
                    $this->hoistedTypes[count($this->hoistedTypes) - 1]->doc ??= $doc;
                }
            }
        }

        return $member;
    }

    private function parseMemberDeclaration(string $typeName, string $typeKind): Node
    {
        $memberStart = $this->pos;
        $this->skipAttributes();
        $start = $this->current();
        $modifiers = $this->parseModifiers();
        $token = $this->current();
        // Members of an extension block become static methods, and so do their local functions.
        $this->inStaticMember = in_array('static', $modifiers, true) || $typeKind === 'extension';

        if ($token->is('class') || $token->is('struct') || $token->is('interface') || $token->is('enum') || $token->isIdentifier('record') && $this->peek(1)->isIdentifier()) {
            $this->pos = $memberStart;
            $outerFunctions = $this->localFunctions;
            $this->localFunctions = [];
            $this->nestedTypes[] = $this->parseTypeDecl();
            $this->localFunctions = $outerFunctions;

            return (new ExtensionBlock([]))->at($start);
        }
        if ($token->is('~')) {
            return $this->parseFinalizer($start, $modifiers, $typeName, $typeKind);
        }
        if ($token->isIdentifier('extension') && ($this->peek(1)->is('(') || $this->peek(1)->is('<'))) {
            if ($typeKind === 'extension') {
                throw $this->error('An extension block cannot be declared inside another one', $token, 'SP9282');
            }
            if ($modifiers !== []) {
                throw $this->error("The modifier '{$modifiers[0]}' is not valid for this item", $start, 'SP0106');
            }

            return $this->parseExtensionBlock($typeName);
        }
        if ($token->is('delegate')) {
            // A delegate type declared in a class: C# nests it; here it is a type of the namespace.
            $this->hoistedTypes[] = $this->parseDelegate($start, $modifiers);

            return (new ExtensionBlock([]))->at($start);
        }
        if ($token->is('event')) {
            // public event Action<string>? Changed;  a field holding the delegate, which code outside
            // the class can only add to and remove from (+= and -=).
            $this->advance();
            $eventType = $this->parseType();
            $nameToken = $this->expectIdentifier('event name');
            if ($this->check('{')) {
                return $this->parseEventAccessors($start, $modifiers, $eventType, $nameToken);
            }
            $declarators = [];
            $declToken = $nameToken;
            while (true) {
                $init = $this->accept('=') ? $this->parseVariableInitializer() : null;
                $declarators[] = (new VarDeclarator($declToken->text(), $init))->at($declToken);
                if (!$this->accept(',')) {
                    break;
                }
                $declToken = $this->expectIdentifier('event name');
            }
            $this->expect(';');

            return (new FieldDecl([...$modifiers, 'event'], $eventType, $declarators, false))->at($start);
        }
        if ($token->is('implicit') || $token->is('explicit')) {
            $this->advance();
            $this->expect('operator');
            $type = $this->parseType();

            return $this->parseOperator($start, $modifiers, $token->text() === 'implicit' ? 'op_Implicit' : 'op_Explicit', $type, $typeName, $typeKind);
        }

        // Constructor
        if ($token->isIdentifier($typeName) && $this->peek(1)->is('(')) {
            $this->advance();
            $params = $this->parseParameterList();
            $initializer = null;
            $initializerArgs = [];
            if ($this->accept(':')) {
                $kind = $this->current();
                if (!$kind->is('base') && !$kind->is('this')) {
                    throw $this->error("'base' or 'this' expected", $kind);
                }
                $this->advance();
                $initializer = $kind->text();
                $initializerArgs = $this->parseArgumentList();
            }
            [$body, $exprBody] = $this->parseMethodBody();
            $kind = in_array('static', $modifiers, true) ? 'static_constructor' : 'constructor';

            return (new MethodDecl($modifiers, null, $typeName, [], $params, $body, $exprBody, $kind, $initializer, $initializerArgs, []))->at($start)->named($token);
        }

        $returnsRef = $this->accept('ref') !== null;
        if ($returnsRef) {
            $this->accept('readonly');
        }
        if ($token->is('void')) {
            $this->advance();
            $type = (new TypeRef('void', [], false))->at($token);
        } else {
            $type = $this->parseType();
        }

        if ($this->check('operator')) {
            $this->advance();

            return $this->parseOperator($start, $modifiers, null, $type, $typeName, $typeKind);
        }
        if ($this->check('this')) {
            return $this->parseIndexer($start, $modifiers, $type, $typeKind);
        }

        $explicit = $this->parseExplicitInterface();
        if ($explicit !== null && $this->check('this')) {
            $indexer = $this->parseIndexer($start, $modifiers, $type, $typeKind);
            foreach ($indexer->members as $accessor) {
                if ($accessor instanceof MethodDecl) {
                    $accessor->explicitInterface = $explicit;
                }
            }

            return $indexer;
        }
        $nameToken = $this->expectIdentifier('member name');

        // Method
        if ($this->check('(') || $this->check('<')) {
            $typeParams = $this->check('<') ? $this->parseTypeParameterList() : [];
            $params = $this->parseParameterList();
            $constraints = $this->parseConstraints();
            $this->enclosingTypeParams = $typeParams;
            try {
                [$body, $exprBody] = $this->inAsyncContext(in_array('async', $modifiers, true), fn (): array => $this->parseMethodBody());
            } finally {
                $this->enclosingTypeParams = [];
            }

            $method = (new MethodDecl($modifiers, $type, $nameToken->text(), $typeParams, $params, $body, $exprBody, 'method', null, [], $constraints))->at($start)->named($nameToken)->implementing($explicit);
            $method->returnsRef = $returnsRef;

            return $method;
        }

        // Property with accessors
        if ($this->check('{')) {
            $accessors = $this->parseAccessors();
            $init = null;
            if ($this->accept('=')) {
                $init = $this->parseVariableInitializer();
                $this->expect(';');
            }

            return (new PropertyDecl($modifiers, $type, $nameToken->text(), $accessors, null, $init))->at($start)->named($nameToken)->implementing($explicit);
        }

        // Expression-bodied property
        if ($this->accept('=>')) {
            $expr = $this->parseExpression();
            $this->expect(';');

            return (new PropertyDecl($modifiers, $type, $nameToken->text(), [], $expr, null))->at($start)->named($nameToken)->implementing($explicit);
        }

        // Field(s)
        $declarators = [];
        $declToken = $nameToken;
        while (true) {
            $init = $this->accept('=') ? $this->parseVariableInitializer() : null;
            $declarators[] = (new VarDeclarator($declToken->text(), $init))->at($declToken);
            if (!$this->accept(',')) {
                break;
            }
            $declToken = $this->expectIdentifier('field name');
        }
        $this->expect(';');

        if ($typeKind === 'interface') {
            throw $this->error('Interfaces cannot contain fields', $nameToken);
        }

        return (new FieldDecl($modifiers, $type, $declarators, in_array('const', $modifiers, true)))->at($start);
    }

    /** @return array{0: ?Block, 1: ?Expr} */
    private function parseMethodBody(): array
    {
        if ($this->accept(';')) {
            return [null, null];
        }
        if ($this->accept('=>')) {
            $expr = $this->parseExpression();
            $this->expect(';');

            return [null, $expr];
        }

        return [$this->parseBlock(), null];
    }

    /** @return list<Accessor> */
    private function parseAccessors(): array
    {
        $this->expect('{');
        $accessors = [];
        while (!$this->check('}')) {
            $this->skipAttributes();
            $start = $this->current();
            $modifiers = $this->parseModifiers();
            $kind = $this->current();
            if (!$kind->isIdentifier('get') && !$kind->isIdentifier('set') && !$kind->isIdentifier('init')) {
                throw $this->error("A get, set or init accessor expected", $kind);
            }
            $this->advance();
            $body = null;
            $exprBody = null;
            if ($this->accept('=>')) {
                $exprBody = $this->parseExpression();
                $this->expect(';');
            } elseif ($this->check('{')) {
                $body = $this->parseBlock();
            } else {
                $this->expect(';');
            }
            $accessors[] = (new Accessor($kind->text(), $modifiers, $body, $exprBody))->at($start);
        }
        $this->expect('}');

        return $accessors;
    }

    /** @return list<Parameter> */
    private function parseParameterList(string $open = '(', string $close = ')'): array
    {
        $this->expect($open);
        $params = [];
        while (!$this->check($close)) {
            $attributes = $this->parseAttributes();
            $callerInfo = $this->callerInfoAttribute($attributes);
            $start = $this->current();
            $modifier = null;
            // "this" marks the receiver of an extension method; the Declarator checks where it may be.
            if ($this->check('ref') || $this->check('out') || $this->check('in') || $this->check('params') || $this->check('this')) {
                $modifier = $this->advance()->text();
            }
            $type = $this->parseType();
            $name = $this->expectIdentifier('parameter name');
            $default = $this->accept('=') ? $this->parseExpression() : null;
            $param = (new Parameter($name->text(), $type, $default, $modifier, $callerInfo))->at($start)->named($name);
            $param->attributes = $attributes;
            $params[] = $param;
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect($close);

        return $params;
    }

    /**
     * [CallerMemberName] and the other caller-info attributes of a parameter: see Parameter::$callerInfo.
     *
     * @param list<AttributeNode> $attributes
     * @return array{0: string, 1: ?string}|null
     */
    private function callerInfoAttribute(array $attributes): ?array
    {
        foreach ($attributes as $attribute) {
            foreach (['MemberName', 'LineNumber', 'FilePath', 'ArgumentExpression'] as $kind) {
                if ($attribute->is("Caller$kind")) {
                    return [$kind, $attribute->text()];
                }
            }
        }

        return null;
    }

    private function parseVariableInitializer(): Expr
    {
        if ($this->check('{')) {
            $token = $this->current();

            return (new ArrayCreationExpr(null, [], $this->parseArrayInitializer()))->at($token);
        }

        return $this->parseExpression();
    }

    // ------------------------------------------------------------------
    // Types
    // ------------------------------------------------------------------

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
     * (List<int>), then "?" (where a nullable marker can be) and "[]" suffixes in any order (int?[], string[]?). Null,
     * with the position restored, when no type starts here; a multi-dimensional array ([,]) is SP1010.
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
            || $next->is(';') || $next->is('=') || $next->is('{') || $next->is('?') || $next->type === TokenType::EndOfFile;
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

    // ------------------------------------------------------------------
    // Statements
    // ------------------------------------------------------------------

    private function parseGoto(): GotoStmt
    {
        $token = $this->advance();
        if ($this->accept('default')) {
            $goto = new GotoStmt(null, null, true);
        } elseif ($this->accept('case')) {
            $goto = new GotoStmt(null, $this->parseExpression());
        } else {
            $goto = new GotoStmt($this->expectIdentifier('label')->text());
        }
        $this->expect(';');

        return $goto->at($token);
    }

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
     * One statement: a block, an empty statement, a keyword statement (if, while, do, for, foreach, switch, return,
     * break, continue, throw, try, const, using, lock), yield return or yield break, a local function, a local
     * declaration, or else an expression statement. goto, checked, unchecked, unsafe and fixed statements are SP1010.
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
            switch ($token->value) {
                case 'if':
                    return $this->parseIf();
                case 'while':
                    $this->advance();
                    $this->expect('(');
                    $condition = $this->parseExpression();
                    $this->expect(')');

                    return (new WhileStmt($condition, $this->parseEmbeddedStatement()))->at($token);
                case 'do':
                    $this->advance();
                    $body = $this->parseEmbeddedStatement();
                    $this->expect('while');
                    $this->expect('(');
                    $condition = $this->parseExpression();
                    $this->expect(')');
                    $this->expect(';');

                    return (new DoStmt($body, $condition))->at($token);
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
                    $this->advance();
                    $type = $this->parseType();
                    $declarators = $this->parseDeclarators();
                    $this->expect(';');

                    return (new LocalDecl($type, $declarators, true))->at($token);
                case 'using':
                    return $this->parseUsingStatement();
                case 'lock':
                    return $this->parseLock();
                case 'goto':
                    return $this->parseGoto();
                case 'checked':
                case 'unchecked':
                    if (!$this->peek(1)->is('{')) {
                        break;
                    }
                    $this->advance();

                    return (new CheckedStmt($token->value === 'checked', $this->parseBlock()))->at($token);
                case 'unsafe':
                case 'fixed':
                    throw $this->error("'{$token->text()}' statements are not supported", $token, 'SP1010');
                case 'else':
                    throw $this->error("Unexpected 'else' without matching 'if'", $token);
            }
        }

        if ($token->isIdentifier() && $this->peek(1)->is(':') && !$this->peek(2)->is(':')) {
            $this->advance();
            $this->advance();

            return (new LabelStmt($token->text(), $this->check('}') ? (new EmptyStmt())->at($token) : $this->parseStatement()))->at($token);
        }
        if ($token->isIdentifier('yield') && ($this->peek(1)->is('return') || $this->peek(1)->is('break'))) {
            $this->advance();
            if ($this->advance()->value === 'break') {
                $this->expect(';');

                return (new YieldStmt(null))->at($token);
            }
            $value = $this->parseExpression();
            $this->expect(';');

            return (new YieldStmt($value))->at($token);
        }

        if ($token->isIdentifier('await') && ($this->peek(1)->is('foreach') || $this->peek(1)->is('using'))) {
            if (!$this->inAsync) {
                throw $this->error("The 'await' operator can only be used within an async method. Consider marking this method with the 'async' modifier and changing its return type to 'Task'.", $token, 'SP4033');
            }
            $this->advance();
            $statement = $this->check('foreach') ? $this->parseForeach() : $this->parseUsingStatement();
            $statement->isAwait = true;

            return $statement;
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
     * The type of an integer literal, as in C#: 10L is a long, 10u a uint, 10UL a ulong; without a
     * suffix the first of int, uint, long that holds the value (3000000000 is a uint).
     */
    private function integerLiteralType(Token $token): string
    {
        $text = strtolower(substr($this->file->text, $token->offset, $token->length));
        $suffix = substr($text, strlen(rtrim($text, 'ul')));
        $value = is_int($token->value) ? $token->value : 0;
        $fits = static fn (string $type): bool => $value >= \SharpPhp\Semantics\Type::INTEGRAL_RANGES[$type][0] && $value <= \SharpPhp\Semantics\Type::INTEGRAL_RANGES[$type][1];

        return match (true) {
            str_contains($suffix, 'u') && str_contains($suffix, 'l') => 'ulong',
            $suffix === 'l' => 'long',
            $suffix === 'u' => $fits('uint') ? 'uint' : 'ulong',
            $fits('int') => 'int',
            $fits('uint') => 'uint',
            default => 'long',
        };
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
     * foreach (var x in items), foreach (string s in names) and the deconstructing foreach (var (key, value) in pairs);
     * a deconstruction without var in front ("foreach ((var a, var b) in ...)") is SP1010.
     */
    private function parseForeach(): ForeachStmt
    {
        $token = $this->advance();
        $this->expect('(');
        $type = null;
        $variable = null;
        $deconstruction = null;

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
            $variable = $this->expectIdentifier('variable name')->text();
        }

        $this->expect('in');
        $collection = $this->parseExpression();
        $this->expect(')');

        return (new ForeachStmt($type, $variable, $deconstruction, $collection, $this->parseEmbeddedStatement()))->at($token);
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
                    $this->expect(':');
                    $labels[] = (new SwitchLabel(null, null))->at($labelToken);
                    continue;
                }
                $pattern = $this->parsePattern();
                $when = null;
                if ($this->current()->isIdentifier('when')) {
                    $this->advance();
                    $when = $this->parseExpression();
                }
                $this->expect(':');
                $labels[] = (new SwitchLabel($pattern, $when))->at($labelToken);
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
            if ($this->accept('(')) {
                $type = $this->parseType();
                if ($this->current()->isIdentifier()) {
                    $variable = $this->advance()->text();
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
            $catches[] = (new CatchClause($type, $variable, $this->parseBlock(), $when))->at($catchToken);
        }
        $finally = $this->accept('finally') ? $this->parseBlock() : null;
        if ($catches === [] && $finally === null) {
            throw $this->error('Expected catch or finally', $this->current());
        }

        return (new TryStmt($body, $catches, $finally))->at($token);
    }

    /**
     * A local variable declaration without its ';': "var x = 1", "int a = 1, b" or "List<string>? names = null". Null,
     * with the position restored, when the tokens do not start one: an explicit type must be followed by a name and
     * "=", ";" or ",", and "await x" in async code is an expression. A deconstruction (var (a, b) = ...) is SP1010.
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

    /**
     * A local function ("static int Square(int x) => x * x;", "async Task SaveAsync() { ... }"):
     * compiled to a private method of the type (static in static code), so it can be generic,
     * recursive, an iterator or async, and be called before its declaration. It cannot use the
     * variables of the code around it. The statement itself is empty.
     */
    private function tryParseLocalFunction(): ?Stmt
    {
        $start = $this->pos;
        $token = $this->current();
        if ($this->inAsync && $token->isIdentifier('await') && $this->startsAwaitOperand($this->peek(1))) {
            return null;
        }
        $modifiers = [];
        while ($this->current()->is('static') || ($this->current()->isIdentifier('async') && !$this->peek(1)->is('(') && !$this->peek(1)->is('=>'))) {
            $modifiers[] = $this->advance()->text();
        }
        $returnsRef = $this->accept('ref') !== null;
        if ($returnsRef) {
            $this->accept('readonly');
        }
        $typeToken = $this->current();
        if ($typeToken->is('void')) {
            $this->advance();
            $type = (new TypeRef('void', [], false))->at($typeToken);
        } else {
            $type = $this->tryParseType();
        }
        if ($type === null || !$this->current()->isIdentifier() || !($this->peek(1)->is('(') || $this->peek(1)->is('<'))) {
            $this->pos = $start;

            return null;
        }
        $nameToken = $this->advance();
        $typeParams = $this->check('<') ? $this->parseTypeParameterList() : [];
        if (!$this->check('(')) {
            $this->pos = $start;

            return null;
        }
        // A local function of a generic method may use the method's T: the method it becomes has it too
        // (inferred from the arguments).
        $typeParams = [...array_values(array_diff($this->enclosingTypeParams, $typeParams)), ...$typeParams];
        $params = $this->parseParameterList();
        $constraints = $this->parseConstraints();
        $outerStatic = $this->inStaticMember;
        $outerTypeParams = $this->enclosingTypeParams;
        $static = in_array('static', $modifiers, true) || $outerStatic;
        try {
            $this->inStaticMember = $static;
            $this->enclosingTypeParams = $typeParams;
            [$body, $exprBody] = $this->inAsyncContext(in_array('async', $modifiers, true), fn (): array => $this->parseMethodBody());
        } finally {
            $this->inStaticMember = $outerStatic;
            $this->enclosingTypeParams = $outerTypeParams;
        }
        if ($body === null && $exprBody === null) {
            throw $this->error("'{$nameToken->text()}' must declare a body", $nameToken, 'SP0501');
        }
        $methodModifiers = ['private', ...($static ? ['static'] : []), ...(in_array('async', $modifiers, true) ? ['async'] : [])];
        $this->localFunctions[] = (new MethodDecl($methodModifiers, $type, $nameToken->text(), $typeParams, $params, $body, $exprBody, 'method', null, [], $constraints, isLocalFunction: true))->at($nameToken)->named($nameToken);
        $function = $this->localFunctions[count($this->localFunctions) - 1];
        $function->doc = $token->doc;
        $function->isDeclaredStatic = in_array('static', $modifiers, true);
        $function->returnsRef = $returnsRef;

        $statement = (new LocalFunctionStmt($function))->at($token);
        $this->localStatements[spl_object_id($function)] = $statement;

        return $statement;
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

    // ------------------------------------------------------------------
    // Expressions
    // ------------------------------------------------------------------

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

    /** delegate (int x) { ... }: a lambda; without a parameter list it takes whatever the delegate passes. */
    private function parseAnonymousMethod(Token $start, bool $isAsync): LambdaExpr
    {
        $this->expect('delegate');
        $anyParameters = !$this->check('(');
        $params = $anyParameters ? [] : $this->parseParameterList();
        $body = $this->inAsyncContext($isAsync, fn (): Block => $this->parseBlock());

        return (new LambdaExpr($params, $body, false, $isAsync, $anyParameters))->at($start);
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
                if ($this->check('ref') || $this->check('out') || $this->check('in')) {
                    $modifier = $this->advance()->text();
                }
                if ($this->current()->isIdentifier() && ($this->peek(1)->is(',') || $this->peek(1)->is(')'))) {
                    $params[] = (new Parameter($this->advance()->text(), null, null, $modifier))->at($paramStart);
                } else {
                    $type = $this->parseType();
                    $name = $this->expectIdentifier('parameter name');
                    $default = $this->accept('=') ? $this->parseExpression() : null;
                    $params[] = (new Parameter($name->text(), $type, $default, $modifier))->at($paramStart);
                }
                $last = $params[array_key_last($params)];
                if (($last->type === null) !== ($params[0]->type === null)) {
                    throw $this->error('Inconsistent lambda parameter usage; all parameters must either be explicitly typed or implicitly typed', $paramStart, 'SP0748');
                }
                if (!$this->accept(',')) {
                    break;
                }
            }
            $this->expect(')');
        }

        $this->expect('=>');
        $body = $this->inAsyncContext($isAsync, fn (): Block|Expr => $this->check('{') ? $this->parseBlock() : $this->parseExpression());

        return (new LambdaExpr($params, $body, $isStatic, $isAsync))->at($start);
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
     * A primary expression: a literal (an integer typed by its value and suffix, a real number as float, decimal or
     * double by its suffix), an interpolated string, nameof(...), a name with optional type arguments, a keyword
     * expression, a parenthesized expression or a collection expression ([1, 2, 3]). Tuples and spread elements (..xs)
     * are SP1010, anything else SP1003 ("Invalid expression term").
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
                    $expr = $this->parseExpression();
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
                    $this->advance();
                    $element = $this->parseTupleElement();
                    if ($element->name !== null || $element->value instanceof DeclarationExpr || $this->check(',')) {
                        return $this->parseTuple($element, $token);
                    }
                    $expr = $element->value;
                    $this->expect(')');
                    $expr->parenthesized = true;

                    return $expr;
                }
                if ($token->value === '[') {
                    $this->advance();
                    $elements = [];
                    while (!$this->check(']')) {
                        $spread = $this->accept('..');
                        $elements[] = $spread !== null ? (new SpreadExpr($this->parseExpression()))->at($spread) : $this->parseExpression();
                        if (!$this->accept(',')) {
                            break;
                        }
                    }
                    $this->expect(']');

                    return (new CollectionExpr($elements))->at($token);
                }
                break;
            case TokenType::EndOfFile:
                throw $this->error('Unexpected end of file', $token);
        }

        throw $this->error("Invalid expression term {$token->describe()}", $token, 'SP1003');
    }

    /**
     * A primary expression that starts with a keyword: true, false, null, this, base (only before "."), new, typeof(T)
     * (typeof(void) too), default and default(T), or a predefined type as a receiver (int.Parse, string.Empty). An
     * anonymous method (delegate { ... }) is SP1010, any other keyword SP1003.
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

        throw $this->error("Invalid expression term '{$token->text()}'", $token, 'SP1003');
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

    /** The number of queries parsed, for the names of their hidden variables. */
    private int $queries = 0;

    /** Inside a query, whose keywords end expressions. */
    private int $queryDepth = 0;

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
                    $value = (new DeclarationExpr(null, $this->advance()->text()))->at($declStart);
                } else {
                    $save = $this->pos;
                    $type = $this->tryParseType();
                    if ($type !== null && $this->current()->isIdentifier() && ($this->peek(1)->is(',') || $this->peek(1)->is(')'))) {
                        $value = (new DeclarationExpr($type, $this->advance()->text()))->at($declStart);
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
            $element = $this->arrayOf($type, $this->parseRanks(), $token);
            $elements = $this->check('{') ? $this->parseArrayInitializer() : null;

            return (new ArrayCreationExpr($element, $sizes, $elements, count($sizes)))->at($token);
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
        while (!$this->check('}')) {
            $token = $this->current();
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

        return (new AnonymousObjectExpr($names, $values))->at($new);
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

    // ------------------------------------------------------------------
    // Patterns
    // ------------------------------------------------------------------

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

            return (new Pattern('var', null, null, $this->advance()->text(), null, []))->at($token);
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
                    $designation = $hasDesignation ? $this->advance()->text() : null;

                    return (new Pattern('type', null, $type, $designation, null, []))->at($token);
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
        if (count(array_filter($patterns, static fn (Pattern $p): bool => $p->kind === 'slice')) > 1) {
            throw $this->error('Slice patterns may only be used once and directly inside a list pattern.', $start, 'SP8980');
        }

        return (new Pattern('list', null, null, $this->patternDesignation(), null, $patterns))->at($start);
    }

    private function isQueryKeyword(Token $token): bool
    {
        return $this->queryDepth > 0 && in_array($token->value, ['from', 'where', 'let', 'orderby', 'join', 'select', 'group', 'into', 'on', 'equals', 'by', 'ascending', 'descending'], true);
    }

    private function patternDesignation(): ?string
    {
        $next = $this->current();

        return $next->isIdentifier() && !in_array($next->value, ['and', 'or', 'when'], true) && !$this->isQueryKeyword($next) ? $this->advance()->text() : null;
    }

    /** var (x, (y, _)) */
    private function variablesPattern(TupleExpr $tuple): Pattern
    {
        $patterns = array_map(fn (Argument $e): Pattern => match (true) {
            $e->value instanceof TupleExpr => $this->variablesPattern($e->value),
            $e->value instanceof DeclarationExpr && $e->value->name === '_' => (new Pattern('discard', null, null, null, null, []))->at($e),
            default => (new Pattern('var', null, null, $e->value instanceof DeclarationExpr ? $e->value->name : '_', null, []))->at($e),
        }, $tuple->elements);

        return (new Pattern('positional', null, null, null, null, $patterns, array_fill(0, count($patterns), '')))->at($tuple);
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

    // ------------------------------------------------------------------
    // Token helpers
    // ------------------------------------------------------------------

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

    private function error(string $message, Token $token, string $code = 'SP1002'): CompileError
    {
        return CompileError::at($code, $message, $this->file, $token->line, $token->column);
    }

    private function errorAt(string $message, Node $node, string $code): CompileError
    {
        return CompileError::at($code, $message, $this->file, $node->line, $node->column);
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
        $args = array_map(static fn (): TypeRef => (new TypeRef('object', [], false))->at($first), range(1, $arity));
        $type = (new TypeRef($name, $args, false))->at($first);
        $type->unbound = $arity;

        return $type;
    }

}
