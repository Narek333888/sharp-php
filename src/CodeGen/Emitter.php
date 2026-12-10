<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen;

use SharpPhp\Compiler\CompileError;
use SharpPhp\Compiler\Declarator;
use SharpPhp\Compiler\SemanticModel;
use SharpPhp\Compiler\GeneratedFile;
use SharpPhp\Compiler\SourceFile;
use SharpPhp\Lexer\Token;
use SharpPhp\Semantics\AccessRules;
use SharpPhp\Semantics\ArgumentMatcher;
use SharpPhp\Semantics\Conversions;
use SharpPhp\Semantics\ExtensionMethods;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ResolutionContext;
use SharpPhp\Semantics\SymbolTable;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeResolver;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Semantics\Violation;
use SharpPhp\Syntax\CompilationUnit;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\TypeDecl;
use SharpPhp\Syntax\TypeRef;

/**
 * Translates one compilation unit into PHP source code.
 */
final class Emitter
{
    // Declarations
    use Concerns\EmitsDeclarations;
    use Concerns\EmitsDocsAndAttributes;
    use Concerns\EmitsFieldsAndProperties;
    use Concerns\EmitsConstructors;
    use Concerns\EmitsMethods;
    use Concerns\EmitsRecordMembers;
    use Concerns\EmitsMemberMetadata;
    use Concerns\EvaluatesConstants;
    // Statements
    use Concerns\EmitsStatements;
    // Expressions
    use Concerns\EmitsExpressions;
    use Concerns\EmitsLiterals;
    use Concerns\EmitsOperators;
    use Concerns\EmitsArithmetic;
    use Concerns\EmitsUserDefinedOperators;
    use Concerns\EmitsAssignments;
    use Concerns\EmitsCasts;
    use Concerns\ChecksTypes;
    use Concerns\EmitsTypeOperators;
    use Concerns\EmitsObjectCreation;
    use Concerns\EmitsArrays;
    use Concerns\EmitsLambdas;
    use Concerns\EmitsPatterns;
    use Concerns\EmitsTuples;
    // Names, members and calls
    use Concerns\EmitsNames;
    use Concerns\EmitsMemberAccess;
    use Concerns\ChecksMemberAccess;
    use Concerns\EmitsInvocations;
    use Concerns\EmitsArguments;
    use Concerns\ResolvesOverloads;
    use Concerns\InfersTypeArguments;
    use Concerns\EmitsExtensionCalls;
    use Concerns\EmitsRuntimeCalls;
    use Concerns\EmitsElementAccess;

    /** System.Threading.Tasks.Task, which async methods return. */
    private const TASK_CLASS = Names::RUNTIME_NAMESPACE . '\\System\\Threading\\Tasks\\Task';

    public const VERSION = '0.27.0';

    private CodeWriter $w;
    private ResolutionContext $ctx;
    private Imports $imports;
    private SourceFile $file;
    private ?TypeSymbol $class = null;
    private ?TypeDecl $classDecl = null;
    private ?FunctionContext $fn = null;
    private Scope $scope;

    private readonly Conversions $conversions;
    private readonly AccessRules $access;
    private readonly ArgumentMatcher $argumentMatcher;
    private readonly ExtensionMethods $extensions;
    private readonly FlowState $flow;

    /** Expression statement being emitted, whose value is not used (see effect()). */
    private ?\SharpPhp\Syntax\Expr $discarded = null;

    private readonly \SharpPhp\Semantics\Signatures $signatures;

    /** @var array<string, true> "$a[$i]": elements that are inside their array here (see safeIndex()) */
    private array $safeIndexes = [];

    /** Integer arithmetic is being emitted in checked (true) or unchecked (false) code; null in neither. */
    private ?bool $overflow = null;

    /** The method being emitted can be called by PHP code, which may pass PHP arrays for collections. */
    private bool $phpCallable = true;

    /** The target of a compound assignment or ++ is being emitted: an indexer evaluates its arguments once. */
    private bool $compoundPlace = false;

    /** @var array<int, int> constructors of the class by number, and the one that each calls with : this(...) */
    private array $constructorCalls = [];

    /** The delegate type a method group is converted to (Func<int, int> f = Twice; chooses the overload). */
    private ?Type $delegateHint = null;

    /**
     * The expression being converted and the type it converts to (null for "var x = ..."): a method group of a
     * string or a sequence (s.Trim) is checked against it (CS0428, CS8917).
     *
     * @var array{0: Node, 1: ?Type}|null
     */
    private ?array $converting = null;

    /** @var list<string> */
    private array $staticInitCalls = [];

    /** @var array<string, string> "class::method" of the file being emitted => its C# name, where that is not ucfirst() of it */
    private array $methodNames = [];

    /** @var array<string, bool> struct => whether it can change (see isMutableStruct()) */
    private array $mutableStructs = [];

    /** The receiver of the member access emitted last (struct members are only assigned through a variable). */
    private ?Emitted $memberReceiver = null;

    /**
     * The object a member or element is assigned through when it is a temporary (new Box().V = 5): PHP writes only
     * through variables and calls, so expr() wraps it in Op::writable(). See place().
     */
    private ?Expr $temporaryReceiver = null;

    /** The type indexed by the element access emitted last. */
    private ?Type $elementReceiver = null;

    /** The method of the call emitted last (F of F().X = 1, which C# names in CS1612). */
    private ?\SharpPhp\Semantics\MemberSymbol $lastCalled = null;

    /** The indexer of the last element access, as C# names it: "List<int>.this[int]" (null for an array's element). */
    private ?string $elementIndexer = null;

    /** @var list<string> the paths of the other files the class being emitted was written in */
    private array $otherSources = [];

    /** @var array<string, int>|null the members of the enum being emitted that have a value already */
    private ?array $enumValues = null;

    /** @var list<string> statements that turn PHP arrays passed to collection parameters into collections (see parameters()) */
    private array $paramConversions = [];

    /**
     * @param SemanticModel|null $model analysis mode (Compiler::analyze): record what names mean and
     *        go on after errors, so the editor learns as much as possible about code being typed
     */
    public function __construct(
        private readonly SymbolTable $symbols,
        private readonly TypeResolver $resolver,
        private readonly Declarator $declarator,
        private ?SemanticModel $model = null,
    ) {
        $this->scope = new Scope();
        $this->conversions = new Conversions($symbols);
        $this->access = new AccessRules($symbols);
        $this->argumentMatcher = new ArgumentMatcher();
        $this->extensions = new ExtensionMethods($symbols, $this->conversions);
        $this->signatures = new \SharpPhp\Semantics\Signatures($symbols);
        $this->flow = new FlowState();
    }

    /**
     * The PHP code of a source file: one file, and one more for each class with static initialization
     * (a static constructor or static fields with initializers), which runs when that class is first
     * used, as in C#.
     *
     * @return list<GeneratedFile>
     */
    public function emit(CompilationUnit $unit): array
    {
        $this->file = $unit->file;
        $files = [];

        $namespaces = $unit->namespaces;
        // (The top-level statements of a program that declares partial class Program are emitted in it.)
        $hasProgram = $unit->topLevelStatements !== [] && !$this->declarator->joinsProgram();

        foreach ($namespaces as $ns) {
            $this->ctx = $this->declarator->contextFor($unit, $ns);
            $phpNs = $this->ctx->phpNamespace();
            // Delegate types are function types to the compiler: no PHP class.
            $types = array_values(array_filter($ns->types, static fn(TypeDecl $t): bool => $t->kind !== 'delegate'));
            $declared = array_map(static fn(TypeDecl $t): string => Names::mangle($t->name), $types);
            if ($hasProgram && $phpNs === '') {
                $declared[] = Declarator::TOP_LEVEL_CLASS;
            }
            $this->imports = new Imports($phpNs, $declared);
            // Each class has a file of its own (PSR-1, PSR-4): the autoloader includes it, and runs its static
            // initialization, at the class's first use.
            foreach ($types as $decl) {
                $this->startFile();
                $this->ctx = $this->declarator->typeContext($unit, $ns, $decl);
                $this->tolerating(fn() => $this->emitType($decl));
                $files[] = $this->finishFile($unit->file, $phpNs, $this->declarator->symbolOf($decl)->fqn);
            }
            if ($hasProgram && $phpNs === '') {
                $this->ctx = $this->declarator->contextFor($unit, $ns);
                $this->startFile();
                $this->emitTopLevelProgram($unit);
                $files[] = $this->finishFile($unit->file, $phpNs, Declarator::TOP_LEVEL_CLASS);
                $hasProgram = false;
            }
        }

        if ($hasProgram) {
            $this->ctx = $this->declarator->contextFor($unit, null);
            $this->imports = new Imports('', [Declarator::TOP_LEVEL_CLASS]);
            $this->startFile();
            $this->emitTopLevelProgram($unit);
            $files[] = $this->finishFile($unit->file, '', Declarator::TOP_LEVEL_CLASS);
        }

        return $files;
    }

    /** Emits a member with the usings of the file it was written in, when that is another part of a partial type. */
    private function inOrigin(\SharpPhp\Syntax\Node $member, callable $emit): void
    {
        $origin = $this->classDecl !== null ? $this->declarator->originContext($member, $this->classDecl) : null;
        $this->tolerating($origin === null ? $emit : fn() => $this->inContext($origin, $emit));
    }

    /** Emits code written in another file: its names, its errors and its lines are that file's. */
    private function inContext(ResolutionContext $context, callable $emit): void
    {
        [$ctx, $file, $offset] = [$this->ctx, $this->file, CodeWriter::$sourceOffset];
        [$this->ctx, $this->file] = [$context, $context->file];
        $index = array_search($context->file->path, $this->otherSources, true);
        if ($context->file->path !== $file->path && $index === false) {
            $this->otherSources[] = $context->file->path;
            $index = count($this->otherSources) - 1;
        }
        CodeWriter::$sourceOffset = $index === false ? $offset : ((int) $index + 1) * GeneratedFile::SOURCE_LINES;
        try {
            $emit();
        } finally {
            [$this->ctx, $this->file, CodeWriter::$sourceOffset] = [$ctx, $file, $offset];
        }
    }

    private function startFile(): void
    {
        $this->otherSources = [];
        CodeWriter::$sourceOffset = 0;
        $this->w = new CodeWriter();
        $this->staticInitCalls = [];
        $this->methodNames = [];
    }

    private function finishFile(SourceFile $source, string $phpNamespace, string $class): GeneratedFile
    {
        $this->appendStaticInitCalls();

        return new GeneratedFile($source->path, ...$this->assemble([[$phpNamespace, $this->imports, $this->w]], $source), classes: [$class], names: $this->methodNames, otherSources: $this->otherSources);
    }

    /**
     * @param list<array{0: string, 1: Imports, 2: CodeWriter}> $blocks
     * @return array{code: string, lineMap: array<int, int>}
     */
    private function assemble(array $blocks, SourceFile $file): array
    {
        $out = new CodeWriter();
        $out->line('<?php');
        $out->line();
        $out->line('declare(strict_types=1);');
        $out->line();
        $out->line('// Generated by SharpPHP ' . self::VERSION . ' from ' . basename($file->path) . '. Do not edit.');
        $out->line();

        $bracketed = count($blocks) > 1;
        foreach ($blocks as $i => [$ns, $imports, $writer]) {
            if ($bracketed) {
                if ($i > 0) {
                    $out->line();
                }
                $out->line($ns === '' ? 'namespace {' : "namespace $ns {");
                $out->line();
            } elseif ($ns !== '') {
                $out->line("namespace $ns;");
                $out->line();
            }
            $uses = $imports->statements($writer->code());
            foreach ($uses as $use) {
                $out->line($use);
            }
            if ($uses !== []) {
                $out->line();
            }
            $out->append($writer);
            if ($bracketed) {
                $out->line();
                $out->line('}');
            }
        }

        return ['code' => $out->code(), 'lineMap' => $out->lineMap()];
    }

    private function appendStaticInitCalls(): void
    {
        if ($this->staticInitCalls === []) {
            return;
        }
        $this->w->sourceLine = 0;
        $this->w->line();
        foreach ($this->staticInitCalls as $call) {
            $this->w->line($call);
        }
    }

    // ------------------------------------------------------------------
    // Shared helpers
    // ------------------------------------------------------------------

    /** The method, accessor or lambda being emitted (statements only occur inside one). */
    private function currentFunction(): FunctionContext
    {
        return $this->fn ?? throw new \LogicException('Not emitting a function body');
    }

    /** The class being emitted (members only occur inside one). */
    private function currentClass(): TypeSymbol
    {
        return $this->class ?? throw new \LogicException('Not emitting a class');
    }

    private function classRef(string $fqn): string
    {
        // Every anonymous type is the one runtime class at run time.
        return $this->imports->name(Type::isAnonymousName($fqn) ? Type::ANONYMOUS_CLASS : $fqn);
    }

    /** Reference to a runtime helper class, e.g. runtime('Op') => Op (imported). */
    private function runtime(string $class): string
    {
        return $this->classRef(Names::RUNTIME_NAMESPACE . '\\' . $class);
    }

    private function typeDecl(Type $type): ?string
    {
        return $type->phpDeclaration(fn(string $fqn): string => $this->canHoldNumbers($this->symbols->find($fqn)) ? EnumNumbers::mark($fqn, $this->classRef($fqn)) : $this->classRef($fqn));
    }

    /**
     * The PHP type of a parameter or a result: a reference type (string, a class, an array, a delegate)
     * allows null, as in C#, where "string" without "?" is only an annotation (null is a warning).
     */
    private function signatureTypeDecl(Type $type): ?string
    {
        return $this->typeDecl($this->allowsNull($type) ? $type->withNullable() : $type);
    }

    /**
     * A new temporary variable of the function being emitted ($__t1, ...). Outside a function, where the code
     * must be a constant expression, there is none: SP0133.
     */
    private function temp(Node|Emitted $at): string
    {
        if ($this->fn === null) {
            throw $this->startError('SP0133', 'The expression being assigned must be constant', $at instanceof Node ? $at : ($this->classDecl ?? throw new \LogicException('Outside a function and a class')));
        }

        return $this->currentFunction()->temp();
    }

    /** A C# value type: a number, bool, char, an enum, or a struct (the runtime's DateTime and TimeSpan too). */
    private function isValueType(Type $type): bool
    {
        if ($type->isValueType()) {
            return true;
        }
        $symbol = $type->isClass() ? $this->symbolForType($type) : null;

        return $symbol !== null && ($symbol->isEnum() || $symbol->isStruct);
    }

    /** Whether C# lets null into the type at run time: every reference type. */
    private function allowsNull(Type $type): bool
    {
        if ($type->nullable || in_array($type->kind, ['string', 'array', 'iterable', 'closure'], true)) {
            return true;
        }
        // T of where T : Entity may be a class, and null (a T of where T : struct is a value).
        if ($type->kind === 'typeparam') {
            return !$type->valueParam;
        }
        if ($type->kind !== 'class') {
            return false;
        }
        $symbol = $this->symbolForType($type);

        return $symbol !== null && !$symbol->isEnum() && !$symbol->isStruct;
    }

    /**
     * A written type as a Type, resolved in the file's context with the class's and method's type parameters in
     * scope (SP0246 when it is not found); in analysis mode its classes are recorded for hover. The type arguments
     * of a generic class must meet its constraints (SP0452, SP0453, SP0310, SP0311, SP0315).
     */
    private function resolveType(TypeRef $ref): Type
    {
        $type = $this->resolver->resolve($ref, $this->ctx, $this->typeParamsInScope());
        if ($this->model !== null) {
            $this->recordTypeRef($ref, $type);
        }
        $this->requireTypeConstraints($type, $ref);

        return $type;
    }

    /** Box<int> of a class Box<T> where T : class: the type arguments meet its constraints, also in List<Box<int>>. */
    private function requireTypeConstraints(Type $type, TypeRef $ref): void
    {
        foreach ($type->args as $i => $arg) {
            $this->requireTypeConstraints($arg, $ref->args[$i] ?? $ref);
        }
        $symbol = $type->kind === 'class' && $type->args !== [] ? $this->symbols->symbolForType($type) : null;
        if ($symbol !== null && $symbol->constraints !== []) {
            $subst = [];
            $argumentsAt = [];
            foreach ($symbol->typeParams as $i => $param) {
                if (isset($type->args[$i])) {
                    $subst[$param] = $type->args[$i];
                    // (C# reports a type argument that breaks a constraint where it is: "int" of Box<int>.)
                    $argumentsAt[$param] = $ref->args[$i] ?? $ref;
                }
            }
            $this->requireConstraints($symbol->constraints, $subst, $symbol->displayName(), $ref, $argumentsAt);
        }
    }

    /** Analysis mode: the classes named in a type ("List<Person>": List and Person), for hover and go to definition. */
    private function recordTypeRef(TypeRef $ref, Type $type): void
    {
        if (str_starts_with($ref->name, '[')) {
            if (isset($ref->args[0])) {
                $this->recordTypeRef($ref->args[0], $type->element());
            }

            return;
        }
        $symbol = $type->kind === 'class' ? $this->symbolForType($type) : null;
        if ($symbol !== null && $ref->name !== '()') {
            $this->model?->reference($this->file, $ref, $ref->name, 'type', $type, symbol: $symbol);
        }
        foreach ($ref->args as $i => $arg) {
            if (isset($type->args[$i])) {
                $this->recordTypeRef($arg, $type->args[$i]);
            }
        }
    }

    /** @return array<string, Type> */
    private function typeParamsInScope(): array
    {
        return [...($this->class->typeParamTypes ?? []), ...($this->fn->typeParams ?? [])];
    }

    /**
     * An error at $at, where C# reports it: an expression where it starts (the left operand of a + b, as start()), a
     * member's name where it is (Count of list.Count, which C# looks up there); startError() for all of list.Count.
     */
    private function error(string $code, string $message, Node|Token $at): CompileError
    {
        [$line, $column] = match (true) {
            $at instanceof Token => [$at->line, $at->column],
            // (o?.Length: C# looks up ".Length", where its dot is.)
            $at instanceof MemberAccessExpr => $at->nullConditional && $at->dotLine > 0 ? [$at->dotLine, $at->dotColumn] : [$at->line, $at->column],
            default => $at->start(),
        };

        return CompileError::at($code, $message, $this->file, $line, $column);
    }

    /** Where the name of a declaration is ("x" of "foreach (var x in xs)", "L" of "goto L;"), else where it is. */
    private function nameAt(Node $at): Node
    {
        if ($at->nameLine === 0) {
            return $at;
        }
        $name = new \SharpPhp\Syntax\EmptyStmt();
        [$name->line, $name->column] = [$at->nameLine, $at->nameColumn];

        return $name;
    }

    /** An error about all of $at, where it starts: the value a conversion fails for, a property assigned to. */
    private function startError(string $code, string $message, Node $at): CompileError
    {
        return CompileError::at($code, $message, $this->file, ...$at->start());
    }

    /**
     * SP1061 for a member $what does not have, as C# words it.
     *
     * @param string $note what SharpPHP adds to C#'s message
     */
    private function noDefinition(string $what, string $name, Node $at, string $note = ''): CompileError
    {
        return $this->error('SP1061', "'$what' does not contain a definition for '$name' and no accessible extension method '$name' accepting a first argument of type '$what' could be found (are you missing a using directive or an assembly reference?)$note", $at);
    }

    /** A rule violation reported where the rule points, or else at $at. */
    private function violation(Violation $violation, Node $at): CompileError
    {
        return $this->error($violation->code, $violation->message, $violation->at ?? $at);
    }

    private function wrap(Emitted $e, int $minPrec): string
    {
        return $e->prec < $minPrec ? '(' . $e->code . ')' : $e->code;
    }

    /**
     * Runs $callback inside a new lexical scope.
     *
     * @template R
     * @param callable(): R $callback
     * @return R
     */
    private function inScope(callable $callback, ?LambdaContext $lambda = null): mixed
    {
        $outer = $this->scope;
        $this->scope = new Scope($outer, $lambda);
        try {
            return $callback();
        } finally {
            $this->scope = $outer;
        }
    }

    /** @param 'parameter'|'const'|'foreach'|'using'|null $kind */
    private function declareLocal(string $name, Type $type, Node $at, bool $assigned = true, ?string $kind = null): void
    {
        if ($name === 'this') {
            throw $this->error('SP1001', "'this' cannot be used as a variable name", $at);
        }
        $scope = $this->scope->declarations();
        $hidesParameter = $scope->declaresLocally($name) && $scope->ownKind($name) === 'parameter' && $kind !== 'parameter';
        // (C# reports a name declared twice at the name: "x" of "foreach (var x in ...)".)
        $named = $this->nameAt($at);
        if (($scope->declaresLocally($name) || $this->scope->declaresLocally($name)) && !$hidesParameter) {
            throw $this->error('SP0128', "A local variable or function named '$name' is already defined in this scope", $named);
        }
        if ($hidesParameter || $scope->hidesEnclosing($name)) {
            throw $this->error('SP0136', "A local or parameter named '$name' cannot be declared in this scope because that name is used in an enclosing local scope to define a local or parameter", $named);
        }
        $scope->declare($name, $type, $kind);
        $this->flow->declare($scope, $name, $assigned);
        $this->model?->localDeclared($this->file, $scope->id, $name, $at);
        if ($this->model !== null) {
            // The name where it is declared, for coloring, find usages and rename: on the line, at the node or after it.
            $line = $at->nameLine > 0 ? $at->nameLine : $at->line;
            $text = $this->file->line($line);
            $from = strlen(mb_substr($text, 0, max(0, ($at->nameLine > 0 ? $at->nameColumn : $at->column) - 1)));
            if (preg_match('/(?<![A-Za-z0-9_@])@?' . preg_quote($name, '/') . '(?![A-Za-z0-9_])/', $text, $m, PREG_OFFSET_CAPTURE, $from) === 1) {
                $place = clone $at;
                $place->line = $line;
                $place->column = mb_strlen(substr($text, 0, $m[0][1])) + 1;
                $this->model->reference($this->file, $place, $name, $kind === 'parameter' ? 'parameter' : 'local', $type, declaration: [$this->file->path, $at->line, $at->column]);
            }
        }
    }

    /**
     * Runs $emit; in analysis mode an error in it is recorded and emission goes on with what follows
     * (the next statement or member), as an IDE needs. Otherwise the error stops the file.
     *
     * @param bool $ends whether what $emit emits ends the code that follows it (a return statement), error or not
     */
    private function tolerating(callable $emit, bool $ends = false): void
    {
        if ($this->model === null) {
            $emit();

            return;
        }
        try {
            $emit();
        } catch (CompileError $e) {
            array_push($this->model->errors, ...$e->diagnostics);
            if ($ends) {
                $this->flow->markUnreachable();
            }
        }
    }

    /** Analysis mode: what a member access's receiver is ("user" in user.Name), for completion after the dot. */
    private function recordReceiver(Node $memberName, Emitted $target): void
    {
        $this->model?->receiver(
            $this->file,
            $memberName,
            $target->kind,
            $target->type,
            $target->symbol ?? $this->symbolForType($target->type),
            $target->namespace,
            $this->class,
            $this->ctx,
        );
    }

    /** Analysis mode: what a name or member name refers to, for hover and go to definition. */
    private function recordReference(Node $at, string $name, Emitted $result): void
    {
        if ($this->model === null) {
            return;
        }
        $member = $result->member;
        if ($member !== null) {
            $this->model->reference($this->file, $at, $name, $member->kind, $member->type, $member);
        } elseif ($result->kind === 'type' && $result->symbol !== null) {
            $this->model->reference($this->file, $at, $name, 'type', $result->type, symbol: $result->symbol);
        } elseif ($result->kind === 'namespace') {
            $this->model->reference($this->file, $at, $name, 'namespace', Type::mixed());
        }
    }

    /** Definite assignment: "int x; Console.WriteLine(x);" does not compile in C#. */
    private function requireAssigned(string $name, Node $at): void
    {
        if ($this->flow->isUnassigned($this->scope, $name)) {
            throw $this->error('SP0165', "Use of unassigned local variable '$name'", $at);
        }
    }

    private function markAssigned(\SharpPhp\Syntax\Expr $target): void
    {
        if ($target instanceof \SharpPhp\Syntax\NameExpr) {
            $this->flow->assign($this->scope, $target->name);
        }
    }
}
