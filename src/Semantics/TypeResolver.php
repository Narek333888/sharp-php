<?php

declare(strict_types=1);

namespace SharpPhp\Semantics;

use SharpPhp\Compiler\CompileError;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\TypeRef;

/**
 * Resolves type names written in source to semantic types.
 */
final class TypeResolver
{
    /** C# keyword types. */
    public const KEYWORDS = [
        'int' => 'int', 'long' => 'int', 'short' => 'int', 'byte' => 'int', 'sbyte' => 'int', 'uint' => 'int',
        'ulong' => 'int', 'ushort' => 'int', 'float' => 'float', 'double' => 'float', 'decimal' => 'float',
        'bool' => 'bool', 'string' => 'string', 'char' => 'char', 'object' => 'object', 'void' => 'void',
        'dynamic' => 'mixed',
    ];

    /** System type names that are really primitives. */
    private const SYSTEM_PRIMITIVES = [
        'String' => 'string', 'Char' => 'char', 'Int16' => 'int', 'Int32' => 'int', 'Int64' => 'int',
        'UInt16' => 'int', 'UInt32' => 'int', 'UInt64' => 'int', 'Byte' => 'int', 'SByte' => 'int',
        'Single' => 'float', 'Double' => 'float', 'Decimal' => 'float', 'Boolean' => 'bool', 'Object' => 'object',
    ];

    /** System.Int64 and friends: the C# integral type they are. */
    private const SYSTEM_INTEGRALS = [
        'Int16' => 'short', 'Int32' => 'int', 'Int64' => 'long', 'UInt16' => 'ushort', 'UInt32' => 'uint',
        'UInt64' => 'ulong', 'Byte' => 'byte', 'SByte' => 'sbyte',
    ];

    /** Keyword type used as an expression (int.Parse) => runtime helper class. */
    public const KEYWORD_RUNTIME_CLASSES = [
        'string' => 'System.String', 'char' => 'System.Char', 'int' => 'System.Int32', 'long' => 'System.Int64',
        'short' => 'System.Int16', 'byte' => 'System.Byte', 'sbyte' => 'System.SByte', 'uint' => 'System.UInt32',
        'ulong' => 'System.UInt64', 'ushort' => 'System.UInt16', 'double' => 'System.Double', 'float' => 'System.Single',
        'decimal' => 'System.Decimal', 'bool' => 'System.Boolean', 'object' => 'System.Object',
    ];

    private const DELEGATES = ['Func', 'Action', 'Predicate', 'Comparison', 'Converter', 'EventHandler'];

    private const array EVENT_HANDLERS = [
        'PropertyChangedEventHandler' => 'ComponentModel\\PropertyChangedEventArgs', 'ComponentModel.PropertyChangedEventHandler' => 'ComponentModel\\PropertyChangedEventArgs',
        'NotifyCollectionChangedEventHandler' => 'Collections\\Specialized\\NotifyCollectionChangedEventArgs', 'Collections.Specialized.NotifyCollectionChangedEventHandler' => 'Collections\\Specialized\\NotifyCollectionChangedEventArgs',
    ];

    private const SEQUENCE_INTERFACES = [
        'IEnumerable', 'ICollection', 'IList', 'IReadOnlyList', 'IReadOnlyCollection',
    ];

    /** The sequence interfaces that System.Collections has without type arguments. */
    public const NON_GENERIC_SEQUENCES = ['IEnumerable', 'ICollection', 'IList', 'IDictionary'];

    public function __construct(private readonly SymbolTable $symbols) {}

    /**
     * @param array<string, Type> $typeParams type parameters in scope
     */
    public function resolve(TypeRef $ref, ResolutionContext $ctx, array $typeParams = []): Type
    {
        if (str_starts_with($ref->name, '[')) {
            // "[]", "[,]"
            return Type::multiArray($this->resolve($ref->args[0], $ctx, $typeParams), strlen($ref->name) - 1)->withNullable($ref->nullable);
        }

        $args = array_map(fn(TypeRef $a): Type => $this->resolve($a, $ctx, $typeParams), $ref->args);
        if (isset($ctx->typeAliases[$ref->name]) && $args === []) {
            $type = $this->resolve($ctx->typeAliases[$ref->name], $ctx, $typeParams);

            return $ref->nullable ? $type->withNullable() : $type;
        }
        if ($ref->name === '()') {
            return Type::tuple($args, $ref->names)->withNullable($ref->nullable);
        }
        if (isset(self::KEYWORDS[$ref->name])) {
            return $this->keywordType($ref);
        }
        if (isset($typeParams[$ref->name]) && $ref->args === []) {
            return $typeParams[$ref->name]->withNullable($ref->nullable);
        }

        return $this->libraryType($ref, $ctx, $args) ?? $this->declaredType($ref, $ctx, $typeParams, $args);
    }

    /** int, long, double, string, object, ...: C#'s keywords for types. */
    private function keywordType(TypeRef $ref): Type
    {
        if (isset(Type::INTEGRAL_RANGES[$ref->name])) {
            return Type::integral($ref->name)->withNullable($ref->nullable);
        }
        if (in_array($ref->name, ['float', 'decimal'], true)) {
            return Type::floating($ref->name)->withNullable($ref->nullable && $ref->name === 'float' || $ref->nullable);
        }

        return $this->primitive(self::KEYWORDS[$ref->name])->withNullable($ref->nullable);
    }

    /**
     * What .NET's names stand for in SharpPHP: System's primitives by name (Int32, System.String), the delegates
     * (Func, Action, EventHandler, Predicate, the runtime library's event handlers), the sequence interfaces
     * (IEnumerable<T>, IList<T>, ...), IEnumerator and ValueTask (a Task); null for any other name.
     *
     * @param list<Type> $args the type arguments, resolved
     */
    private function libraryType(TypeRef $ref, ResolutionContext $ctx, array $args): ?Type
    {
        $simple = str_starts_with($ref->name, 'System.') ? substr($ref->name, 7) : $ref->name;
        // A project type named like a System alias (class Single) shadows it, as in C#.
        if (isset(self::SYSTEM_PRIMITIVES[$simple]) && $args === [] && !$this->isProjectType($ref->name, $ctx)) {
            if (isset(self::SYSTEM_INTEGRALS[$simple])) {
                return Type::integral(self::SYSTEM_INTEGRALS[$simple])->withNullable($ref->nullable);
            }
            if ($simple === 'Single' || $simple === 'Decimal') {
                return Type::floating($simple === 'Single' ? 'float' : 'decimal')->withNullable($ref->nullable);
            }

            return $this->primitive(self::SYSTEM_PRIMITIVES[$simple])->withNullable($ref->nullable);
        }
        // Delegates of the runtime library's events: (object sender, PropertyChangedEventArgs e) => void.
        $eventArgs = self::EVENT_HANDLERS[$simple] ?? null;
        if ($eventArgs !== null && $this->findClass($ref->name, $ctx) === null) {
            return Type::closure([Type::mixed(), Type::class(Names::RUNTIME_NAMESPACE . '\\System\\' . $eventArgs), Type::void()])->withNullable($ref->nullable);
        }
        if (in_array($simple, self::DELEGATES, true)) {
            if ($simple === 'Action') {
                $args[] = Type::void();
            } elseif ($simple === 'EventHandler' && $args === [] && $ref->args === []) {
                $args = [Type::mixed(), Type::class(Names::RUNTIME_NAMESPACE . '\\System\\EventArgs'), Type::void()];
            } elseif ($simple === 'EventHandler') {
                // (object sender, TEventArgs e) => void
                $args = [Type::mixed(), $args[0] ?? Type::class(Names::RUNTIME_NAMESPACE . '\\System\\EventArgs'), Type::void()];
            } elseif ($simple === 'Predicate') {
                $args[] = Type::bool();
            } elseif ($simple === 'Comparison' && count($args) === 1) {
                // int Comparison<T>(T x, T y)
                $args = [$args[0], $args[0], Type::int()];
            }

            return Type::closure($args)->withNullable($ref->nullable);
        }
        $sequence = $this->sequenceType($ref, $ctx, $simple, $args);
        if ($sequence !== null) {
            return $sequence->withNullable($ref->nullable);
        }

        // A ValueTask is a Task.
        $found = in_array($simple, ['ValueTask', 'Threading.Tasks.ValueTask'], true) ? $this->findClass($ref->name, $ctx) : null;
        if (in_array($simple, ['ValueTask', 'Threading.Tasks.ValueTask'], true) && ($found === null || $found->fqn === Names::RUNTIME_NAMESPACE . '\\System\\Threading\\Tasks\\ValueTask')) {
            return Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Threading\\Tasks\\Task', $args, $ref->nullable);
        }

        return null;
    }

    /**
     * IEnumerable<T>, ICollection<T>, IList<T>, IReadOnlyCollection<T>, IReadOnlyList<T>, and System.Collections'
     * non-generic IEnumerable, ICollection and IList: by name and arity, as C# finds them. IEnumerable without type
     * arguments is the non-generic one where System.Collections is imported, and SP0305 elsewhere.
     *
     * @param list<Type> $args
     */
    private function sequenceType(TypeRef $ref, ResolutionContext $ctx, string $simple, array $args): ?Type
    {
        $nonGeneric = str_starts_with($simple, 'Collections.') && !str_starts_with($simple, 'Collections.Generic.') ? substr($simple, 12) : null;
        if ($nonGeneric !== null) {
            if (!in_array($nonGeneric, self::NON_GENERIC_SEQUENCES, true)) {
                return null;
            }
            if ($args !== []) {
                throw CompileError::at('SP0308', "The non-generic type '$ref->name' cannot be used with type arguments", $ctx->file, $ref->line, $ref->column);
            }

            return Type::nonGeneric($nonGeneric);
        }
        $name = str_starts_with($simple, 'Collections.Generic.') ? substr($simple, 20) : $simple;
        // IDictionary without type arguments, with using System.Collections: the non-generic one.
        if ($name === 'IDictionary' && $args === [] && $name === $ref->name && in_array('System.Collections', $ctx->namespacesInScope(), true)) {
            return Type::nonGeneric($name);
        }
        if (!in_array($name, self::SEQUENCE_INTERFACES, true)) {
            return null;
        }
        if (count($args) === 1) {
            return Type::iterable($args[0], $name);
        }
        if ($args === [] && $name === $ref->name && in_array($name, self::NON_GENERIC_SEQUENCES, true) && in_array('System.Collections', $ctx->namespacesInScope(), true)) {
            return Type::nonGeneric($name);
        }

        throw CompileError::at('SP0305', "Using the generic type '$name<T>' requires 1 type arguments", $ctx->file, $ref->line, $ref->column);
    }

    /**
     * A class, struct, interface, enum, record or delegate declared in the project or a PHP library: SP0246 when there
     * is none, SP0122 for a private nested type used outside its container, SP0305/SP0308 for the wrong number of
     * type arguments. A nested type of a generic type takes the outer type's arguments (Node in Tree<T>).
     *
     * @param array<string, Type> $typeParams
     * @param list<Type> $args
     */
    private function declaredType(TypeRef $ref, ResolutionContext $ctx, array $typeParams, array $args): Type
    {
        $symbol = $this->findClass($ref->name, $ctx, $ref, count($args));
        if ($symbol === null) {
            throw CompileError::at(
                'SP0246',
                "The type or namespace name '{$ref->name}' could not be found (are you missing a using directive or an assembly reference?)",
                $ctx->file,
                $ref->line,
                $ref->column,
            );
        }

        if ($symbol->kind === 'delegate') {
            return $this->delegateType($symbol, $args)->withNullable($ref->nullable);
        }

        // Node in Tree<T>: Node of the same T.
        if ($symbol->outerTypeParams > 0 && count($args) === count($symbol->typeParams) - $symbol->outerTypeParams) {
            $outer = array_map(static fn(string $name): Type => $typeParams[$name] ?? Type::typeParam($name), array_slice($symbol->typeParams, 0, $symbol->outerTypeParams));
            $args = [...$outer, ...$args];
        }
        if ($symbol->isPrivate && $symbol->container !== null && !str_starts_with(strtolower(Names::phpNamespace($ctx->namespace)) . '\\', strtolower($symbol->container) . '\\')) {
            // (At the name of the nested type: "Hidden" of Outer.Hidden, written without spaces.)
            $dot = strrpos($ref->name, '.');
            throw CompileError::at('SP0122', "'{$symbol->displayName()}' is inaccessible due to its protection level", $ctx->file, $ref->line, $ref->column + ($dot === false ? 0 : $dot + 1));
        }

        // Using a generic type without its arguments: C#'s CS0305 (the non-generic types of System.Collections do not exist).
        $generic = count($symbol->typeParams);
        $runtimeGeneric = str_starts_with($symbol->fqn, Names::RUNTIME_NAMESPACE . '\\System\\Collections\\Generic\\');
        if ($generic !== count($args) && (!$symbol->external || ($runtimeGeneric && $generic > 0))) {
            throw $generic > 0
                ? CompileError::at('SP0305', "Using the generic type '{$symbol->displayName()}' requires $generic type arguments", $ctx->file, $ref->line, $ref->column)
                : CompileError::at('SP0308', "The non-generic type '{$symbol->displayName()}' cannot be used with type arguments", $ctx->file, $ref->line, $ref->column);
        }

        return Type::class($symbol->fqn, $args, $ref->nullable);
    }

    /** @var array<string, true> delegate types being resolved (delegate D Next(D d) refers to itself) */
    private array $resolvingDelegates = [];

    /**
     * delegate int Transform(int x): the closure type (int) => int, as Func<int, int> is. Generic
     * delegates bind their type parameters to the arguments: Producer<string> for delegate T Producer<T>().
     *
     * @param list<Type> $args
     */
    private function delegateType(TypeSymbol $symbol, array $args): Type
    {
        $decl = $symbol->delegateDecl;
        $ctx = $symbol->delegateContext;
        $invoke = $decl?->members[0] ?? null;
        if ($decl === null || $ctx === null || !$invoke instanceof \SharpPhp\Syntax\MethodDecl || isset($this->resolvingDelegates[$symbol->fqn])) {
            return Type::closure([]);
        }
        $this->resolvingDelegates[$symbol->fqn] = true;
        try {
            $map = [];
            foreach ($decl->typeParams as $i => $name) {
                $map[$name] = $args[$i] ?? Type::typeParam($name);
            }
            $types = [];
            $required = 0;
            foreach ($invoke->params as $param) {
                $types[] = $param->type !== null ? $this->resolve($param->type, $ctx, $map) : Type::mixed();
                $required += $param->default === null && $param->modifier !== 'params' ? 1 : 0;
            }
            $types[] = $this->resolve($invoke->returnType ?? new TypeRef('void', [], false), $ctx, $map);
            $last = $invoke->params !== [] ? $invoke->params[array_key_last($invoke->params)] : null;
            $name = $symbol->shortName() . ($decl->typeParams !== [] ? '<' . implode(', ', array_map(static fn(Type $t): string => $t->describe(), array_values($map))) . '>' : '');

            return Type::closure($types, [
                'name' => $name,
                'names' => array_map(static fn(\SharpPhp\Syntax\Parameter $p): string => $p->name, $invoke->params),
                'required' => $required,
                'params' => $last?->modifier === 'params',
                'decl' => $symbol->fqn,
                // delegate bool TryParse(string s, out int value): ref, out and in of each parameter ('' for none).
                'refs' => array_map(static fn(\SharpPhp\Syntax\Parameter $p): string => in_array($p->modifier, ['ref', 'out', 'in'], true) ? (string) $p->modifier : '', $invoke->params),
            ]);
        } finally {
            unset($this->resolvingDelegates[$symbol->fqn]);
        }
    }

    private function isProjectType(string $name, ResolutionContext $ctx): bool
    {
        $symbol = str_starts_with($name, 'System.') ? null : $this->findClass($name, $ctx);

        return $symbol !== null && !$symbol->external;
    }

    public function primitive(string $kind): Type
    {
        return match ($kind) {
            'int' => Type::int(),
            'float' => Type::float(),
            'string' => Type::string(),
            'char' => Type::char(),
            'bool' => Type::bool(),
            'void' => Type::void(),
            'object' => Type::object(),
            default => Type::mixed(),
        };
    }

    /** A type nested in a base class of the class the code is in, or of the types around that. */
    private function inheritedNested(string $class, string $name): ?TypeSymbol
    {
        for ($outer = $this->symbols->find($class); $outer !== null; $outer = $outer->container !== null ? $this->symbols->find($outer->container) : null) {
            for ($base = $outer->baseClass !== null ? $this->symbols->find($outer->baseClass) : null; $base !== null && !$base->external; $base = $base->baseClass !== null ? $this->symbols->find($base->baseClass) : null) {
                $nested = $this->symbols->find($base->fqn . '\\' . Names::phpClass($name));
                if ($nested !== null && $nested->container !== null) {
                    return $nested;
                }
            }
        }

        return null;
    }

    /**
     * Finds a class by C# name using C# lookup rules:
     * enclosing namespaces first, then using directives, then the global namespace.
     */
    public function findClass(string $dotted, ResolutionContext $ctx, ?Node $at = null, ?int $arity = null): ?TypeSymbol
    {
        $first = explode('.', $dotted, 2)[0];
        if (isset($ctx->aliases[$first])) {
            $rest = substr($dotted, strlen($first));
            $found = $this->symbols->find(Names::phpClass($ctx->aliases[$first] . $rest));
            if ($found !== null) {
                return $found;
            }
        }

        // Enclosing namespaces: A.B.C => A.B.C.X, A.B.X, A.X
        $ns = $ctx->namespace;
        while ($ns !== '') {
            $found = $this->symbols->find(Names::phpClass($ns . '.' . $dotted));
            if ($found !== null) {
                return $found;
            }
            $pos = strrpos($ns, '.');
            $ns = $pos === false ? '' : substr($ns, 0, $pos);
        }

        $inherited = $ctx->class !== null ? $this->inheritedNested($ctx->class, $dotted) : null;
        if ($inherited !== null) {
            return $inherited;
        }

        // A type of the program in the global namespace comes before the usings of the file, as in C#.
        $global = !str_contains($dotted, '.') ? $this->symbols->find(Names::phpClass($dotted)) : null;
        if ($global !== null && !$global->external) {
            return $global;
        }

        if (!str_contains($dotted, '.')) {
            $matches = [];
            foreach (array_unique([...$ctx->usings, ...ResolutionContext::IMPLICIT_USINGS]) as $using) {
                $found = $this->symbols->find(Names::phpClass($using . '.' . $dotted));
                if ($found !== null) {
                    $matches[strtolower($found->fqn)] = $found;
                }
            }
            // IEnumerator and IEnumerator<T> with System.Collections and System.Collections.Generic imported: by arity.
            $sameArity = $arity !== null && count($matches) > 1 ? array_filter($matches, static fn(TypeSymbol $s): bool => count($s->typeParams) === $arity) : [];
            if ($sameArity !== []) {
                $matches = $sameArity;
            }
            if (count($matches) > 1 && $at !== null) {
                $names = implode("' and '", array_map(static fn(TypeSymbol $s): string => $s->csharpName(), $matches));
                throw CompileError::at('SP0104', "'$dotted' is an ambiguous reference between '$names'", $ctx->file, $at->line, $at->column);
            }
            if ($matches !== []) {
                return reset($matches);
            }
        }

        $found = $this->globalOrFallback($dotted);
        // Dictionary<string, int>.KeyCollection: a type of the runtime library nested in one that is in scope.
        [$first, $rest] = explode('.', $dotted, 2) + [1 => ''];
        $container = $found === null && $rest !== '' ? $this->findClass($first, $ctx) : null;
        if ($container !== null && $container->external) {
            $found = $this->symbols->find($container->fqn . '\\' . Names::phpClass($rest));
        }
        $dot = strrpos($dotted, '.');
        if ($found !== null || $dot === false) {
            return $found;
        }
        // Derived.Item, of a type nested in a base class.
        $outer = $this->findClass(substr($dotted, 0, $dot), $ctx);

        return $outer !== null && !$outer->external ? $this->inheritedNested($outer->fqn, substr($dotted, $dot + 1)) : null;
    }

    /**
     * A class of the global namespace, or else one of System.IO and System.Threading (imported implicitly,
     * after everything else). A class built into PHP, such as \Directory, does not hide the .NET type of the
     * same name: C# code means System.IO.Directory. A global class of the program or of a package (Laravel's
     * File alias) still comes first.
     */
    private function globalOrFallback(string $dotted): ?TypeSymbol
    {
        $found = $this->symbols->find(Names::phpClass($dotted));
        if (str_contains($dotted, '.') || ($found !== null && !self::isBuiltIntoPhp($found))) {
            return $found;
        }
        foreach (ResolutionContext::FALLBACK_USINGS as $using) {
            $fallback = $this->symbols->find(Names::phpClass($using . '.' . $dotted));
            if ($fallback !== null) {
                return $fallback;
            }
        }

        return $found;
    }

    /** A class or interface of PHP itself or of one of its extensions (\Directory, \DateTime), not of PHP code. */
    private static function isBuiltIntoPhp(TypeSymbol $symbol): bool
    {
        return $symbol->external
            && (class_exists($symbol->fqn, false) || interface_exists($symbol->fqn, false))
            && (new \ReflectionClass($symbol->fqn))->isInternal();
    }
}
