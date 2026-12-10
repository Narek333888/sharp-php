<?php

declare(strict_types=1);

namespace SharpPhp\Compiler;

use SharpPhp\Semantics\DocComment;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\ResolutionContext;
use SharpPhp\Semantics\Signatures;
use SharpPhp\Semantics\SymbolTable;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeResolver;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\CompilationUnit;
use SharpPhp\Syntax\FieldDecl;
use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\NamespaceDecl;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\PropertyDecl;
use SharpPhp\Syntax\TypeDecl;

/**
 * Builds symbols for all project types before any code is emitted, so that every file
 * can see every other file's classes (like a C# project compilation).
 */
final class Declarator
{
    public const TOP_LEVEL_CLASS = 'Program';

    /** @var array<int, TypeSymbol> spl_object_id(TypeDecl) => symbol */
    private array $symbolsByDecl = [];

    /** @var array<string, SourceFile> lowercased FQN => the file that declares the type */
    private array $fileOf = [];

    /** The program reads JSON: classes list the types of their members. */
    public bool $usesDeserialize = false;

    /** @var array<string, array<string, \SharpPhp\Syntax\Expr>> */
    private array $usages = [];

    /** @var list<array{0: Node, 1: TypeSymbol}> */
    private array $topLevelStatements = [];

    /** @var list<array{0: MethodDecl, 1: TypeSymbol}> */
    private array $topLevelFunctions = [];

    /** @var array<int, array{0: MethodDecl, 1: TypeSymbol, 2: MemberSymbol}> the generic local functions that are closures */
    private array $genericClosures = [];

    /** The program reads the members of its types. */
    public bool $usesReflection = false;

    /** The program may write JSON. */
    public bool $usesJson = false;

    /** The program may write and read public fields in JSON (JsonSerializerOptions.IncludeFields). */
    public bool $usesIncludeFields = false;

    /** @var list<\SharpPhp\Syntax\UsingDirective> global using X; of any file */
    private array $globalUsings = [];

    /** @var list<array{0: TypeDecl, 1: TypeSymbol}> the types with nested types */
    private array $withNested = [];

    /** @var array<int, MemberSymbol> */
    private array $propertiesByDecl = [];

    /** @var array<int, true> */
    private array $leftOut = [];

    /** @var array<string, TypeDecl> */
    private array $declarationOf = [];

    /** @var array<string, list<MemberSymbol>> the explicit implementations of collection interfaces met so far */
    private array $pendingExplicit = [];

    /** @var array<int, MemberSymbol> methods and constructors by their declaration */
    private array $membersByDecl = [];

    /** @var list<array{type: TypeSymbol, file: SourceFile, node: Node, topLevel?: true}> */
    private array $entryPoints = [];

    /**
     * partial class Program in the global namespace of a program with top-level statements: the class that they are
     * the Main of, as C# has it (see register()).
     */
    private ?TypeDecl $programDecl = null;

    private ?SourceFile $programFile = null;

    /** The file with the top-level statements, once registered. */
    private ?CompilationUnit $topLevelUnit = null;

    /** The top-level statements, registered before partial class Program: Main joins it when it is registered. */
    private ?CompilationUnit $pendingTopLevel = null;

    /** @var array<string, list<string>> record => the names of its positional parameters */
    private array $recordParamNames = [];

    private readonly Signatures $signatures;

    public function __construct(
        private readonly SymbolTable $symbols,
        private readonly TypeResolver $resolver,
        private readonly TypeLowering $lowering = new TypeLowering(),
    ) {
        $this->signatures = new Signatures($symbols);
    }

    /** @param list<CompilationUnit> $units */
    public function useGlobalUsings(array $units): void
    {
        foreach ($units as $unit) {
            $this->usesDeserialize = $this->usesDeserialize || str_contains($unit->file->text, 'Deserialize');
            $this->usesReflection = $this->usesReflection || preg_match('/GetPropert|GetField|GetMethod|GetMember|GetConstructor|GetParameters|ReturnType/', $unit->file->text) === 1;
            $this->usesJson = $this->usesJson || preg_match('/Json|Results|WebApp/', $unit->file->text) === 1;
            $this->usesIncludeFields = $this->usesIncludeFields || str_contains($unit->file->text, 'IncludeFields');
        }
        // Top-level statements are the Main of a class Program of the global namespace that the program declares.
        if (array_filter($units, static fn(CompilationUnit $u): bool => $u->topLevelStatements !== []) !== []) {
            foreach ($units as $unit) {
                foreach ($unit->namespaces as $ns) {
                    foreach ($ns->name === '' ? $ns->types : [] as $decl) {
                        if ($decl->name === self::TOP_LEVEL_CLASS && $decl->typeParams === [] && $decl->container === null) {
                            [$this->programDecl, $this->programFile] = [$decl, $unit->file];
                        }
                    }
                }
            }
        }
        foreach ($units as $unit) {
            foreach ($unit->usings as $using) {
                if ($using->isGlobal) {
                    $this->globalUsings[] = $using;
                }
            }
        }
    }

    /** Phase 1: register type names. */
    public function register(CompilationUnit $unit): void
    {
        foreach ($unit->namespaces as $ns) {
            $phpNs = Names::phpNamespace($ns->name);
            $this->symbols->addNamespace($phpNs);
            foreach ($ns->types as $decl) {
                $kind = match ($decl->kind) {
                    'interface' => 'interface',
                    'enum' => 'enum',
                    'delegate' => 'delegate',
                    default => 'class',
                };
                $fqn = ($phpNs === '' ? '' : $phpNs . '\\') . Names::mangle($decl->name);
                $symbol = new TypeSymbol($kind, $fqn, false);
                $symbol->isRecord = $decl->kind === 'record' || $decl->isRecordStruct;
                $symbol->isFlags = $decl->isFlags;
                $this->recordParamNames[$symbol->fqn] = array_map(static fn(\SharpPhp\Syntax\Parameter $p): string => $p->name, $decl->recordParams);
                $symbol->positional = $this->recordParamNames[$symbol->fqn];
                $symbol->isStruct = $decl->kind === 'struct';
                $symbol->isAbstract = in_array('abstract', $decl->modifiers, true);
                $symbol->isSealed = in_array('sealed', $decl->modifiers, true) || $decl->kind === 'struct';
                $symbol->isStatic = in_array('static', $decl->modifiers, true);
                $symbol->typeParams = $decl->typeParams;
                $symbol->variance = $decl->variance;
                $symbol->outerTypeParams = $decl->outerTypeParams;
                $symbol->container = $decl->container !== null ? Names::phpClass($decl->container) : null;
                // (A nested type is in a namespace named after the type it is nested in: see TypeLowering.)
                $symbol->namespace = $decl->container !== null ? $this->symbols->find(Names::phpClass($decl->container))->namespace ?? $ns->name : $ns->name;
                $symbol->isPrivate = $decl->container !== null && self::visibility($decl->modifiers) === 'private';
                $symbol->access = self::accessText($decl->modifiers, $decl->container !== null ? 'private' : 'internal');
                $symbol->location = [$unit->file->path, $decl->nameLine ?: $decl->line, $decl->nameColumn ?: $decl->column];
                $this->fileOf[strtolower($symbol->fqn)] = $unit->file;
                $symbol->doc = $decl->doc;
                $this->usages[$symbol->fqn] = $decl->attribute('AttributeUsage')->properties ?? [];
                if ($decl->kind === 'delegate') {
                    // Resolved where it is used (TypeResolver), maybe before phase 2 reaches it.
                    $symbol->delegateDecl = $decl;
                    $symbol->delegateContext = $this->contextFor($unit, $ns);
                }
                $existing = $this->symbols->declare($symbol);
                if ($existing !== null) {
                    throw $this->error('SP0101', count($existing->typeParams) !== count($decl->typeParams)
                        ? self::sameClassMessage($decl->name)
                        : "The namespace '" . ($ns->name === '' ? '<global namespace>' : $ns->name) . "' already contains a definition for '{$decl->name}'", $unit->file, $decl);
                }
                $this->symbolsByDecl[spl_object_id($decl)] = $symbol;
                if ($decl === $this->programDecl && $this->pendingTopLevel !== null) {
                    $this->addTopLevelMain($this->pendingTopLevel, $symbol);
                    $this->pendingTopLevel = null;
                }
            }
        }

        if ($unit->topLevelStatements !== []) {
            if ($this->topLevelUnit !== null) {
                throw $this->error('SP8802', 'Only one compilation unit can have top-level statements', $unit->file, $unit->topLevelStatements[0]);
            }
            $this->topLevelUnit = $unit;
            if ($this->programDecl !== null) {
                $this->checkProgramDecl($this->programDecl, $this->programFile ?? $unit->file);
                $symbol = $this->symbolsByDecl[spl_object_id($this->programDecl)] ?? null;
                if ($symbol === null) {
                    $this->pendingTopLevel = $unit;
                } else {
                    $this->addTopLevelMain($unit, $symbol);
                }

                return;
            }
            $symbol = new TypeSymbol('class', self::TOP_LEVEL_CLASS, false);
            if ($this->symbols->declare($symbol) !== null) {
                throw $this->error('SP0101', self::sameClassMessage(self::TOP_LEVEL_CLASS), $unit->file, $unit->topLevelStatements[0]);
            }
            $this->addTopLevelMain($unit, $symbol);
        }
    }

    /** Box and Box<T>, which C# tells apart by their type parameters: PHP has no generic classes. */
    private static function sameClassMessage(string $name): string
    {
        return "Types named '$name' with different numbers of type parameters would be one PHP class, which has no type parameters: rename one of them";
    }

    /** The Main of top-level statements, a method of Program, and the program's entry point. */
    private function addTopLevelMain(CompilationUnit $unit, TypeSymbol $symbol): void
    {
        $symbol->addMember(new MemberSymbol('method', 'Main', true, Type::void(), $symbol, [
            new ParameterSymbol('args', Type::array(Type::string())),
        ]));
        $this->symbolsByDecl[spl_object_id($unit)] = $symbol;
        $this->entryPoints[] = ['type' => $symbol, 'file' => $unit->file, 'node' => $unit->topLevelStatements[0], 'topLevel' => true];
    }

    /**
     * The class Program next to top-level statements, which C# makes a part of the class of their Main: a partial
     * class (CS0260, CS0261, CS0101). Its own Main, which C# ignores (warning CS7022), would be a second main() of
     * the PHP class.
     */
    private function checkProgramDecl(TypeDecl $decl, SourceFile $file): void
    {
        if (in_array($decl->kind, ['enum', 'delegate'], true)) {
            throw $this->error('SP0101', "The namespace '<global namespace>' already contains a definition for '{$decl->name}'", $file, $decl);
        }
        if ($decl->kind !== 'class') {
            throw $this->error('SP0261', "Partial declarations of '{$decl->name}' must be all classes, all record classes, all structs, all record structs, or all interfaces", $file, $decl);
        }
        if (!in_array('partial', $decl->modifiers, true)) {
            throw $this->error('SP0260', "Missing partial modifier on declaration of type '{$decl->name}'; another partial declaration of this type exists", $file, $decl);
        }
        foreach ($decl->members as $member) {
            if ($member instanceof MethodDecl && $member->name === 'Main') {
                throw $this->error('SP7022', "The entry point of the program is global code: 'Program.Main()' would be a second Main of Program (C# ignores it with a warning); rename it", $file, $member);
            }
        }
    }

    /** Whether the top-level statements are the Main of a partial class Program that the program declares. */
    public function joinsProgram(): bool
    {
        return $this->programDecl !== null;
    }

    /**
     * Whether a class is the one that top-level statements are the Main of, as partial class Program: the file
     * with them.
     */
    public function topLevelUnitOf(TypeSymbol $symbol): ?CompilationUnit
    {
        return $this->programDecl !== null && $this->topLevelUnit !== null && ($this->symbolsByDecl[spl_object_id($this->programDecl)] ?? null) === $symbol
            ? $this->topLevelUnit
            : null;
    }

    /** Phase 2: resolve base types and members. */
    public function define(CompilationUnit $unit): void
    {
        foreach ($unit->namespaces as $ns) {
            foreach ($ns->types as $decl) {
                $ctx = $this->typeContext($unit, $ns, $decl);
                if ($decl->kind === 'delegate') {
                    // Check the signature's types now (TypeResolver resolves it where it is used).
                    $this->resolver->resolve((new \SharpPhp\Syntax\TypeRef($decl->name, array_map(static fn(string $t): \SharpPhp\Syntax\TypeRef => new \SharpPhp\Syntax\TypeRef($t, [], false), $decl->typeParams), false))->at($decl), $ctx, array_fill_keys($decl->typeParams, Type::mixed()));
                    continue;
                }
                $this->defineType($decl, $this->symbolOf($decl), $ctx);
                if ($decl->variance !== []) {
                    $this->checkVariance($decl, $this->symbolOf($decl), $ctx->file);
                }
            }
        }
        foreach ($unit->topLevelStatements as $statement) {
            $this->topLevelStatements[] = [$statement, $this->symbolOf($unit)];
        }
        if ($unit->localFunctions !== [] && $unit->topLevelStatements !== []) {
            $this->defineTopLevelFunctions($unit);
        }
    }

    /** The local functions of top-level statements: private static methods of Program, next to Main. */
    private function defineTopLevelFunctions(CompilationUnit $unit): void
    {
        $symbol = $this->symbolOf($unit);
        $ctx = $this->contextFor($unit, null);
        $names = ['main' => 'Main'];
        // (The members of partial class Program: a method of the same name would be a second one.)
        foreach ($this->programDecl->members ?? [] as $member) {
            foreach ($member instanceof FieldDecl ? $member->declarators : [$member] as $named) {
                if ($named instanceof MethodDecl || $named instanceof PropertyDecl || $named instanceof \SharpPhp\Syntax\VarDeclarator) {
                    $names[strtolower($named->name)] ??= '';
                }
            }
        }
        foreach ($unit->localFunctions as $function) {
            $key = strtolower($function->name);
            if (isset($names[$key])) {
                throw $this->error('SP0128', match ($names[$key]) {
                    '' => "Program already has a member named '{$function->name}', and local functions of top-level statements are compiled to methods of Program: rename the local function",
                    $function->name => "A local variable or function named '{$function->name}' is already defined in this scope",
                    default => "A local function named '{$function->name}' is already declared in the top-level statements (local functions are compiled to methods of Program, whose names are case-insensitive)",
                }, $unit->file, $function);
            }
            $names[$key] = $function->name;
            $typeParams = $this->typeParamsOf($function, $ctx);
            $method = new MemberSymbol(
                'method',
                $function->name,
                true,
                $this->resolver->resolve($function->returnType ?? throw new \LogicException('Local functions have a return type'), $ctx, $typeParams),
                $symbol,
                $this->parameterSymbols($function, $ctx, $typeParams),
                $function->typeParams,
                'private',
            );
            $method->isLocalFunction = true;
            $method->returnsRef = $function->returnsRef;
            $method->constraints = $this->constraintsOf($function, $ctx, $typeParams);
            $this->membersByDecl[spl_object_id($function)] = $method;
            $this->topLevelFunctions[] = [$function, $symbol];
            $this->add($symbol, $method, $unit->file, $function);
        }
    }

    /**
     * C#'s variance safety: in "interface IBox<out T>", T may only be produced (returned), never
     * consumed (a parameter); in "ISink<in T>" the other way round. A property with get and set, and
     * ref/out parameters, need invariant types.
     */
    private function checkVariance(TypeDecl $decl, TypeSymbol $symbol, SourceFile $file): void
    {
        $owner = $symbol->displayName();
        foreach ($decl->members as $node) {
            if (!($node instanceof MethodDecl && $node->kind === 'method') && !$node instanceof PropertyDecl) {
                continue;
            }
            $member = $symbol->members[$node->name] ?? null;
            if ($member === null) {
                continue;
            }
            if ($node instanceof MethodDecl) {
                $where = "$owner.{$member->name}(" . implode(', ', array_map(static fn(ParameterSymbol $p): string => $p->type->display(), $member->params)) . ')';
                // (Each reported at the type that breaks it, as C# does: "T" of "void Put(T item)".)
                $checks = [[$member->type, 1, $node->returnType ?? $node]];
                foreach ($member->params as $i => $param) {
                    $checks[] = [$param->type, in_array($param->modifier, ['ref', 'out'], true) ? 0 : -1, $node->params[$i]->type ?? $node];
                }
            } else {
                $kinds = array_map(static fn($a): string => $a->kind, $node->accessors);
                $get = $node->accessors === [] || in_array('get', $kinds, true);
                $set = in_array('set', $kinds, true) || in_array('init', $kinds, true);
                $where = "$owner.{$member->name}";
                $checks = [[$member->type, $get && $set ? 0 : ($get ? 1 : -1), $node->type]];
            }
            foreach ($checks as [$type, $position, $at]) {
                $violation = $this->varianceViolation($type, $position, $symbol);
                if ($violation !== null) {
                    [$name, $variance, $required] = $violation;
                    $validity = match ($required) {
                        1 => 'covariantly',
                        -1 => 'contravariantly',
                        default => 'invariantly',
                    };
                    $is = $variance === 'out' ? 'covariant' : 'contravariant';
                    throw $this->error('SP1961', "Invalid variance: The type parameter '$name' must be $validity valid on '$where'. '$name' is $is.", $file, $at);
                }
            }
        }
    }

    /**
     * A variant type parameter of $owner used where its variance does not allow it, with the position
     * it would need (1 covariant, -1 contravariant, 0 invariant).
     *
     * @return array{0: string, 1: 'in'|'out', 2: int}|null
     */
    private function varianceViolation(Type $type, int $position, TypeSymbol $owner): ?array
    {
        switch ($type->kind) {
            case 'typeparam':
                $variance = $owner->variance[(string) $type->param] ?? null;
                if (($variance === 'out' && $position !== 1) || ($variance === 'in' && $position !== -1)) {
                    return [(string) $type->param, $variance, $position];
                }

                return null;
            case 'array':
            case 'iterable':
                return $this->varianceViolation($type->element(), $position, $owner);
            case 'closure':
                $last = count($type->args) - 1;
                foreach ($type->args as $i => $arg) {
                    if ($i === $last && $arg->kind === 'void') {
                        continue;
                    }
                    $violation = $this->varianceViolation($arg, $i === $last ? $position : -$position, $owner);
                    if ($violation !== null) {
                        return $violation;
                    }
                }

                return null;
            case 'class':
                $generic = $this->symbols->find((string) $type->class);
                foreach ($type->args as $i => $arg) {
                    $variance = $generic !== null ? ($generic->variance[$generic->typeParams[$i] ?? ''] ?? null) : null;
                    $inner = match ($variance) {
                        'out' => $position,
                        'in' => -$position,
                        default => 0,
                    };
                    $violation = $this->varianceViolation($arg, $inner, $owner);
                    if ($violation !== null) {
                        return $violation;
                    }
                }

                return null;
            default:
                return null;
        }
    }







    /** What names mean in a type's declaration: the types nested in it are in scope without a qualifier. */
    public function typeContext(CompilationUnit $unit, NamespaceDecl $ns, TypeDecl $decl): ResolutionContext
    {
        $context = $this->contextFor($unit, $ns);
        $namespace = $decl->nested === [] ? $ns->name : ($ns->name === '' ? '' : $ns->name . '.') . $decl->name;
        $class = isset($this->symbolsByDecl[spl_object_id($decl)]) ? $this->symbolOf($decl)->fqn : null;

        return new ResolutionContext($context->file, $namespace, $context->usings, $context->aliases, $class, $context->statics, $context->typeAliases);
    }

    /** The context of a member that another part of its partial type declares; null for the first part's. */
    public function originContext(\SharpPhp\Syntax\Node $node, TypeDecl $decl): ?ResolutionContext
    {
        $origin = $this->lowering->originOf($node);

        return $origin !== null ? $this->typeContext($origin[0], $origin[1], $decl) : null;
    }

    public function contextFor(CompilationUnit $unit, ?NamespaceDecl $ns): ResolutionContext
    {
        $usings = [];
        $aliases = [];
        $statics = [];
        $typeAliases = [];
        foreach ([...$this->globalUsings, ...$unit->usings, ...($ns->usings ?? [])] as $using) {
            if ($using->alias !== null && $using->type !== null) {
                $typeAliases[$using->alias] = $using->type;
            } elseif ($using->alias !== null) {
                $aliases[$using->alias] = $using->name;
            } elseif ($using->isStatic) {
                $statics[] = $using->name;
            } else {
                $usings[] = $using->name;
            }
        }

        return new ResolutionContext($unit->file, $ns->name ?? '', $usings, $aliases, null, $statics, $typeAliases);
    }

    public function symbolOf(TypeDecl|CompilationUnit $decl): TypeSymbol
    {
        return $this->symbolsByDecl[spl_object_id($decl)];
    }

    /** An explicit implementation that repeats another member (see addExplicit()). */
    public function isLeftOut(\SharpPhp\Syntax\Node $decl): bool
    {
        return isset($this->leftOut[spl_object_id($decl)]);
    }

    public function propertyOf(PropertyDecl $decl): ?MemberSymbol
    {
        return $this->propertiesByDecl[spl_object_id($decl)] ?? null;
    }

    /**
     * @param array<string, Type> $typeParams
     * @return list<ParameterSymbol>
     */
    public function parametersOf(MethodDecl $method, ResolutionContext $ctx, array $typeParams): array
    {
        return $this->parameterSymbols($method, $ctx, $typeParams);
    }

    /** The symbol of a method or constructor of the project. */
    /** The declaration of a type of the program. */
    public function declarationOf(TypeSymbol $symbol): ?TypeDecl
    {
        return $this->declarationOf[$symbol->fqn] ?? null;
    }

    public function memberOf(MethodDecl $decl): ?MemberSymbol
    {
        return $this->membersByDecl[spl_object_id($decl)] ?? null;
    }

    /** @return list<array{type: TypeSymbol, file: SourceFile, node: Node, topLevel?: true}> */
    public function entryPoints(): array
    {
        // With top-level statements, the Main of a class is no entry point (C#'s warning CS7022).
        $topLevel = array_values(array_filter($this->entryPoints, static fn(array $e): bool => isset($e['topLevel'])));

        return $topLevel !== [] ? $topLevel : $this->entryPoints;
    }

    /** The constraints that are not types: where T : class, struct, new(), notnull, unmanaged. */
    public const SPECIAL_CONSTRAINTS = ['class', 'struct', 'new()', 'notnull', 'unmanaged'];

    /**
     * The constraints of $decl's type parameters: the special ones by name, the others as types.
     *
     * @param array<string, Type> $typeParams
     * @return array<string, list<string|Type>>
     */
    public function constraintsOf(TypeDecl|MethodDecl $decl, ResolutionContext $ctx, array $typeParams): array
    {
        $constraints = [];
        foreach ($decl->constraints as $name => $refs) {
            foreach ($refs as $ref) {
                $constraints[$name][] = in_array($ref->name, self::SPECIAL_CONSTRAINTS, true) ? $ref->name : $this->resolver->resolve($ref, $ctx, $typeParams);
            }
        }

        return $constraints;
    }

    /**
     * Type parameters in scope inside $decl: the outer ones plus its own, with their class constraints.
     *
     * @param array<string, Type> $outer
     * @return array<string, Type>
     */
    public function typeParamsOf(TypeDecl|MethodDecl $decl, ResolutionContext $ctx, array $outer = []): array
    {
        $result = $outer;
        foreach ($decl->typeParams as $name) {
            $result[$name] = Type::typeParam($name);
        }
        foreach ($decl->typeParams as $name) {
            $constraint = null;
            foreach ($decl->constraints[$name] ?? [] as $ref) {
                if (in_array($ref->name, self::SPECIAL_CONSTRAINTS, true)) {
                    continue;
                }
                $type = $this->resolver->resolve($ref, $ctx, $result);
                // INumber<T> says which operators T has, not what class its values are.
                if ($type->isClass() && \SharpPhp\Semantics\Conversions::numericInterface($type) === null) {
                    $constraint = $type->class;
                    break;
                }
            }
            $special = array_map(static fn($ref): string => $ref->name, $decl->constraints[$name] ?? []);
            $result[$name] = Type::typeParam($name, $constraint, array_intersect(['struct', 'unmanaged'], $special) !== []);
        }

        return $result;
    }

    /**
     * Phase 2 for one class, struct, interface, record or enum: resolves its type parameters, constraints and base list
     * (SP0527, SP0509, SP0709, SP1721, SP1722), then declares its members: a record's positional properties, enum
     * cases, fields and events (SP0066), properties and methods. Overloaded methods and constructors are SP0111, a
     * local function clashing with a member SP0128, a finalizer in a static class SP0711; a static Main is recorded as
     * an entry point.
     */
    private function defineType(TypeDecl $decl, TypeSymbol $symbol, ResolutionContext $ctx): void
    {
        $this->declarationOf[$symbol->fqn] = $decl;
        $typeParams = $this->typeParamsOf($decl, $ctx);
        $symbol->typeParamTypes = $typeParams;
        $symbol->constraints = $this->constraintsOf($decl, $ctx, $typeParams);
        if ($decl->kind !== 'enum') {
            $this->defineBaseTypes($decl, $symbol, $ctx, $typeParams);
        }
        $this->definePositionalProperties($decl, $symbol, $ctx, $typeParams);
        foreach ($decl->enumMembers as $member) {
            $case = new MemberSymbol('case', $member->name, true, Type::class($symbol->fqn), $symbol);
            $case->doc = $member->doc;
            $this->add($symbol, $case, $ctx->file, $member);
        }

        $defaultVisibility = $decl->kind === 'interface' ? 'public' : 'private';
        /** @var array<string, true|'local'> $methodNames the methods declared so far, by lower-case name */
        $methodNames = [];
        foreach ($decl->members as $member) {
            $memberContext = $this->originContext($member, $decl) ?? $ctx;
            match (true) {
                $member instanceof FieldDecl => $this->defineField($decl, $symbol, $member, $memberContext, $typeParams, $defaultVisibility),
                $member instanceof \SharpPhp\Syntax\EventDecl => $this->defineEvent($decl, $symbol, $member, $memberContext, $typeParams, $defaultVisibility),
                $member instanceof PropertyDecl => $this->defineProperty($decl, $symbol, $member, $memberContext, $typeParams, $defaultVisibility),
                $member instanceof MethodDecl => $this->defineMethodMember($decl, $symbol, $member, $memberContext, $typeParams, $defaultVisibility, $methodNames),
                default => null,
            };
        }
        if ($symbol->isRecord) {
            $this->addPrintMembers($decl, $symbol, $methodNames);
        }
        $this->checkOperators($decl, $symbol, $ctx->file);
        if ($decl->nested !== []) {
            $this->withNested[] = [$decl, $symbol];
        }
    }

    /**
     * C#'s PrintMembers(StringBuilder) of a record that declares none, which its ToString() calls: protected and
     * virtual, an override of a base record's, and private in a record struct and in a sealed record without a base
     * record. A record can override it, call it and call base.PrintMembers(builder) as in C#.
     *
     * @param array<string, true|'local'> $methodNames the methods it declares, by lower-case name
     */
    private function addPrintMembers(TypeDecl $decl, TypeSymbol $symbol, array $methodNames): void
    {
        if (isset($symbol->members['PrintMembers']) || isset($methodNames['printmembers'])) {
            return;
        }
        $base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null;
        $derived = $base !== null && $base->isRecord && !$base->external;
        $private = $decl->isRecordStruct || ($symbol->isSealed && !$derived);
        $method = new MemberSymbol('method', 'PrintMembers', false, Type::bool(), $symbol, [
            new ParameterSymbol('builder', Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Text\\StringBuilder')),
        ], [], $private ? 'private' : 'protected');
        $method->access = $method->visibility;
        $method->isOverride = $derived;
        $method->isVirtual = !$private;
        $symbol->addMember($method);
    }

    /**
     * The base list of a class, struct, interface or record: its base class and interfaces (IEnumerable<T> makes it a
     * PHP IteratorAggregate), with C#'s errors for what cannot be a base (SP0527, SP0509, SP0709, SP1721, SP1722), for
     * cycles (SP0146, SP0529), and SP1010 for one generic interface implemented twice.
     *
     * @param array<string, Type> $typeParams
     */
    private function defineBaseTypes(TypeDecl $decl, TypeSymbol $symbol, ResolutionContext $ctx, array $typeParams): void
    {
        $file = $ctx->file;
        foreach ($decl->baseTypes as $ref) {
            $type = $this->resolver->resolve($ref, $this->originContext($ref, $decl) ?? $ctx, $typeParams);
            if ($type->kind === 'iterable' && $type->isNonGeneric() && $type->collectionInterface() === 'IDictionary') {
                throw $this->error('SP1010', "Implementing System.Collections.IDictionary is not supported: implement IDictionary<TKey, TValue>, or derive from Dictionary<TKey, TValue> or Hashtable", $file, $ref);
            }
            if ($type->kind === 'iterable') {
                // IEnumerable<T>: PHP's IteratorAggregate, so that foreach and PHP code can go through it.
                $symbol->sequences[] = $type;
                if ($symbol->elementType === null || $symbol->elementType->isUnknown()) {
                    $symbol->elementType = $type->element();
                }
                foreach (['IteratorAggregate', ...($type->collectionInterface() !== 'IEnumerable' ? ['Countable'] : [])] as $php) {
                    if (!in_array($php, $symbol->interfaces, true)) {
                        $symbol->interfaces[] = $php;
                    }
                }
                continue;
            }
            $base = $type->isClass() ? $this->symbols->find((string) $type->class) : null;
            if ($base === null) {
                throw $this->error('SP0527', "Type '{$type->display()}' in the base list is not a class or interface", $file, $ref);
            }
            // "class A : B" and "class B : A": reported here, and not recorded, so that nothing walks in circles.
            if ($this->symbols->isSubtypeOf($base->fqn, $symbol->fqn)) {
                throw $this->cycle($symbol, $base, $file, $decl);
            }
            $previous = $symbol->supertypeArgs[strtolower($base->fqn)] ?? null;
            // IComparable<T> and IComparable: two interfaces in C#, one PHP marker interface (no methods to tell apart).
            if ($previous !== null && in_array($base->fqn, Type::SCALAR_INTERFACES, true) && ($previous === []) !== ($type->args === [])) {
                $symbol->nonGenericInterfaces[strtolower($base->fqn)] = true;
                $symbol->supertypeArgs[strtolower($base->fqn)] = $type->args === [] ? $previous : $type->args;
                continue;
            }
            if ($previous !== null && $base->typeParams !== [] && array_map($this->signatures->identity(...), $previous) !== array_map($this->signatures->identity(...), $type->args)) {
                throw $this->error('SP1010', "'{$symbol->displayName()}' implements '{$base->displayName()}' with different type arguments, which PHP has no way to tell apart", $file, $ref);
            }
            $symbol->supertypeArgs[strtolower($base->fqn)] = $type->args;
            if ($type->args === [] && in_array($base->fqn, Type::SCALAR_INTERFACES, true)) {
                $symbol->nonGenericInterfaces[strtolower($base->fqn)] = true;
            }
            if ($base->isInterface()) {
                $symbol->interfaces[] = $base->fqn;
                continue;
            }
            if ($decl->kind === 'interface') {
                throw $this->error('SP0527', "Type '{$base->displayName()}' in interface list is not an interface", $file, $ref);
            }
            if ($base->isEnum()) {
                throw $this->error('SP0509', "'{$decl->name}': cannot derive from enum type '{$base->displayName()}'", $file, $ref);
            }
            if ($base->isStatic) {
                throw $this->error('SP0709', "'{$decl->name}': cannot derive from static class '{$base->displayName()}'", $file, $decl);
            }
            if ($base->isSealed) {
                throw $this->error('SP0509', "'{$decl->name}': cannot derive from sealed type '{$base->displayName()}'", $file, $ref);
            }
            if ($symbol->baseClass !== null) {
                throw $this->error('SP1721', "Class '{$decl->name}' cannot have multiple base classes", $file, $ref);
            }
            if ($ref !== $decl->baseTypes[0]) {
                throw $this->error('SP1722', "Base class '{$base->displayName()}' must come before any interfaces", $file, $ref);
            }
            $symbol->baseClass = $base->fqn;
        }
    }

    /**
     * A record's positional parameters: each is a public property of the record (init-only; settable in a record
     * struct that is not readonly), unless a base record has it or the record declares it itself (SP8866 when that
     * one does not match), and a parameter of its constructor.
     *
     * @param array<string, Type> $typeParams
     */
    private function definePositionalProperties(TypeDecl $decl, TypeSymbol $symbol, ResolutionContext $ctx, array $typeParams): void
    {
        $file = $ctx->file;
        $recordDoc = $decl->recordParams !== [] && $decl->doc !== null ? DocComment::parse($decl->doc) : null;
        foreach ($decl->recordParams as $param) {
            $type = $this->resolver->resolve($param->type ?? throw new \LogicException('Record parameters are typed'), $ctx, $typeParams);
            if ($this->inheritsRecordProperty($symbol, $param->name)) {
                // record B(int X, int Y) : A(X): X is the base record's property.
                $symbol->hasConstructor = true;
                $symbol->constructorParams[] = new ParameterSymbol($param->name, $type, null, $param->default !== null);
                continue;
            }
            // record P(int X) { public int X { get; init; } = X; }: the property is the declared one.
            $declared = array_filter($decl->members, static fn(Node $m): bool => ($m instanceof PropertyDecl && $m->name === $param->name && $m->explicitInterface === null)
                || ($m instanceof FieldDecl && array_filter($m->declarators, static fn($d): bool => $d->name === $param->name) !== []));
            $declared = reset($declared);
            if ($declared instanceof PropertyDecl || $declared instanceof FieldDecl) {
                $its = $this->resolver->resolve($declared->type, $this->originContext($declared, $decl) ?? $ctx, $typeParams);
                if (!$its->equals($type) || in_array('static', $declared->modifiers, true)) {
                    throw $this->error('SP8866', "Record member '{$symbol->csharpName()}.{$param->name}' must be a readable instance property or field of type '{$type->display()}' to match positional parameter '{$param->name}'.", $file, $this->nameOf($param));
                }
                $symbol->hasConstructor = true;
                $symbol->constructorParams[] = new ParameterSymbol($param->name, $type, null, $param->default !== null);
                continue;
            }
            $property = new MemberSymbol('property', $param->name, false, $type, $symbol, visibility: 'public');
            $property->isPositional = true;
            // The properties of a record struct can be set, unless it is readonly.
            $property->setter = $decl->isRecordStruct && !in_array('readonly', $decl->modifiers, true) ? 'public' : 'init';
            $property->isAutoProperty = true;
            $description = $recordDoc?->params[$param->name] ?? '';
            $property->doc = $description !== '' ? $description : null;
            $property->attributes = array_values(array_filter($param->attributes, static fn($a): bool => $a->target === 'property'));
            $this->add($symbol, $property, $file, $param);
            $symbol->hasConstructor = true;
            $symbol->constructorParams[] = new ParameterSymbol($param->name, $type, null, $param->default !== null);
        }
    }

    /**
     * A field declaration, which may declare several fields (int a, b;), constants, and field-like events (SP0066 for
     * an event that is not of a delegate type).
     *
     * @param array<string, Type> $typeParams
     */
    private function defineField(TypeDecl $decl, TypeSymbol $symbol, FieldDecl $member, ResolutionContext $ctx, array $typeParams, string $defaultVisibility): void
    {
        $file = $ctx->file;
        $type = $this->resolver->resolve($member->type, $ctx, $typeParams);
        $static = $member->isConst || in_array('static', $member->modifiers, true);
        foreach ($member->declarators as $declarator) {
            $field = new MemberSymbol(
                $member->isConst ? 'const' : 'field',
                $declarator->name,
                $static,
                $type,
                $symbol,
                visibility: self::visibility($member->modifiers, $defaultVisibility),
            );
            $field->doc = $member->doc;
            $this->useAttributes($field, $member);
            $field->isRequired = in_array('required', $member->modifiers, true);
            $field->isInternal = self::isInternal($member->modifiers);
            $field->access = self::accessText($member->modifiers, $defaultVisibility);
            $field->isReadonly = in_array('readonly', $member->modifiers, true);
            $field->isEvent = in_array('event', $member->modifiers, true);
            if ($field->isEvent && $type->kind !== 'closure') {
                throw $this->error('SP0066', "'{$decl->name}.{$declarator->name}': event must be of a delegate type", $file, $declarator);
            }
            $field->constantValue = $member->isConst ? $declarator->init : null;
            // Laravel's Model::$casts, $hidden, ...: a field redeclaring a property of a PHP base
            // class is read by PHP code, which takes a PHP array, not a Dictionary or List.
            if (!$static && $this->phpBaseProperty($symbol, $declarator->name)) {
                $this->storeAsPhpArray($field);
            }
            $this->add($symbol, $field, $file, $declarator);
        }
    }

    /**
     * An event with add and remove accessors (SP0066 for an event that is not of a delegate type).
     *
     * @param array<string, Type> $typeParams
     */
    private function defineEvent(TypeDecl $decl, TypeSymbol $symbol, \SharpPhp\Syntax\EventDecl $member, ResolutionContext $ctx, array $typeParams, string $defaultVisibility): void
    {
        $file = $ctx->file;
        $type = $this->resolver->resolve($member->type, $ctx, $typeParams);
        if ($type->kind !== 'closure') {
            throw $this->error('SP0066', "'{$decl->name}.{$member->name}': event must be of a delegate type", $file, $member);
        }
        $event = new MemberSymbol('field', $member->name, in_array('static', $member->modifiers, true), $type, $symbol, visibility: self::visibility($member->modifiers, $defaultVisibility));
        $event->isEvent = true;
        $event->hasEventAccessors = true;
        $event->doc = $member->doc;
        $this->useAttributes($event, $member);
        $this->add($symbol, $event, $file, $member);
    }

    /**
     * A property: its accessors, whether it is an auto-property, required (SP9034, SP9032), abstract, virtual or an
     * override, an interface's default implementation, or an explicit interface implementation.
     *
     * @param array<string, Type> $typeParams
     */
    private function defineProperty(TypeDecl $decl, TypeSymbol $symbol, PropertyDecl $member, ResolutionContext $ctx, array $typeParams, string $defaultVisibility): void
    {
        $file = $ctx->file;
        $type = $this->resolver->resolve($member->type, $ctx, $typeParams);
        $property = new MemberSymbol(
            'property',
            $member->name,
            in_array('static', $member->modifiers, true),
            $type,
            $symbol,
            visibility: self::visibility($member->modifiers, $defaultVisibility),
        );
        $property->doc = $member->doc;
        $this->useAttributes($property, $member);
        $property->isRequired = in_array('required', $member->modifiers, true);
        $setter = array_filter($member->accessors, static fn($a): bool => $a->kind !== 'get');
        if ($property->isRequired && $setter === []) {
            throw $this->error('SP9034', "Required member '{$decl->name}.{$member->name}' must be settable.", $file, $member);
        }
        if ($property->isRequired && (self::visibility($member->modifiers) !== 'public' || self::visibility(reset($setter)->modifiers, 'public') !== 'public')) {
            throw $this->error('SP9032', "Required member '{$decl->name}.{$member->name}' cannot be less visible or have a setter less visible than the containing type '{$decl->name}'.", $file, $member);
        }
        $this->propertiesByDecl[spl_object_id($member)] = $property;
        if ($decl->kind === 'interface' && ($member->exprBody !== null || array_filter($member->accessors, static fn(\SharpPhp\Syntax\Accessor $a): bool => $a->body !== null || $a->exprBody !== null) !== [])) {
            $property->default = $member;
            $property->defaultContext = $ctx;
        }
        $property->isAbstract = in_array('abstract', $member->modifiers, true);
        $property->isInternal = self::isInternal($member->modifiers);
        $property->access = self::accessText($member->modifiers, $defaultVisibility);
        $property->isOverride = in_array('override', $member->modifiers, true);
        $property->isVirtual = $property->isAbstract || $property->isOverride || in_array('virtual', $member->modifiers, true);
        $property->isAutoProperty = $member->exprBody === null;
        foreach ($member->accessors as $accessor) {
            if ($accessor->body !== null || $accessor->exprBody !== null) {
                $property->isAutoProperty = false;
            }
            if ($accessor->kind !== 'get') {
                $property->setter = $accessor->kind === 'init' ? 'init' : self::visibility($accessor->modifiers, $property->visibility);
            }
        }
        $property->isStaticAccessor = $property->isStatic && !$property->isAutoProperty;
        if ($member->explicitInterface !== null) {
            $this->addExplicit($symbol, $property, $member->explicitInterface, $ctx, $typeParams, $member);

            return;
        }
        $this->add($symbol, $property, $file, $member);
    }

    /**
     * A method, a constructor or a finalizer (a static constructor declares nothing).
     *
     * @param array<string, Type> $typeParams
     * @param array<string, true|'local'> $methodNames the methods declared so far, by lower-case name
     */
    private function defineMethodMember(TypeDecl $decl, TypeSymbol $symbol, MethodDecl $member, ResolutionContext $ctx, array $typeParams, string $defaultVisibility, array &$methodNames): void
    {
        match ($member->kind) {
            'static_constructor' => null,
            'finalizer' => $this->defineFinalizer($decl, $symbol, $member, $ctx),
            'constructor' => $this->defineConstructor($decl, $symbol, $member, $ctx, $typeParams),
            default => $this->defineMethod($decl, $symbol, $member, $ctx, $typeParams, $defaultVisibility, $methodNames),
        };
    }

    /** A finalizer (~Name()): one per class, none in a static class (SP0711, SP0111). */
    private function defineFinalizer(TypeDecl $decl, TypeSymbol $symbol, MethodDecl $member, ResolutionContext $ctx): void
    {
        $file = $ctx->file;
        if (in_array('static', $decl->modifiers, true)) {
            throw $this->error('SP0711', 'Static classes cannot contain destructors', $file, $member);
        }
        if ($symbol->hasFinalizer) {
            throw $this->error('SP0111', "Type '{$decl->name}' already defines a member called 'Finalize' with the same parameter types", $file, $member);
        }
        $symbol->hasFinalizer = true;
    }

    /**
     * A constructor: SP0111 for two of the same parameters, SP8862 in a record with a parameter list unless it calls
     * this(...); the type's first constructor gives the parameters and the visibility of new T(...).
     *
     * @param array<string, Type> $typeParams
     */
    private function defineConstructor(TypeDecl $decl, TypeSymbol $symbol, MethodDecl $member, ResolutionContext $ctx, array $typeParams): void
    {
        $file = $ctx->file;
        if ($decl->recordParams !== []) {
            if ($member->initializer !== 'this') {
                throw $this->error('SP8862', "A constructor declared in a type with parameter list must have 'this' constructor initializer.", $file, $member);
            }
            if ($symbol->constructors === []) {
                $symbol->constructors[] = new MemberSymbol('constructor', $decl->name, false, Type::void(), $symbol, $symbol->constructorParams ?? []);
            }
        }
        $constructor = new MemberSymbol('constructor', $decl->name, false, Type::void(), $symbol, $this->parameterSymbols($member, $ctx, $typeParams), [], self::visibility($member->modifiers));
        $constructor->location = [$file->path, $member->nameLine ?: $member->line, $member->nameColumn ?: $member->column];
        $constructor->access = self::accessText($member->modifiers, 'private');
        $constructor->doc = $member->doc ?? ($member->line === $decl->line && $member->column === $decl->column ? $decl->doc : null);
        $this->useAttributes($constructor, $member);
        $this->membersByDecl[spl_object_id($member)] = $constructor;
        foreach ($symbol->constructors as $other) {
            if ($this->signatures->of($other) === $this->signatures->of($constructor)) {
                $this->rejectByModifiers($other, $constructor, $decl->name, 'constructors', $file, $member);
                throw $this->error('SP0111', "Type '{$decl->name}' already defines a member called '{$decl->name}' with the same parameter types", $file, $member);
            }
        }
        $symbol->constructors[] = $constructor;
        if (!$symbol->hasConstructor) {
            $symbol->hasConstructor = true;
            $symbol->constructorParams = $constructor->params;
            $symbol->constructorVisibility = $constructor->visibility;
        } elseif ($constructor->visibility === 'public') {
            $symbol->constructorVisibility = 'public';
        }
    }

    /**
     * A method or local function: its signature and modifiers, an extension method or extension block member
     * (SP1106), an interface's default implementation, an explicit interface implementation, an overload of a method
     * of the same name (SP0111 for the same parameters), and Main as an entry point. A local function may not share a
     * name with a member (SP0128): it becomes a private method of the class.
     *
     * @param array<string, Type> $typeParams
     * @param array<string, true|'local'> $methodNames the methods declared so far, by lower-case name
     */
    private function defineMethod(TypeDecl $decl, TypeSymbol $symbol, MethodDecl $member, ResolutionContext $ctx, array $typeParams, string $defaultVisibility, array &$methodNames): void
    {
        $file = $ctx->file;
        $key = strtolower($member->name);
        if ((isset($methodNames[$key]) || ($member->isLocalFunction && isset($symbol->members[$member->name]))) && ($member->isLocalFunction || ($methodNames[$key] ?? null) === 'local')) {
            throw $this->error('SP0128', "A local function is compiled to a private method of '{$decl->name}', which already has a member called '{$member->name}' (PHP method names are case-insensitive): rename one of them", $file, $member);
        }
        $methodNames[$key] = $member->isLocalFunction ? 'local' : true;

        $methodTypeParams = $this->typeParamsOf($member, $ctx, $typeParams);
        $params = $this->parameterSymbols($member, $ctx, $methodTypeParams);
        $isStatic = in_array('static', $member->modifiers, true);
        $method = new MemberSymbol(
            'method',
            $member->name,
            $isStatic,
            $this->resolver->resolve($member->returnType ?? throw new \LogicException('Methods have a return type'), $ctx, $methodTypeParams),
            $symbol,
            $params,
            $member->typeParams,
            self::visibility($member->modifiers, $defaultVisibility),
        );
        $method->doc = $member->doc;
        $this->useAttributes($method, $member);
        $method->returnsRef = $member->returnsRef;
        $method->isAbstract = in_array('abstract', $member->modifiers, true);
        $method->isInternal = self::isInternal($member->modifiers);
        $method->access = self::accessText($member->modifiers, $defaultVisibility);
        $method->constraints = $this->constraintsOf($member, $ctx, $methodTypeParams);
        $method->isOverride = in_array('override', $member->modifiers, true);
        $method->isVirtual = $method->isAbstract || $method->isOverride || in_array('virtual', $member->modifiers, true);
        $method->isLocalFunction = $member->isLocalFunction;
        // Laravel calls rules(), casts(), messages() ... of the classes derived from its own, and
        // takes PHP arrays from them: such a method returns its List/Dictionary as one.
        if (!$isStatic && $method->visibility !== 'private' && !$member->isLocalFunction && $this->hasPhpBaseClass($symbol)) {
            $this->storeAsPhpArray($method, keepType: true);
        }
        $this->declareExtension($decl, $member, $method, $file);
        $method->extensionProperty = $member->extensionProperty;
        if ($member->extensionOf !== null) {
            // A static member of an extension block (C# 14): called on the type it extends.
            if ($decl->kind !== 'class' || !in_array('static', $decl->modifiers, true) || $decl->typeParams !== [] || $decl->container !== null) {
                throw $this->extensionBlockError($file, $member);
            }
            $method->staticExtensionOf = $this->resolver->resolve($member->extensionOf, $ctx, $methodTypeParams);
            $this->symbols->addStaticExtension($method);
        }
        $this->membersByDecl[spl_object_id($member)] = $method;
        if ($decl->kind === 'interface' && ($member->body !== null || $member->exprBody !== null)) {
            $method->default = $member;
            $method->defaultContext = $ctx;
        }
        if ($member->explicitInterface !== null) {
            $this->addExplicit($symbol, $method, $member->explicitInterface, $ctx, $typeParams, $member);

            return;
        }
        $first = $symbol->members[$member->name] ?? null;
        if ($first !== null && $first->kind === 'method') {
            foreach ([$first, ...$first->overloads] as $other) {
                if ($this->signatures->of($other) === $this->signatures->of($method)) {
                    $this->rejectByModifiers($other, $method, $decl->name, 'methods', $file, $member);
                    throw $this->error('SP0111', "Type '{$decl->name}' already defines a member called '{$member->name}' with the same parameter types", $file, $member);
                }
            }
            $method->location = [$file->path, $member->nameLine ?: $member->line, $member->nameColumn ?: $member->column];
            $first->overloads[] = $method;
        } else {
            $this->add($symbol, $method, $file, $member);
        }

        if ($member->name === 'Main' && $isStatic) {
            $this->entryPoints[] = ['type' => $symbol, 'file' => $file, 'node' => $member];
        }
    }

    /** A member without documentation (or with <inheritdoc/>) has that of the member it overrides or implements. */
    private function inheritDocumentation(): void
    {
        foreach ($this->symbols->projectTypes() as $type) {
            foreach ($type->allMembers() as $member) {
                if ($member->doc !== null && !str_contains($member->doc, 'inheritdoc')) {
                    continue;
                }
                $bases = $this->symbols->interfacesOf($type);
                for ($base = $type->baseClass !== null ? $this->symbols->find($type->baseClass) : null; $base !== null; $base = $base->baseClass !== null ? $this->symbols->find($base->baseClass) : null) {
                    $bases[] = $base;
                }
                foreach ($bases as $base) {
                    $inherited = $member->kind === 'method'
                        ? (array_values(array_filter(Signatures::own($base, $member->name), fn(MemberSymbol $m): bool => count($m->params) === count($member->params)))[0] ?? null)
                        : ($base->members[$member->name] ?? null);
                    if ($inherited?->doc !== null && !str_contains($inherited->doc, 'inheritdoc')) {
                        $member->doc = $inherited->doc;
                        break;
                    }
                }
            }
        }
    }

    /**
     * void IShape.Draw(): a member of the class that only the interface shows. The members of .NET's non-generic
     * interfaces (IEnumerable.GetEnumerator, IEnumerator.Current) repeat a member the class has, and are left out.
     *
     * @param array<string, Type> $typeParams
     */
    private function addExplicit(TypeSymbol $symbol, MemberSymbol $member, \SharpPhp\Syntax\TypeRef $ref, ResolutionContext $ctx, array $typeParams, MethodDecl|PropertyDecl $decl): void
    {
        $type = $this->resolver->resolve($ref, $ctx, $typeParams);
        $member->location = [$ctx->file->path, $decl->nameLine ?: $decl->line, $decl->nameColumn ?: $decl->column];
        $member->visibility = 'public';
        if ($member->setter !== null && $member->setter !== 'init') {
            $member->setter = 'public';
        }
        if ($type->kind === 'iterable') {
            // IEnumerable.GetEnumerator of an IEnumerable<T>; ICollection.CopyTo only of a non-generic ICollection.
            $implemented = array_filter($this->symbols->sequencesOf($symbol), static fn(Type $s): bool => $s->isCollection($type->collectionInterface())
                && ($type->collectionInterface() === 'IEnumerable' || $s->isNonGeneric() === $type->isNonGeneric())) !== [];
            if (!$implemented) {
                throw $this->error('SP0540', "'{$symbol->displayName()}.{$type->display()}.{$member->name}': containing type does not implement interface '{$type->display()}'", $ctx->file, $decl);
            }
            $symbol->explicitSequenceMembers[$type->collectionInterface() . ($type->isNonGeneric() ? '' : '<>') . '.' . $member->name] = true;
            // The public one, or the generic one, is declared.
            $declared = array_filter([...$this->pendingExplicit[$symbol->fqn] ?? [], ...array_values($symbol->members)], static fn(MemberSymbol $m): bool => $m->name === $member->name) !== [];
            $this->pendingExplicit[$symbol->fqn][] = $member;
            if ($declared || $this->declares($symbol, $member->name)) {
                $this->leftOut[spl_object_id($decl)] = true;

                return;
            }
            $symbol->members['IEnumerable::' . $member->name] = $member;

            return;
        }
        $interface = $type->isClass() ? $this->symbols->find((string) $type->class) : null;
        if ($interface === null || !$interface->isInterface()) {
            throw $this->error('SP0538', "'{$type->display()}' in explicit interface declaration is not an interface", $ctx->file, $decl);
        }
        if (!$this->symbols->isSubtypeOf($symbol->fqn, $interface->fqn)) {
            throw $this->error('SP0540', "'{$symbol->displayName()}.{$interface->displayName()}.{$member->name}': containing type does not implement interface '{$interface->displayName()}'", $ctx->file, $decl);
        }
        if (in_array($interface->fqn, [Type::NONGENERIC_ENUMERATOR_CLASS, Type::ENUMERATOR_CLASS], true)) {
            $symbol->explicitSequenceMembers['IEnumerator' . ($interface->fqn === Type::ENUMERATOR_CLASS ? '<>' : '') . '.' . $member->name] = true;
        }
        // object IEnumerator.Current next to int Current, int IComparable.CompareTo(object) next to CompareTo(T).
        $isRuntime = str_starts_with($interface->fqn, Names::RUNTIME_NAMESPACE . '\\');
        if ($isRuntime && $this->declares($symbol, $member->name)) {
            $this->leftOut[spl_object_id($decl)] = true;

            return;
        }
        if (!$interface->external && !isset($interface->members[$member->name])) {
            throw $this->error('SP0539', "'{$symbol->displayName()}.{$interface->displayName()}.{$member->name}' in explicit interface declaration is not found among members of the interface that can be implemented", $ctx->file, $decl);
        }
        $member->explicitOf = $interface;
        $key = $interface->fqn . '::' . $member->name;
        if (isset($symbol->members[$key])) {
            $symbol->members[$key]->overloads[] = $member;
        } else {
            $symbol->members[$key] = $member;
        }
    }

    /** Whether the type's declaration has a member of that name of its own (not an explicit implementation). */
    private function declares(TypeSymbol $symbol, string $name): bool
    {
        foreach ($this->declarationOf[$symbol->fqn]->members ?? [] as $member) {
            if (($member instanceof MethodDecl || $member instanceof PropertyDecl) && $member->name === $name && $member->explicitInterface === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * A nested type uses the private members of the type around it, which PHP's private would hide: those it names
     * are public in PHP.
     */
    private function openToNested(TypeDecl $decl, TypeSymbol $symbol): void
    {
        $names = [];
        $collect = static function (TypeDecl $type) use (&$collect, &$names): void {
            foreach (\SharpPhp\Syntax\NodeFinder::all($type->members, static fn(\SharpPhp\Syntax\Node $n): bool => true) as $node) {
                $name = $node->name ?? null;
                if (is_string($name)) {
                    $names[$name] = true;
                }
            }
            foreach ($type->nested as $inner) {
                $collect($inner);
            }
        };
        foreach ($decl->nested as $inner) {
            $collect($inner);
        }
        for ($current = $symbol; $current !== null && !$current->external; $current = $current->baseClass !== null ? $this->symbols->find($current->baseClass) : null) {
            foreach ($current->allMembers() as $member) {
                if (isset($names[$member->name]) && !$member->isLocalFunction && ($current === $symbol || $member->visibility === 'protected')) {
                    $member->phpPublic = true;
                }
            }
        }
        if (isset($names[$decl->name])) {
            $symbol->phpPublicConstructor = true;
        }
    }

    /**
     * PHP has no generics: a method that needs to know what T is (typeof(T), new T(), T.Name, x is T, or a call of
     * another such method) gets it as an extra argument, and an object of a generic class keeps it.
     */
    private function findReified(): void
    {
        /** @var array<string, true> $names methods that take types, by name: those of the runtime library, and the program's */
        $names = array_fill_keys(['CreateInstance', 'Deserialize', 'GetCustomAttribute', 'GetNames', 'GetValues', 'Parse', 'TryParse'], true);
        $this->findGenericClosures();
        do {
            $changed = $this->shareReified();
            foreach ($this->topLevelFunctions as [$function, $type]) {
                $changed = $this->reify($function, $type, $this->memberOf($function), $names) || $changed;
            }
            foreach ($this->genericClosures as [$function, $type, $symbol]) {
                $changed = $this->reify($function, $type, $symbol, $names) || $changed;
            }
            foreach ($this->symbols->projectTypes() as $type) {
                $decl = $this->declarationOf[$type->fqn] ?? null;
                foreach ($decl->members ?? [] as $member) {
                    if ($member instanceof MethodDecl) {
                        $symbol = $this->memberOf($member);
                        $symbols = $symbol !== null ? [$symbol] : [];
                        $changed = $this->reify($member, $type, $symbols[0] ?? null, $names) || $changed;
                    } else {
                        $changed = $this->reify($member, $type, null, $names) || $changed;
                    }
                }
                // A class derived from a generic one passes the types on.
                foreach ($type->typeParams as $param) {
                    foreach ($type->supertypeArgs as $super => $args) {
                        $base = $this->symbols->find($super);
                        if ($base === null || $base->external) {
                            continue;
                        }
                        foreach ($base->reified as $reified) {
                            $index = array_search($reified, $base->typeParams, true);
                            $mentions = $index !== false && isset($args[$index]) && $this->mentionsParam($args[$index], $param);
                            if ($mentions && !in_array($param, $type->reified, true)) {
                                $type->reified[] = $param;
                                $changed = true;
                            }
                        }
                    }
                }
            }
        } while ($changed);
    }

    private function findGenericClosures(): void
    {
        $roots = [];
        foreach ($this->symbols->projectTypes() as $type) {
            foreach ($this->declarationOf[$type->fqn]->members ?? [] as $member) {
                $roots[] = [$member, $type];
            }
        }
        foreach ($this->topLevelFunctions as $function) {
            $roots[] = $function;
        }
        foreach ($this->topLevelStatements as [$statement, $type]) {
            $roots[] = [$statement, $type];
        }
        foreach ($roots as [$root, $type]) {
            foreach (\SharpPhp\Syntax\NodeFinder::all([$root], static fn(Node $n): bool => $n instanceof \SharpPhp\Syntax\LocalFunctionStmt && ($n->closure->typeParams ?? []) !== []) as $statement) {
                $function = $statement instanceof \SharpPhp\Syntax\LocalFunctionStmt ? $statement->closure : null;
                if ($function !== null && ($function->params[array_key_last($function->params) ?? -1]->modifier ?? null) !== 'params') {
                    $this->genericClosures[spl_object_id($function)] = [$function, $type, new MemberSymbol('method', $function->name, false, Type::void(), $type, [], $function->typeParams)];
                }
            }
        }
    }

    /** @return array<string, string> the type parameters of a local function that it is passed */
    public function reifiedOf(MethodDecl $function): array
    {
        return ($this->genericClosures[spl_object_id($function)][2] ?? null)->reified ?? [];
    }

    /** An override, and the implementation of an interface's method, take the types that the method they stand for takes. */
    private function shareReified(): bool
    {
        $changed = false;
        foreach ($this->symbols->projectTypes() as $type) {
            $parents = $this->symbols->interfacesOf($type);
            for ($base = $type->baseClass !== null ? $this->symbols->find($type->baseClass) : null; $base !== null; $base = $base->baseClass !== null ? $this->symbols->find($base->baseClass) : null) {
                $parents[] = $base;
            }
            foreach ($type->allMembers() as $member) {
                foreach ($member->kind === 'method' && $member->typeParams !== [] ? $parents : [] as $parent) {
                    foreach ($parent->external ? [] : Signatures::own($parent, $member->name) as $other) {
                        if (count($other->typeParams) !== count($member->typeParams) || count($other->params) !== count($member->params)) {
                            continue;
                        }
                        foreach ($member->typeParams as $i => $param) {
                            $its = $other->typeParams[$i];
                            if (isset($member->reified[$param]) !== isset($other->reified[$its])) {
                                $member->reified[$param] ??= 'type' . $its;
                                $other->reified[$its] ??= $member->reified[$param];
                                $changed = true;
                            }
                        }
                    }
                }
            }
        }

        return $changed;
    }

    private function mentionsParam(Type $type, string $param): bool
    {
        return ($type->kind === 'typeparam' && $type->param === $param) || array_filter($type->args, fn(Type $t): bool => $this->mentionsParam($t, $param)) !== [];
    }

    /** @param array<string, true> $names */
    private function reify(\SharpPhp\Syntax\Node $node, TypeSymbol $type, ?MemberSymbol $method, array &$names): bool
    {
        $isStatic = $method !== null && $method->isStatic;
        $candidates = [...($method->typeParams ?? []), ...$type->typeParams];
        if ($candidates === []) {
            return false;
        }
        $changed = false;
        foreach ($candidates as $param) {
            $ofMethod = $method !== null && (in_array($param, $method->typeParams, true) || $isStatic);
            if ($ofMethod ? isset($method->reified[$param]) : in_array($param, $type->reified, true)) {
                continue;
            }
            $isParam = static fn(?\SharpPhp\Syntax\TypeRef $t): bool => $t !== null && $t->name === $param;
            $mentions = static function (?\SharpPhp\Syntax\TypeRef $t) use (&$mentions, $param): bool {
                return $t !== null && ($t->name === $param || array_filter($t->args, static fn(\SharpPhp\Syntax\TypeRef $a): bool => $mentions($a)) !== []);
            };
            $needs = \SharpPhp\Syntax\NodeFinder::all([$node], fn(\SharpPhp\Syntax\Node $n): bool => match (true) {
                $n instanceof \SharpPhp\Syntax\TypeOfExpr => $mentions($n->type),
                $n instanceof \SharpPhp\Syntax\NewExpr => $isParam($n->type) || ($n->type !== null && $mentions($n->type) && ($this->isReifiedClass($n->type->name, $type))),
                $n instanceof \SharpPhp\Syntax\MemberAccessExpr => ($n->target instanceof \SharpPhp\Syntax\NameExpr && $n->target->name === $param)
                    || (array_filter($n->typeArgs, $mentions) !== [] && isset($names[$n->name])),
                $n instanceof \SharpPhp\Syntax\NameExpr => array_filter($n->typeArgs, $mentions) !== [] && isset($names[$n->name]),
                $n instanceof \SharpPhp\Syntax\Pattern => $isParam($n->type) || ($n->expr instanceof \SharpPhp\Syntax\NameExpr && $n->expr->name === $param),
                $n instanceof \SharpPhp\Syntax\AsExpr => $isParam($n->type),
                default => false,
            });
            // Calls that infer T from their arguments.
            $calls = $needs === [] && $names !== [] ? \SharpPhp\Syntax\NodeFinder::all([$node], static fn(\SharpPhp\Syntax\Node $n): bool => $n instanceof \SharpPhp\Syntax\InvocationExpr
                && (($n->callee instanceof \SharpPhp\Syntax\NameExpr && $n->callee->typeArgs === [] && isset($names[$n->callee->name]))
                    || ($n->callee instanceof \SharpPhp\Syntax\MemberAccessExpr && $n->callee->typeArgs === [] && isset($names[$n->callee->name])))) : [];
            if ($needs === [] && $calls === []) {
                continue;
            }
            if (!$ofMethod) {
                $type->reified[] = $param;
                $changed = true;
            } elseif (($method->params[array_key_last($method->params) ?? -1]->modifier ?? null) !== 'params') {
                $method->reified[$param] = 'type' . $param;
                $names[$method->name] = true;
                $changed = true;
            }
        }

        return $changed;
    }

    private function isReifiedClass(string $name, TypeSymbol $from): bool
    {
        foreach ($this->symbols->projectTypes() as $type) {
            if ($type->reified !== [] && ($type->shortName() === $name || str_ends_with('.' . $type->csharpName(), '.' . $name))) {
                return true;
            }
        }

        return false;
    }

    /** Operators that come in pairs (CS0216), and one conversion for each pair of types (CS0557). */
    private function checkOperators(TypeDecl $decl, TypeSymbol $symbol, SourceFile $file): void
    {
        $pairs = ['op_Equality' => ['==', 'op_Inequality', '!='], 'op_LessThan' => ['<', 'op_GreaterThan', '>'], 'op_LessThanOrEqual' => ['<=', 'op_GreaterThanOrEqual', '>='], 'op_True' => ['true', 'op_False', 'false']];
        foreach ($pairs as $name => [$token, $otherName, $otherToken]) {
            foreach ([[$name, $token, $otherName, $otherToken], [$otherName, $otherToken, $name, $token]] as [$one, $shown, $two, $missing]) {
                $others = array_map($this->signatures->of(...), Signatures::own($symbol, $two));
                foreach (Signatures::own($symbol, $one) as $method) {
                    if (!in_array($this->signatures->of($method), $others, true)) {
                        $shownParams = ParameterSymbol::describeTypes($method->params);
                        throw $this->memberError('SP0216', "The operator '{$symbol->displayName()}.operator $shown($shownParams)' requires a matching operator '$missing' to also be defined", $file, $method, $decl);
                    }
                }
            }
        }
        $conversions = [];
        foreach (['op_Implicit', 'op_Explicit'] as $name) {
            foreach (Signatures::own($symbol, $name) as $method) {
                $signature = $this->signatures->of($method);
                if (isset($conversions[$signature])) {
                    throw $this->memberError('SP0557', "Duplicate user-defined conversion in type '{$symbol->displayName()}'", $file, $method, $decl);
                }
                $conversions[$signature] = true;
            }
        }
    }

    /** F(ref int x) and F(out int x): CS0663. */
    private function rejectByModifiers(MemberSymbol $a, MemberSymbol $b, string $type, string $what, SourceFile $file, Node $at): void
    {
        foreach ($a->params as $i => $param) {
            if ($param->modifier !== $b->params[$i]->modifier && in_array($param->modifier, ['ref', 'out', 'in'], true)) {
                throw $this->error('SP0663', "'$type' cannot define an overloaded " . rtrim($what, 's') . " that differs only on parameter modifiers '{$b->params[$i]->modifier}' and '{$param->modifier}'", $file, $at);
            }
        }
    }

    private function inheritsRecordProperty(TypeSymbol $symbol, string $name): bool
    {
        for ($base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null; $base !== null && !$base->external; $base = $base->baseClass !== null ? $this->symbols->find($base->baseClass) : null) {
            if ($base->isRecord && ($base->members[$name] ?? null)?->kind === 'property') {
                return true;
            }
            // Not defined yet (a base declared further down): its parameters are known from its declaration.
            foreach ($this->recordParamNames[$base->fqn] ?? [] as $param) {
                if ($param === $name) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A method whose first parameter is declared "this" is an extension method (see ExtensionMethods),
     * which C# allows only as a static method of a non-generic static class.
     */
    private function declareExtension(TypeDecl $decl, MethodDecl $method, MemberSymbol $symbol, SourceFile $file): void
    {
        foreach ($method->params as $i => $param) {
            if ($param->modifier !== 'this') {
                continue;
            }
            if ($i > 0) {
                throw $this->error('SP1100', "Method '{$method->name}' has a parameter modifier 'this' which is not on the first parameter", $file, $param);
            }
            if ($method->extensionKeyword !== null && ($decl->kind !== 'class' || !in_array('static', $decl->modifiers, true) || $decl->typeParams !== [] || $decl->container !== null)) {
                throw $this->extensionBlockError($file, $method);
            }
            if ($decl->kind !== 'class' || !in_array('static', $decl->modifiers, true) || $decl->typeParams !== []) {
                // (At the class, as C# reports it.)
                throw $this->error('SP1106', 'Extension method must be defined in a non-generic static class', $file, $decl);
            }
            if (!$symbol->isStatic) {
                throw $this->error('SP1105', 'Extension method must be static', $file, $method);
            }
            $symbol->isExtension = true;
            $this->symbols->addExtension($symbol);
        }
    }

    /**
     * @param array<string, Type> $typeParams
     * @return list<ParameterSymbol>
     */
    private function parameterSymbols(MethodDecl $method, ResolutionContext $ctx, array $typeParams): array
    {
        $params = [];
        foreach ($method->params as $param) {
            $params[] = $symbol = new ParameterSymbol(
                $param->name,
                $this->resolver->resolve($param->type ?? throw new \LogicException('Method parameters are typed'), $ctx, $typeParams),
                $param->modifier,
                $param->default !== null || $param->modifier === 'params',
                callerInfo: $param->callerInfo,
            );
            $symbol->defaultText = $param->default !== null ? self::defaultText($param->default) : null;
        }

        return $params;
    }

    /** A parameter's default value as written, for editors: a literal, a name, default, -1; else null. */
    private static function defaultText(\SharpPhp\Syntax\Expr $default): ?string
    {
        return match (true) {
            $default instanceof \SharpPhp\Syntax\LiteralExpr => match ($default->kind) {
                'string' => '"' . addcslashes($default->stringValue(), "\"\\") . '"',
                'char' => "'" . addcslashes($default->stringValue(), "'\\") . "'",
                'null' => 'null',
                'bool' => $default->value === true ? 'true' : 'false',
                default => $default->kind === 'float' && $default->digits !== null ? $default->digits . 'm' : (is_scalar($default->value) ? (string) $default->value : null),
            },
            $default instanceof \SharpPhp\Syntax\NameExpr => $default->name,
            $default instanceof \SharpPhp\Syntax\MemberAccessExpr => ($default->target instanceof \SharpPhp\Syntax\NameExpr ? $default->target->name . '.' : '') . $default->name,
            $default instanceof \SharpPhp\Syntax\DefaultExpr => 'default',
            $default instanceof \SharpPhp\Syntax\UnaryExpr && $default->operator === '-' && ($inner = self::defaultText($default->operand)) !== null => '-' . $inner,
            default => null,
        };
    }

    private function add(TypeSymbol $symbol, MemberSymbol $member, SourceFile $file, Node $at): void
    {
        if (isset($symbol->members[$member->name])) {
            throw $this->error('SP0102', "The type '{$symbol->displayName()}' already contains a definition for '{$member->name}'", $file, $at);
        }
        $member->location = [$file->path, $at->nameLine ?: $at->line, $at->nameColumn ?: $at->column];
        $symbol->addMember($member);
    }

    /**
     * A List, Dictionary or HashSet member becomes a PHP array (MemberSymbol::$phpArrayOf). A method keeps
     * its type for SharpPHP code, which gets the collection back from the array (see EmitsInvocations::callResult).
     */
    private function storeAsPhpArray(MemberSymbol $member, bool $keepType = false): void
    {
        $type = $member->type;
        $collections = [
            Names::RUNTIME_NAMESPACE . '\\System\\Collections\\Generic\\List_' => 0,
            Names::RUNTIME_NAMESPACE . '\\System\\Collections\\Generic\\HashSet' => 0,
            Names::RUNTIME_NAMESPACE . '\\System\\Collections\\Generic\\Dictionary' => 1,
        ];
        if ($type->isArray()) {
            $member->phpArrayOf = $type;
            if (!$keepType) {
                $member->type = Type::phpArray($type->element())->withNullable($type->nullable);
            }

            return;
        }
        if (!$type->isClass() || !isset($collections[(string) $type->class])) {
            return;
        }
        $member->phpArrayOf = $type;
        if (!$keepType) {
            $member->type = Type::phpArray($type->args[$collections[(string) $type->class]] ?? null)->withNullable($type->nullable);
        }
    }

    /** The class derives from a PHP class (Laravel's Model, Controller, FormRequest), not from SharpPHP's own. */
    private function hasPhpBaseClass(TypeSymbol $symbol): bool
    {
        for ($base = $symbol->baseClass; $base !== null; $base = $this->symbols->find($base)?->baseClass) {
            $baseSymbol = $this->symbols->find($base);
            if ($baseSymbol === null) {
                return false;
            }
            if ($baseSymbol->external) {
                return !str_starts_with($baseSymbol->fqn, Names::RUNTIME_NAMESPACE . '\\');
            }
        }

        return false;
    }

    /** A non-private property of the nearest PHP base class has this name (Model::$casts). */
    private function phpBaseProperty(TypeSymbol $symbol, string $name): bool
    {
        if (!$this->hasPhpBaseClass($symbol)) {
            return false;
        }
        for ($base = $symbol->baseClass; $base !== null; $base = $this->symbols->find($base)?->baseClass) {
            $baseSymbol = $this->symbols->find($base);
            if ($baseSymbol !== null && $baseSymbol->external) {
                if (!class_exists($baseSymbol->fqn) || !property_exists($baseSymbol->fqn, $name)) {
                    return false;
                }

                return !(new \ReflectionProperty($baseSymbol->fqn, $name))->isPrivate();
            }
        }

        return false;
    }

    /**
     * PHP names that depend on other classes, once all are known: an accessor called like a method (static string
     * Title { get ... } and GetTitle() in some class) is getTitleProperty, a constant that redeclares one of a PHP base
     * class or interface keeps its name.
     */
    public function resolvePhpNames(): void
    {
        $this->signatures->assignAllNames($this->symbols->projectTypes());
        $this->inheritDocumentation();
        $this->findReified();
        foreach ($this->withNested as [$decl, $symbol]) {
            $this->openToNested($decl, $symbol);
        }
        // An override cannot be less visible than what it overrides.
        foreach ($this->withNested === [] ? [] : $this->symbols->projectTypes() as $type) {
            for ($base = $type->baseClass !== null ? $this->symbols->find($type->baseClass) : null; $base !== null; $base = $base->baseClass !== null ? $this->symbols->find($base->baseClass) : null) {
                foreach ($type->allMembers() as $member) {
                    $member->phpPublic = $member->phpPublic || ($base->members[$member->name] ?? null)?->phpPublic === true;
                }
            }
        }
        $methods = [];
        $accessors = [];
        foreach ($this->symbols->projectTypes() as $type) {
            foreach ($type->allMembers() as $member) {
                if ($member->isStaticAccessor || $member->extensionProperty !== null) {
                    $accessors[] = $member;
                } elseif ($member->kind === 'method') {
                    $methods[strtolower($member->name)] = true;
                } elseif ($member->kind === 'const' && $this->redeclaresPhpConstant($type, $member->name)) {
                    $member->phpName = $member->name;
                }
            }
        }
        foreach ($accessors as $accessor) {
            $property = strtolower($accessor->extensionProperty ?? $accessor->name);
            $accessor->accessorNameTaken = isset($methods['get' . $property]) || isset($methods['set' . $property]);
        }
    }

    private function redeclaresPhpConstant(TypeSymbol $type, string $name): bool
    {
        foreach ([$type->baseClass, ...$type->interfaces] as $parent) {
            $symbol = $parent !== null ? $this->symbols->find($parent) : null;
            if ($symbol === null) {
                continue;
            }
            if (!$symbol->external) {
                if ($this->redeclaresPhpConstant($symbol, $name)) {
                    return true;
                }
            } elseif ((class_exists($symbol->fqn) || interface_exists($symbol->fqn)) && (new \ReflectionClass($symbol->fqn))->hasConstant($name)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, bool> what [AttributeUsage(..., AllowMultiple = true)] of an attribute class says */
    public function attributeUsage(TypeSymbol $symbol): array
    {
        $usage = [];
        for ($type = $symbol; $type !== null && !$type->external; $type = $type->baseClass !== null ? $this->symbols->find($type->baseClass) : null) {
            foreach ($this->usages[$type->fqn] ?? [] as $name => $value) {
                $usage[$name] ??= $value instanceof \SharpPhp\Syntax\LiteralExpr && $value->value === true;
            }
        }

        return $usage;
    }

    private function useAttributes(MemberSymbol $symbol, Node $member): void
    {
        $symbol->attributes = $member->attributes;
        $obsolete = $member->attribute('Obsolete');
        $isError = ($obsolete->args[1] ?? null)?->value;
        if ($obsolete !== null && $isError instanceof \SharpPhp\Syntax\LiteralExpr && $isError->value === true) {
            $symbol->obsolete = $obsolete->text() ?? '';
        }
    }

    /** @param list<string> $modifiers internal or protected internal, not public */
    private static function isInternal(array $modifiers): bool
    {
        return in_array('internal', $modifiers, true) && !in_array('public', $modifiers, true) && !in_array('private', $modifiers, true);
    }

    /**
     * The access a declaration states, as C# writes it: "protected internal", "private protected", "public", ...
     *
     * @param list<string> $modifiers
     */
    public static function accessText(array $modifiers, string $default = 'private'): string
    {
        $has = static fn(string $m): bool => in_array($m, $modifiers, true);

        return match (true) {
            $has('protected') && $has('internal') => 'protected internal',
            $has('private') && $has('protected') => 'private protected',
            $has('public') => 'public',
            $has('protected') => 'protected',
            $has('internal') => 'internal',
            $has('private') => 'private',
            default => $default,
        };
    }

    /** @param list<string> $modifiers */
    public static function visibility(array $modifiers, string $default = 'private'): string
    {
        // A SharpPHP project is one assembly: internal and protected internal mean public,
        // private protected means protected.
        $internal = in_array('internal', $modifiers, true) && !in_array('private', $modifiers, true);
        if (in_array('public', $modifiers, true) || $internal) {
            return 'public';
        }
        if (in_array('protected', $modifiers, true)) {
            return 'protected';
        }
        if (in_array('private', $modifiers, true)) {
            return 'private';
        }

        return $default;
    }

    /**
     * A cycle of base types that $symbol closes with its base $base, as C# reports it: at each type of the cycle, with
     * its base in it ("class A : C", "class B : A", "class C : B": 'C' and 'A' at A, 'A' and 'B' at B, 'B' and 'C' at C).
     */
    private function cycle(TypeSymbol $symbol, TypeSymbol $base, SourceFile $file, TypeDecl $decl): CompileError
    {
        $report = static fn(TypeSymbol $type, TypeSymbol $its): string => $its->isInterface()
            ? "Inherited interface '{$its->displayName()}' causes a cycle in the interface hierarchy of '{$type->displayName()}'"
            : "Circular base type dependency involving '{$its->displayName()}' and '{$type->displayName()}'";
        $code = $base->isInterface() ? 'SP0529' : 'SP0146';
        $errors = [$this->error($code, $report($symbol, $base), $file, $decl)];
        $path = $base === $symbol ? [] : $this->pathTo($base, $symbol->fqn, []) ?? [];
        foreach ($path as $i => $type) {
            $location = $type->location;
            $its = $path[$i + 1] ?? $symbol;
            if ($location !== null && isset($this->fileOf[strtolower($type->fqn)])) {
                $errors[] = CompileError::at($code, $report($type, $its), $this->fileOf[strtolower($type->fqn)], $location[1], $location[2]);
            }
        }

        return CompileError::all($errors);
    }

    /**
     * The types from $from up to one whose direct base is $to, through the bases recorded so far.
     *
     * @param array<string, true> $seen
     * @return list<TypeSymbol>|null
     */
    private function pathTo(TypeSymbol $from, string $to, array $seen): ?array
    {
        foreach ([...($from->baseClass !== null ? [$from->baseClass] : []), ...$from->interfaces] as $super) {
            if (strcasecmp(ltrim($super, '\\'), ltrim($to, '\\')) === 0) {
                return [$from];
            }
            $next = $this->symbols->find($super);
            if ($next !== null && !isset($seen[strtolower($next->fqn)])) {
                $seen[strtolower($next->fqn)] = true;
                $rest = $this->pathTo($next, $to, $seen);
                if ($rest !== null) {
                    return [$from, ...$rest];
                }
            }
        }

        return null;
    }

    /** An extension block (C# 14) in a class that cannot have one: at its "extension" keyword. */
    private function extensionBlockError(SourceFile $file, MethodDecl $member): CompileError
    {
        $keyword = $member->extensionKeyword;

        return $keyword !== null
            ? CompileError::at('SP9283', 'Extensions must be declared in a top-level, non-generic, static class', $file, $keyword->line, $keyword->column)
            : $this->error('SP9283', 'Extensions must be declared in a top-level, non-generic, static class', $file, $member);
    }

    /** Where the name of a declaration is ("N" of "int N"). */
    private function nameOf(Node $at): Node
    {
        $name = new \SharpPhp\Syntax\EmptyStmt();
        [$name->line, $name->column] = $at->nameLine > 0 ? [$at->nameLine, $at->nameColumn] : [$at->line, $at->column];

        return $name;
    }

    /** An error of a member declared in $file, at its name ("+" of "operator +"), as C# reports it. */
    private function memberError(string $code, string $message, SourceFile $file, MemberSymbol $member, Node $fallback): CompileError
    {
        $location = $member->location;

        return $location !== null && $location[0] === $file->path
            ? CompileError::at($code, $message, $file, $location[1], $location[2])
            : $this->error($code, $message, $file, $fallback);
    }

    /**
     * An error of $at, at its name when it is a declaration ("public void F()" at F), as C# reports it; a parameter's
     * where it starts ("this string b").
     */
    private function error(string $code, string $message, SourceFile $file, Node $at): CompileError
    {
        return $at->nameLine > 0 && !$at instanceof \SharpPhp\Syntax\Parameter
            ? CompileError::at($code, $message, $file, $at->nameLine, $at->nameColumn)
            : CompileError::at($code, $message, $file, $at->line, $at->column);
    }
}
