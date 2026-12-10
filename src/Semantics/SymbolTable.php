<?php

declare(strict_types=1);

namespace SharpPhp\Semantics;

use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;

/**
 * All types visible to the compiler.
 *
 * Project types are declared by the compiler. Anything else (the runtime library under
 * SharpPhp\Runtime, PHP built-ins, Composer packages) is loaded lazily via reflection.
 * Generic information for PHP classes comes from @template / @return / @var / @sharp-element docblocks.
 */
final class SymbolTable
{
    /** The runtime classes of the floating-point types: their constants have the type. */
    private const FLOATING_CLASSES = [
        'SharpPhp\\Runtime\\System\\Double' => 'double', 'SharpPhp\\Runtime\\System\\Single' => 'float',
        'SharpPhp\\Runtime\\System\\Decimal' => 'decimal',
    ];

    /** The runtime classes of the integral types: their constants have the type. */
    private const INTEGRAL_CLASSES = [
        'SharpPhp\\Runtime\\System\\Int32' => 'int', 'SharpPhp\\Runtime\\System\\Int64' => 'long',
        'SharpPhp\\Runtime\\System\\Int16' => 'short', 'SharpPhp\\Runtime\\System\\UInt16' => 'ushort',
        'SharpPhp\\Runtime\\System\\UInt32' => 'uint', 'SharpPhp\\Runtime\\System\\UInt64' => 'ulong',
        'SharpPhp\\Runtime\\System\\Byte' => 'byte', 'SharpPhp\\Runtime\\System\\SByte' => 'sbyte',
    ];

    /** The extension methods of the runtime library that are not LINQ's: the class of each. */
    private const RUNTIME_EXTENSIONS = [
        'AsReadOnly' => 'Collections\\Generic\\CollectionExtensions', 'GetValueOrDefault' => 'Collections\\Generic\\CollectionExtensions',
        'Remove' => 'Collections\\Generic\\CollectionExtensions', 'TryAdd' => 'Collections\\Generic\\CollectionExtensions',
        'ToFrozenDictionary' => 'Collections\\Frozen\\FrozenDictionary', 'ToFrozenSet' => 'Collections\\Frozen\\FrozenSet',
        'ToImmutableArray' => 'Collections\\Immutable\\ImmutableArray', 'ToImmutableDictionary' => 'Collections\\Immutable\\ImmutableDictionary',
        'ToImmutableHashSet' => 'Collections\\Immutable\\ImmutableHashSet', 'ToImmutableList' => 'Collections\\Immutable\\ImmutableList',
        'ToImmutableSortedDictionary' => 'Collections\\Immutable\\ImmutableSortedDictionary',
        'ToImmutableSortedSet' => 'Collections\\Immutable\\ImmutableSortedSet',
        'AsMemory' => 'MemoryExtensions',
    ];

    /** A closure type in a docblock: \Closure(int, string): bool (PHPStan syntax). */
    private const CLOSURE_DOC = '\\\\?(?:Closure|callable)\([^)\r\n]*\)\s*:\s*[^\s$]+';

    /**
     * A type in a docblock, with generics that may contain spaces and nest (array<string, List<int>>),
     * array suffixes and unions: ?int, string[], array<string, int>|null, $this.
     */
    private const TYPE_DOC = '(?:object\{[^}]*\}|\$this|\??[\\\\\w-]+(?:\.[\\\\\w-]+)*(?<g><(?:[^<>]|(?&g))*>)?(?:\[\])*)(?:\|(?:\??[\\\\\w-]+(?:\.[\\\\\w-]+)*(?&g)?(?:\[\])*))*';

    /** @var array<string, TypeSymbol> */
    private array $project = [];

    /** @var array<string, TypeSymbol|false> lowercase FQN => class loaded through reflection */
    private array $external = [];

    /** @var array<string, true> FQNs (exact case) that no class or autoloader answered to */
    private array $missing = [];

    /** @var array<string, true> */
    private array $namespaces = [];

    /** @var array<string, array<string, string>> file => (alias => FQN) from its use statements */
    private array $fileImports = [];

    /** File whose use statements apply to the docblock currently being read. */
    private ?string $docFile = null;

    /** @var array<string, array<string, Type>> runtime class => what the type parameters of its base classes are */
    private array $inheritedTypes = [];

    /** @var list<string> template names of the method being loaded (see load()) */
    private array $methodTemplates = [];

    /** @var array<string, TypeSymbol> anonymous types by name; names are case-sensitive, like their properties */
    private array $anonymous = [];

    /** @var list<MemberSymbol> extension methods of the project, in declaration order */
    private array $extensions = [];

    /** @var list<MemberSymbol> static members of extension blocks (C# 14) */
    private array $staticExtensions = [];

    public function __construct()
    {
        // T? of a T without the struct constraint is the T of a struct or an enum (Type::substitute()).
        Type::valueTypesBy(function (Type $type): bool {
            $symbol = $this->symbolForType($type);

            return $symbol !== null && ($symbol->isStruct || $symbol->isEnum());
        });
        // Messages name types without their namespaces (Type::display()).
        Type::displayNamesBy(function (string $class): ?array {
            $symbol = $this->find($class);

            return $symbol !== null ? [$symbol->displayName(typeParams: false), $symbol->outerTypeParams] : null;
        });
    }

    public function declare(TypeSymbol $symbol): ?TypeSymbol
    {
        $key = strtolower($symbol->fqn);
        if (isset($this->project[$key])) {
            return $this->project[$key];
        }
        $this->project[$key] = $symbol;
        $this->addNamespace(Names::namespaceOf($symbol->fqn));

        return null;
    }

    /** @return list<TypeSymbol> */
    public function projectTypes(): array
    {
        return array_values($this->project);
    }

    /** Registers an extension method of a project class (see MemberSymbol::$isExtension). */
    public function addExtension(MemberSymbol $method): void
    {
        $this->extensions[] = $method;
    }

    /**
     * The project's extension methods; which of them a file sees, and which apply to a receiver, is
     * for ExtensionMethods to decide.
     *
     * @return list<MemberSymbol>
     */
    public function extensions(): array
    {
        return $this->extensions;
    }

    /**
     * The runtime library's extension methods (@sharp-extension) named $name, or all of them.
     *
     * @return list<MemberSymbol>
     */
    public function runtimeExtensions(?string $name): array
    {
        $methods = [];
        foreach ($name === null ? self::RUNTIME_EXTENSIONS : array_intersect_key(self::RUNTIME_EXTENSIONS, [$name => true]) as $method => $class) {
            $member = $this->find(Names::RUNTIME_NAMESPACE . '\\System\\' . $class)?->members[$method] ?? null;
            foreach ($member !== null ? [$member, ...$member->overloads] : [] as $overload) {
                if ($overload->isExtension) {
                    $methods[] = $overload;
                }
            }
        }

        return $methods;
    }

    public function addStaticExtension(MemberSymbol $member): void
    {
        $this->staticExtensions[] = $member;
    }

    /**
     * Static members of the project's extension blocks: string.Repeat(...), string.Empty-like properties.
     *
     * @return list<MemberSymbol>
     */
    public function staticExtensions(): array
    {
        return $this->staticExtensions;
    }

    public function isProjectType(string $fqn): bool
    {
        return isset($this->project[strtolower(ltrim($fqn, '\\'))]);
    }

    /**
     * The type of a fully qualified PHP name (App\Models\User, a leading backslash allowed): an anonymous type, a
     * project type (case-insensitive), or a PHP class, interface or enum loaded through reflection on first use. Null
     * when there is none; a miss is remembered for that exact spelling only.
     */
    public function find(string $fqn): ?TypeSymbol
    {
        if (isset($this->anonymous[$fqn])) {
            return $this->anonymous[$fqn];
        }
        $fqn = ltrim($fqn, '\\');
        $key = strtolower($fqn);
        if (isset($this->project[$key])) {
            return $this->project[$key];
        }
        if (isset($this->external[$key]) && $this->external[$key] !== false) {
            return $this->external[$key];
        }
        // A class PHP knows is found under any case, but an autoloader (PSR-4 on a case-sensitive file
        // system) may load it only under its exact name: remember a miss for that spelling only, so that
        // looking up "date" does not hide the class Date.
        if (isset($this->missing[$fqn])) {
            return null;
        }
        // (A class loaded while another one's method is read, as a message's type name may load one, leaves the
        // type parameters of that method and the file its docblock's names are resolved in alone.)
        [$templates, $docFile] = [$this->methodTemplates, $this->docFile];
        try {
            $symbol = $this->load($fqn);
        } finally {
            [$this->methodTemplates, $this->docFile] = [$templates, $docFile];
        }
        if ($symbol === null) {
            $this->missing[$fqn] = true;

            return null;
        }
        $this->external[$key] = $symbol;

        return $symbol;
    }

    public function addNamespace(string $phpNamespace): void
    {
        $parts = $phpNamespace === '' ? [] : explode('\\', strtolower($phpNamespace));
        $prefix = '';
        foreach ($parts as $part) {
            $prefix = $prefix === '' ? $part : $prefix . '\\' . $part;
            $this->namespaces[$prefix] = true;
        }
    }

    public function namespaceExists(string $phpNamespace): bool
    {
        $key = strtolower($phpNamespace);
        if (isset($this->namespaces[$key])) {
            return true;
        }
        $runtime = strtolower(Names::RUNTIME_NAMESPACE) . '\\';
        if (str_starts_with($key . '\\', $runtime . 'system\\')) {
            $relative = substr($phpNamespace, strlen(Names::RUNTIME_NAMESPACE) + 1);

            return is_dir(dirname(__DIR__) . '/Runtime/' . str_replace('\\', '/', $relative));
        }

        return false;
    }

    /** The class behind a class type, or behind a type parameter's class constraint. */
    public function symbolForType(Type $type): ?TypeSymbol
    {
        if (($type->kind === 'class' || $type->kind === 'typeparam') && $type->class !== null) {
            return $this->find($type->class);
        }

        return null;
    }

    /**
     * Interfaces of the type, of its base classes and their base interfaces (each once).
     *
     * @return list<TypeSymbol>
     */
    public function interfacesOf(TypeSymbol $type): array
    {
        $queue = [];
        for ($current = $type; $current !== null; $current = $current->baseClass !== null ? $this->find($current->baseClass) : null) {
            array_push($queue, ...$current->interfaces);
        }
        $seen = [];
        $result = [];
        while ($queue !== []) {
            $fqn = array_shift($queue);
            $interface = $this->find($fqn);
            if ($interface === null || isset($seen[strtolower($fqn)])) {
                continue;
            }
            $seen[strtolower($fqn)] = true;
            $result[] = $interface;
            array_push($queue, ...$interface->interfaces);
        }

        return $result;
    }

    /**
     * "@sharp-hidden Add, Clear" on a runtime class and "@sharp-hidden" on its members: the C# names it has no member
     * of (see TypeSymbol::$hidden). PHP's own methods (an exception's getMessage(), an enum's cases()) have none either.
     *
     * @param ReflectionClass<object> $class
     */
    private function hideMembers(ReflectionClass $class, TypeSymbol $symbol): void
    {
        if (!$this->isRuntime($symbol)) {
            return;
        }
        if (preg_match('/@sharp-hidden\s+([^\r\n*]+)/', (string) $class->getDocComment(), $m) === 1) {
            foreach (array_map(trim(...), explode(',', $m[1])) as $name) {
                $symbol->hidden[$name] = true;
            }
        }
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            // (Not those of PHP's interfaces: Countable's count() is where an IDictionary<K, V>'s Count comes from.)
            if ($method->isInternal() && !$method->isConstructor() && !$method->getDeclaringClass()->isInterface()) {
                $symbol->hidden[ucfirst($method->getName())] = true;
            } elseif (str_contains((string) $method->getDocComment(), '@sharp-hidden')) {
                $symbol->hidden[ucfirst($method->getName())] = true;
            } elseif (preg_match('/@internal\b/', (string) $method->getDocComment()) === 1
                && preg_match('/@sharp-(name|implicit|explicit|operator|property|receiver)\b/', (string) $method->getDocComment()) !== 1) {
                // A helper the compiler calls (String_::lower()): .NET's type has no such member ("abc".lower() is
                // CS1061, as in C#); the compiler finds it with findHelper().
                $symbol->hidden[$method->getName()] = true;
                if (isset($symbol->members[$method->getName()])) {
                    $symbol->helpers[$method->getName()] = $symbol->members[$method->getName()];
                }
            }
        }
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (str_contains((string) $property->getDocComment(), '@sharp-hidden')) {
                $symbol->hidden[$property->getName()] = true;
            }
        }
        foreach (array_keys($symbol->hidden) as $name) {
            unset($symbol->members[$name], $symbol->members[$name . '()']);
        }
    }

    /** Finds a member on the type, its base classes and its interfaces. */
    public function findMember(TypeSymbol $type, string $name): ?MemberSymbol
    {
        return $this->lookupMember($type, $name);
    }

    /** A runtime class's helper that C# does not see (see TypeSymbol::$helpers), for the compiler's own calls. */
    public function findHelper(TypeSymbol $type, string $name): ?MemberSymbol
    {
        return $type->helpers[$name] ?? null;
    }

    /** The element type of a collection type: int for a List<int> and for a class that implements IEnumerable<int>. */
    public function elementType(Type $type): ?Type
    {
        $symbol = $type->isClass() ? $this->symbolForType($type) : null;
        if ($symbol === null) {
            return null;
        }
        $subst = $symbol->substitutionFor($type);
        if ($symbol->elementType !== null) {
            return $symbol->elementType->substitute($subst);
        }
        foreach ([$symbol->baseClass, ...$symbol->interfaces] as $super) {
            $args = $super !== null ? $symbol->supertypeArgs[strtolower($super)] ?? [] : [];
            $element = $super !== null && !$symbol->external ? $this->elementType(Type::class($super, array_map(static fn(Type $t): Type => $t->substitute($subst), $args))) : null;
            if ($element !== null) {
                return $element;
            }
        }

        return null;
    }

    /**
     * Whether a class of the runtime library is a collection of System.Collections only (ArrayList, Hashtable,
     * BitArray): no IEnumerable<T>, so LINQ needs Cast<T>() first, as in .NET.
     */
    public function isNonGenericOnly(TypeSymbol $type): bool
    {
        $nonGeneric = false;
        for ($current = $type; $current !== null; $current = $current->baseClass !== null ? $this->find($current->baseClass) : null) {
            if ($current->collections !== []) {
                return false;
            }
            $nonGeneric = $nonGeneric || $current->nonGenericCollections !== [];
        }
        foreach ($nonGeneric ? $this->interfacesOf($type) : [] as $interface) {
            if ($interface->collections !== []) {
                return false;
            }
        }

        return $nonGeneric;
    }

    /** @return list<Type> the collection interfaces a type of the project implements, inherited ones too */
    public function sequencesOf(TypeSymbol $type): array
    {
        $result = [];
        for ($current = $type; $current !== null && !$current->external; $current = $current->baseClass !== null ? $this->find($current->baseClass) : null) {
            array_push($result, ...$current->sequences);
        }
        foreach ($this->interfacesOf($type) as $interface) {
            array_push($result, ...$interface->sequences);
            // IDictionary<K, V> is an ICollection<KeyValuePair<K, V>>.
            $args = $interface->collections !== [] ? $this->supertypeArgs($type, array_values($type->typeParamTypes), $interface->fqn) : null;
            foreach ($args !== null ? $interface->collections : [] as $collection) {
                $result[] = Type::iterable($this->elementType(Type::class($interface->fqn, $args ?? [])), $collection);
            }
        }

        return $result;
    }

    private function lookupMember(TypeSymbol $type, string $name): ?MemberSymbol
    {
        if (isset($type->hidden[str_ends_with($name, '()') ? substr($name, 0, -2) : $name])) {
            return null;
        }
        $seen = [];
        $queue = [$type];
        while ($queue !== []) {
            $current = array_shift($queue);
            if (isset($seen[$current->fqn])) {
                continue;
            }
            $seen[$current->fqn] = true;
            if (isset($current->members[$name])) {
                return $current->members[$name];
            }
            if ($current->baseClass !== null && ($base = $this->find($current->baseClass)) !== null) {
                $queue[] = $base;
            }
            foreach ($current->interfaces as $interface) {
                if (($symbol = $this->find($interface)) !== null) {
                    $queue[] = $symbol;
                }
            }
        }

        return null;
    }

    /**
     * Whether $fqn is $baseFqn (compared case-insensitively) or derives from it through its base classes and
     * interfaces, at any depth; false when $fqn is not a known type.
     */
    public function isSubtypeOf(string $fqn, string $baseFqn): bool
    {
        $fqn = ltrim($fqn, '\\');
        $baseFqn = ltrim($baseFqn, '\\');
        if (strcasecmp($fqn, $baseFqn) === 0) {
            return true;
        }
        $symbol = $this->find($fqn);
        if ($symbol === null) {
            return false;
        }
        if ($symbol->baseClass !== null && $this->isSubtypeOf($symbol->baseClass, $baseFqn)) {
            return true;
        }
        foreach ($symbol->interfaces as $interface) {
            if ($this->isSubtypeOf($interface, $baseFqn)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The generic arguments $target has as a supertype of $from with arguments $fromArgs: for
     * "class Box<T> : IBox<T>", Box<Dog> is an IBox<Dog>, so [Dog]. Null when they are not known
     * (a PHP class, a base type named without its arguments).
     *
     * @param list<Type> $fromArgs
     * @return list<Type>|null
     */
    public function supertypeArgs(TypeSymbol $from, array $fromArgs, string $target, int $depth = 0): ?array
    {
        if (strcasecmp($from->fqn, ltrim($target, '\\')) === 0) {
            return count($fromArgs) === count($from->typeParams) ? $fromArgs : null;
        }
        if ($depth > 32) {
            return null;
        }
        $map = [];
        foreach ($from->typeParams as $i => $name) {
            $map[$name] = $fromArgs[$i] ?? Type::mixed();
        }
        foreach ([$from->baseClass, ...$from->interfaces] as $super) {
            if ($super === null || !$this->isSubtypeOf($super, $target)) {
                continue;
            }
            $symbol = $this->find($super);
            $args = $from->supertypeArgs[strtolower($super)] ?? null;
            if ($symbol === null || $args === null) {
                continue;
            }
            $result = $this->supertypeArgs($symbol, array_map(static fn(Type $t): Type => $t->substitute($map), $args), $target, $depth + 1);
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    /** @return list<MemberSymbol> the members declared required, of the class and its bases */
    public function requiredMembers(TypeSymbol $symbol): array
    {
        $members = [];
        for ($type = $symbol; $type !== null && !$type->external; $type = $type->baseClass !== null ? $this->find($type->baseClass) : null) {
            foreach ($type->members as $member) {
                if ($member->isRequired) {
                    $members[$member->name] ??= $member;
                }
            }
        }

        return array_values($members);
    }

    /**
     * What the type parameters of $owner, the type of $receiver or a base of it, are for a member of the receiver: T is
     * string for a member that Names : List<string> inherits.
     *
     * @return array<string, Type>
     */
    public function typeArguments(TypeSymbol $owner, Type $receiver): array
    {
        $symbol = $owner->typeParams !== [] ? $this->symbolForType($receiver) : null;
        if ($symbol === null || $symbol === $owner || $receiver->kind !== 'class') {
            return $owner->substitutionFor($receiver);
        }
        $args = $this->supertypeArgs($symbol, $receiver->args, $owner->fqn);

        return $args === null ? $owner->substitutionFor($receiver) : array_combine($owner->typeParams, $args);
    }

    public function isThrowable(string $fqn): bool
    {
        return $this->isSubtypeOf($fqn, 'Throwable');
    }

    /** True when the class (or one of its ancestors) declares a constructor. */
    public function hasConstructor(string $fqn): bool
    {
        $symbol = $this->find($fqn);
        while ($symbol !== null) {
            if ($symbol->hasConstructor) {
                return true;
            }
            $symbol = $symbol->baseClass !== null ? $this->find($symbol->baseClass) : null;
        }

        return false;
    }

    /**
     * Parameters accepted by "new T(...)": the constructor PHP will run, which may be inherited.
     * Null when the class has a constructor whose parameters are unknown.
     *
     * @return list<ParameterSymbol>|null
     */
    public function constructorParams(TypeSymbol $symbol): ?array
    {
        $current = $symbol;
        while ($current !== null) {
            if ($current->constructorParams !== null) {
                return $current->constructorParams;
            }
            if ($current->hasConstructor) {
                return null;
            }
            $current = $current->baseClass !== null ? $this->find($current->baseClass) : null;
        }

        return [];
    }

    /**
     * The anonymous type with these read-only properties, in this order. Like C#, objects with the
     * same property names and types share one type, named as C# shows it: "<anonymous type: int Id>".
     *
     * @param array<string, Type> $properties
     */
    public function anonymousType(array $properties): Type
    {
        $parts = [];
        foreach ($properties as $name => $type) {
            $parts[] = $type->describe() . ' ' . $name;
        }
        $name = $parts === [] ? Type::ANONYMOUS_PREFIX . '>' : Type::ANONYMOUS_PREFIX . ': ' . implode(', ', $parts) . '>';
        if (!isset($this->anonymous[$name])) {
            $symbol = new TypeSymbol('class', $name, false);
            foreach ($properties as $property => $type) {
                $symbol->addMember(new MemberSymbol('property', $property, false, $type, $symbol));
            }
            $this->anonymous[$name] = $symbol;
        }

        return Type::class($name);
    }

    /**
     * Parameters of a global PHP function, so that arguments are converted like for methods
     * (a List passed where the function takes an array). By-reference parameters are left untyped.
     *
     * @return list<ParameterSymbol>
     */
    public function functionParams(string $name): array
    {
        try {
            $function = new \ReflectionFunction($name);
        } catch (\ReflectionException) {
            return [];
        }
        $this->docFile = null;
        $params = [];
        foreach ($this->reflectionParams($function, new TypeSymbol('class', 'stdClass', true)) as $param) {
            $params[] = in_array($param->modifier, ['ref', 'out'], true) ? new ParameterSymbol($param->name, Type::mixed(), $param->modifier, $param->optional) : $param;
        }

        return $params;
    }

    /**
     * The C# name of a runtime library method: WriteLine for writeLine, or the one its "@sharp-name" gives (methods of
     * one name are overloads). Methods of PHP's own interfaces and internal ones have none and keep theirs; get_Now is
     * the getter of the static property Now (getNow, "@sharp-property").
     */
    private static function csharpMethod(ReflectionMethod $method, string $doc): string
    {
        $name = $method->getName();
        if (str_contains($doc, '@sharp-property')) {
            return substr($name, 0, 3) . '_' . substr($name, 3);
        }
        if (preg_match('/@sharp-name\s+(\w+)/', $doc, $m) === 1) {
            return $m[1];
        }
        if (str_contains($doc, '@internal')) {
            return $name;
        }
        foreach ([\ArrayAccess::class, \IteratorAggregate::class, \JsonSerializable::class] as $interface) {
            if (is_a($method->class, $interface, true) && method_exists($interface, $name)) {
                return $name;
            }
        }

        return ucfirst($name);
    }

    /** Classes of the SharpPHP runtime library keep C# arrays; other PHP code has PHP arrays. */
    /** A PHP default value as C# code writes it: null, true, 1, 1.5, "x", ' ' (a char), Color.Red. */
    private static function defaultText(\ReflectionParameter $parameter): ?string
    {
        try {
            $value = $parameter->getDefaultValue();
        } catch (\ReflectionException) {
            return null;
        }

        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            is_float($value) => \SharpPhp\Runtime\Op::shortest($value),
            is_string($value) => mb_strlen($value) === 1 && str_contains(strtolower($parameter->getName()), 'char') ? "'" . addcslashes($value, "'\\") . "'" : '"' . addcslashes($value, "\"\\") . '"',
            $value instanceof \UnitEnum => substr((string) strrchr('\\' . $value::class, '\\'), 1) . '.' . $value->name,
            default => null,
        };
    }

    /**
     * Editors show .NET's descriptions of the runtime library's types and members (see DotnetDocs), not the notes of
     * its PHP code.
     */
    private function useDotnetDocs(TypeSymbol $symbol): void
    {
        $csharp = $symbol->csharpName();
        $symbol->doc = DotnetDocs::type($csharp) ?? $symbol->doc;
        foreach ($symbol->members as $member) {
            foreach ([$member, ...$member->overloads] as $one) {
                // string's methods take the string first (PadLeft($s, $totalWidth)): .NET's instance methods.
                $count = count($one->params) - ($one->isStatic && $csharp === 'System.String' && ($one->params[0]->name ?? '') === 's' ? 1 : 0);
                $one->doc = DotnetDocs::member($csharp, $one->csharpName ?? $one->name, $one->kind, $count) ?? $one->doc;
            }
        }
    }

    private function isRuntime(TypeSymbol $self): bool
    {
        return str_starts_with($self->fqn, Names::RUNTIME_NAMESPACE . '\\');
    }

    /** Return type of a global PHP function (strlen => int). */
    public function functionReturnType(string $name): Type
    {
        try {
            $function = new \ReflectionFunction($name);
        } catch (\ReflectionException) {
            return Type::mixed();
        }

        return $this->reflectionType($function->getReturnType(), new TypeSymbol('class', 'stdClass', true));
    }

    // ------------------------------------------------------------------
    // Reflection import
    // ------------------------------------------------------------------

    private function load(string $fqn): ?TypeSymbol
    {
        if ($fqn === '' || !preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff\\\\]*$/', $fqn)) {
            return null;
        }
        if (!class_exists($fqn) && !interface_exists($fqn)) {
            return null;
        }

        $class = new ReflectionClass($fqn);
        $kind = $class->isInterface() ? 'interface' : ($class->isEnum() || is_subclass_of($class->getName(), \SharpPhp\Runtime\EnumValue::class) ? 'enum' : 'class');
        $symbol = new TypeSymbol($kind, $class->getName(), true);
        $this->external[strtolower($fqn)] = $symbol; // guard against recursion
        if ($class->getFileName() !== false) {
            $symbol->location = [$class->getFileName(), (int) $class->getStartLine(), 1];
        }
        $this->loadTypeInfo($class, $symbol);
        $this->nestRuntimeType($symbol);
        $this->loadConstructor($class, $symbol);
        // A runtime class that is a struct in .NET (DateTime, TimeSpan): a value type to C# code.
        $symbol->isStruct = str_contains((string) $class->getDocComment(), '@sharp-struct');
        $this->loadConstants($class, $symbol);
        // The protected members of a runtime class that C# code may derive from (Collection<T>.InsertItem).
        $protected = $this->isRuntime($symbol) && !$class->isFinal() && str_contains((string) $class->getDocComment(), '@sharp-inheritable');
        $this->loadProperties($class, $symbol, $protected);
        $this->loadMethods($class, $symbol, $protected);
        $this->hideMembers($class, $symbol);
        $this->addStaticAccessorProperties($symbol);
        $this->docFile = $class->getFileName() ?: null;
        $this->addMagicMembers($symbol, (string) $class->getDocComment(), $class);

        if (DotnetDocs::$enabled && $this->isRuntime($symbol)) {
            $this->useDotnetDocs($symbol);
        }

        return $symbol;
    }

    /**
     * A runtime class nested in another one in .NET (Dictionary<TKey, TValue>.KeyCollection, ImmutableList<T>.Builder),
     * a class of the namespace named after it: shown as C# names it, with the type arguments of the outer class.
     */
    private function nestRuntimeType(TypeSymbol $symbol): void
    {
        $slash = strrpos($symbol->fqn, '\\');
        if (!$this->isRuntime($symbol) || $slash === false || $symbol->typeParams === []) {
            return;
        }
        $outer = $this->find(substr($symbol->fqn, 0, $slash));
        if ($outer === null || $outer->typeParams === [] || array_slice($symbol->typeParams, 0, count($outer->typeParams)) !== $outer->typeParams) {
            return;
        }
        $symbol->namespace = $outer->namespace ?? $outer->csharpNamespace();
        $symbol->outerTypeParams = count($outer->typeParams);
    }

    /**
     * What a runtime or PHP class is: its base class and interfaces, abstract or sealed, its docblock's type parameters
     * (@template), collection interfaces (@sharp-collection), builder, the type arguments of what it extends
     * (@implements), and its element type (@sharp-element, or its base class's).
     *
     * @param ReflectionClass<object> $class
     */
    private function loadTypeInfo(ReflectionClass $class, TypeSymbol $symbol): void
    {
        $symbol->baseClass = $class->getParentClass() !== false ? $class->getParentClass()->getName() : null;
        $symbol->interfaces = $class->getInterfaceNames();
        $symbol->isAbstract = $class->isAbstract() && !$class->isInterface();
        $symbol->isSealed = $class->isFinal() && $this->isRuntime($symbol);
        $symbol->hasConstructor = $class->getConstructor() !== null;

        $this->docFile = $class->getFileName() ?: null;
        $symbol->isFlags = is_subclass_of($class->getName(), \SharpPhp\Runtime\EnumValue::class);
        $doc = (string) $class->getDocComment();
        $symbol->doc = $doc !== '' ? $doc : null;
        if (preg_match_all('/@(?:sharp-)?template(?:-(covariant|contravariant))?\s+(\w+)/', $doc, $m, PREG_SET_ORDER)) {
            foreach ($m as [, $variance, $name]) {
                $symbol->typeParams[] = $name;
                $symbol->typeParamTypes[$name] = Type::typeParam($name);
                if ($variance !== '' && $class->isInterface()) {
                    $symbol->variance[$name] = $variance === 'covariant' ? 'out' : 'in';
                }
            }
        }
        // "@sharp-collection IList, IReadOnlyList": the collection interfaces that a runtime class implements.
        if (preg_match('/@sharp-collection\s+([^\r\n*]+)/', $doc, $m)) {
            $symbol->collections = array_map(trim(...), explode(',', $m[1]));
        }
        // "@sharp-nongeneric ICollection, IList": System.Collections' interfaces that it implements.
        if (preg_match('/@sharp-nongeneric\s+([^\r\n*]+)/', $doc, $m)) {
            $symbol->nonGenericCollections = array_map(trim(...), explode(',', $m[1]));
        }
        $symbol->collectionBuilder = preg_match('/@sharp-builder\s+(\w+)/', $doc, $m) === 1 ? $m[1] : null;
        // "@implements IDictionary<TKey, TValue>": the type arguments of the base class and interfaces.
        if ($this->isRuntime($symbol) && preg_match_all('/@(?:implements|extends)\s+([\\\\\w]+<[^\r\n]+>)/', $doc, $m)) {
            foreach ($m[1] as $spec) {
                $super = $this->docType($spec, $symbol);
                if ($super->isClass()) {
                    $symbol->supertypeArgs[strtolower((string) $super->class)] = $super->args;
                }
            }
        }
        // What the type parameters of its base class are in the members it inherits (MatchCollection is a List<Match>).
        $base = $symbol->baseClass !== null && $this->isRuntime($symbol) ? $this->find($symbol->baseClass) : null;
        if ($base !== null) {
            $map = [];
            foreach ($base->typeParams as $i => $name) {
                $map[$name] = $symbol->supertypeArgs[strtolower($base->fqn)][$i] ?? Type::mixed();
            }
            $this->inheritedTypes[$symbol->fqn] = $map + array_map(static fn(Type $t): Type => $t->substitute($map), $this->inheritedTypes[$base->fqn] ?? []);
        }
        if (preg_match('/@sharp-element\s+([^\r\n*]+)/', $doc, $m)) {
            $symbol->elementType = $this->docType($m[1], $symbol);
        } elseif ($base !== null) {
            $symbol->elementType = $base->elementType?->substitute($this->inheritedTypes[$symbol->fqn]);
        }
    }

    /**
     * The parameters of its public constructor, read after the class's @template tags ("@param iterable<T> $collection"
     * is the class's T); a runtime class's last parameter "of" takes the type arguments (new List<int>()).
     *
     * @param ReflectionClass<object> $class
     */
    private function loadConstructor(ReflectionClass $class, TypeSymbol $symbol): void
    {
        // After the class's @template tags: "@param iterable<T> $collection" means the class's T.
        if ($class->getConstructor()?->isPublic()) {
            $this->docFile = $class->getConstructor()->getFileName() ?: null;
            $this->methodTemplates = preg_match_all('/@(?:sharp-)?template\s+(\w+)/', (string) $class->getConstructor()->getDocComment(), $cm) > 0 ? $cm[1] : [];
            $symbol->constructorParams = $this->reflectionParams($class->getConstructor(), $symbol);
            $last = $symbol->constructorParams === [] ? null : $symbol->constructorParams[array_key_last($symbol->constructorParams)];
            if ($this->isRuntime($symbol) && $last?->name === 'of') {
                $symbol->takesTypeArguments = true;
                array_pop($symbol->constructorParams);
            }
            // "@sharp-default TResult $result": new ValueTask<int>() and default(ValueTask<int>) complete with 0.
            $defaultOf = preg_match('/@sharp-default\s+(\w+)\s+\$(\w+)/', (string) $class->getConstructor()->getDocComment(), $dm) === 1 ? [$dm[1], $dm[2]] : null;
            foreach ($this->isRuntime($symbol) ? $this->docOverloads($class->getConstructor(), $symbol) : [] as [$params]) {
                $constructor = new MemberSymbol('constructor', $symbol->shortName(), false, Type::void(), $symbol, $params);
                $constructor->defaultOf = $defaultOf;
                $symbol->constructors[] = $constructor;
                $symbol->constructorParams = $params;
            }
            $this->methodTemplates = [];
        }
    }

    /**
     * Its public constants: an enum's cases (a flags enum's int constants too), and constants typed as C# has them
     * (int.MaxValue is an int, long.MaxValue a long, float.MaxValue a float).
     *
     * @param ReflectionClass<object> $class
     */
    private function loadConstants(ReflectionClass $class, TypeSymbol $symbol): void
    {
        foreach ($class->getReflectionConstants() as $constant) {
            if (!$constant->isPublic()) {
                continue;
            }
            $isFlag = $symbol->isFlags && is_int($constant->getValue());
            $isCase = $constant->isEnumCase() || $isFlag;
            if (($isCase || $this->isRuntime($symbol)) && str_contains((string) $constant->getDocComment(), '@internal')) {
                continue; // a combination of a flags enum's cases (StringSplitOptions: A | B), or the runtime's own
            }
            $type = $isCase ? Type::class($symbol->fqn) : $this->valueType($constant->getValue());
            // "@sharp-var char": a C# type that the PHP value does not tell (char.MaxValue is a char, not a string).
            if (!$isCase && $this->isRuntime($symbol)) {
                $type = $this->docTag((string) $constant->getDocComment(), 'sharp-var', $symbol) ?? $type;
            }
            // int.MaxValue is an int, long.MaxValue a long (PHP's integers have no size).
            $integral = self::INTEGRAL_CLASSES[$symbol->fqn] ?? null;
            if ($integral !== null && $type->isInt()) {
                $type = Type::integral($integral);
            }
            // float.MaxValue is a float, double.Epsilon a double, decimal.One a decimal.
            $floating = self::FLOATING_CLASSES[$symbol->fqn] ?? null;
            if ($floating !== null && $type->isFloat()) {
                $type = Type::floating($floating);
            }
            $member = new MemberSymbol($isCase ? 'case' : 'const', $constant->getName(), true, $type, $symbol);
            $member->doc = $constant->getDocComment() ?: null;
            $symbol->addMember($member);
        }
    }

    /**
     * Its public properties (and protected ones of a class C# may derive from), typed by @sharp-var or @var, events
     * (@sharp-event), and which of them cannot be assigned.
     *
     * @param ReflectionClass<object> $class
     */
    private function loadProperties(ReflectionClass $class, TypeSymbol $symbol, bool $protected): void
    {
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC | ($protected ? ReflectionProperty::IS_PROTECTED : 0)) as $property) {
            if ($this->isRuntime($symbol) && str_contains((string) $property->getDocComment(), '@internal')) {
                continue;
            }
            $this->docFile = $property->getDeclaringClass()->getFileName() ?: null;
            $type = $this->docTag((string) $property->getDocComment(), 'sharp-var', $symbol)
                ?? $this->docTag((string) $property->getDocComment(), 'var', $symbol)
                ?? $this->reflectionType($property->getType(), $symbol);
            $member = new MemberSymbol('property', $property->getName(), $property->isStatic(), $type, $symbol, visibility: $property->isPublic() ? 'public' : 'protected');
            $member->doc = $property->getDocComment() ?: null;
            $member->isEvent = str_contains((string) $member->doc, '@sharp-event');
            $member->isGetOnly = $this->isRuntime($symbol) && !$property->isStatic()
                && ($property->isReadOnly() || $property->isPrivateSet() || ($property->isVirtual() && !$property->hasHook(\PropertyHookType::Set)));
            $symbol->addMember($member);
        }
    }

    /**
     * Its public methods (and protected ones of a class C# may derive from), each with its C# overloads; a method
     * tagged @sharp-name joins the overloads of another, one tagged @sharp-instance is the instance form of a static
     * method (regex.IsMatch next to Regex.IsMatch).
     *
     * @param ReflectionClass<object> $class
     */
    private function loadMethods(ReflectionClass $class, TypeSymbol $symbol, bool $protected): void
    {
        $instanceVariants = [];
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC | ($protected ? ReflectionMethod::IS_PROTECTED : 0)) as $method) {
            if ($method->isConstructor() || ($method->class === \Countable::class && $this->isRuntime($symbol))) {
                continue; // (Count() of an interface that is Countable is LINQ's.)
            }
            $doc = (string) $method->getDocComment();
            [$name, $member] = $this->methodMember($method, $symbol, $class);
            $same = $this->isRuntime($symbol) && str_contains($doc, '@sharp-name') ? $symbol->members[$name . '()'] ?? $symbol->members[$name] ?? null : null;
            if ($same !== null && $same->kind === 'method') {
                array_push($same->overloads, $member, ...$member->overloads);
                $member->overloads = [];
                continue;
            }
            // "@sharp-instance IsMatch": what regex.IsMatch(input) calls, next to the static Regex.IsMatch(input, pattern).
            if (!$method->isStatic() && preg_match('/@sharp-instance\s+(\w+)/', $doc, $m) === 1) {
                $member->csharpName = $m[1];
                $instanceVariants[$m[1]] = $member;
                continue;
            }
            // Properties and methods live in different PHP namespaces (List.Count vs. list.Count()).
            $symbol->members[isset($symbol->members[$name]) ? $name . '()' : $name] = $member;
        }
        foreach ($instanceVariants as $name => $variant) {
            $static = $symbol->members[$name . '()'] ?? $symbol->members[$name] ?? null;
            if ($static !== null && $static->kind === 'method') {
                $static->instanceVariant = $variant;
            }
        }
    }

    /**
     * The C# member of a PHP method: its name (an operator's, a conversion's), C# return and parameter types from
     * the docblock, the type parameters the compiler passes (@sharp-reified, @sharp-default, @sharp-type,
     * @sharp-ordinal), and the overloads it answers (@sharp-overload).
     *
     * @param ReflectionClass<object> $class
     * @return array{0: string, 1: MemberSymbol} its C# name and the member
     */
    private function methodMember(ReflectionMethod $method, TypeSymbol $symbol, ReflectionClass $class): array
    {
        $doc = (string) $method->getDocComment();
        $this->docFile = $method->getFileName() ?: null;
        // Generic methods (Enumerable::Where<TSource>): their type parameters are in scope in their docs.
        $this->methodTemplates = preg_match_all('/@(?:sharp-)?template\s+(\w+)/', $doc, $m) > 0 ? $m[1] : [];
        // "@sharp-return char" states a C# type PHP has no name for; "@return" is the PHP view.
        $type = $this->docTag($doc, 'sharp-return', $symbol)
            ?? $this->docTag($doc, 'return', $symbol)
            ?? $this->reflectionType($method->getReturnType(), $symbol);
        $params = $this->reflectionParams($method, $symbol);
        // "@sharp-reified TEnum $enumClass": the compiler passes the PHP class of TEnum there
        // (Enum.Parse<Color>("Red")); C# code does not see the parameter.
        $reified = [];
        if (preg_match_all('/@sharp-reified\s+(\w+)\s+\$(\w+)/', $doc, $rm, PREG_SET_ORDER) > 0) {
            foreach ($rm as [, $typeParam, $paramName]) {
                $reified[$typeParam] = $paramName;
            }
            $params = array_values(array_filter($params, static fn(ParameterSymbol $p): bool => !in_array($p->name, $reified, true)));
        }
        $name = $this->isRuntime($symbol) ? self::csharpMethod($method, $doc) : $method->getName();
        // "@sharp-implicit": a conversion operator, BigInteger x = 5;
        $name = match (true) {
            $this->isRuntime($symbol) && str_contains($doc, '@sharp-implicit') => 'op_Implicit',
            $this->isRuntime($symbol) && str_contains($doc, '@sharp-explicit') => 'op_Explicit',
            default => $name,
        };
        if (isset($symbol->members[$name]) && in_array($name, ['op_Implicit', 'op_Explicit'], true)) {
            $name .= '#' . $method->getName();
        }
        $member = new MemberSymbol('method', $name, $method->isStatic(), $type, $symbol, $params, $this->methodTemplates, $method->isPublic() ? 'public' : 'protected');
        $member->phpName = $method->getName();
        // The indexer of IReadOnlyDictionary<K, V>, ILookup<K, T>, an immutable collection: nothing to assign.
        $member->isGetOnly = $this->isRuntime($symbol) && $method->getName() === 'offsetSet'
            && ($method->class === \ArrayAccess::class || (string) $method->getReturnType() === 'never');
        $member->isAbstract = $method->isAbstract() && !$class->isInterface() && $this->isRuntime($symbol);
        $member->isExtension = $this->isRuntime($symbol) && str_contains($doc, '@sharp-extension');
        $member->isLinq = basename((string) $method->getFileName()) === 'EnumerableMethods.php';
        // "@sharp-default T $value": the compiler passes default(T) there when the call leaves it out; "@sharp-type T
        // $type" the type spec of T ("int"); "@sharp-ordinal T $comparer" a comparer, when T is char.
        foreach (['default' => 'defaultOf', 'type' => 'typeSpecOf', 'ordinal' => 'ordinalOf'] as $tag => $field) {
            if (preg_match("/@sharp-$tag\s+(\w+)\s+\\$(\w+)/", $doc, $dm) === 1) {
                $member->$field = [$dm[1], $dm[2]];
            }
        }
        $member->rawArray = $this->isRuntime($symbol) && $method->getReturnType() instanceof \ReflectionNamedType && $method->getReturnType()->getName() === 'array';
        $member->doc = $doc !== '' ? $doc : null;
        $member->reified = $reified;
        if ($method->getFileName() !== false) {
            $member->location = [$method->getFileName(), (int) $method->getStartLine(), 1];
        }
        if ($method->isStatic() && preg_match('/@sharp-operator\s+(\S+)/', $doc, $m) === 1) {
            $member->operator = $m[1];
        }
        // The C# overloads that one PHP method answers, or (with "@sharp-name") several.
        $overloads = [];
        $original = $member;
        // "@sharp-dynamic formatDynamic": a call with a dynamic argument calls that PHP method of the same parameters,
        // which does what .NET's run-time binding does with the value (an object[] is the params array).
        if (preg_match('/@sharp-dynamic\s+(\w+)/', $doc, $dm) === 1) {
            $original = clone $member;
            $original->phpName = $dm[1];
        }
        foreach ($this->isRuntime($symbol) ? $this->docOverloads($method, $symbol) : [] as [$overloadParams, $overloadType]) {
            $overload = clone $member;
            $overload->dynamic = $original;
            $overload->params = $overloadParams;
            $overload->type = $overloadType ?? $member->type;
            // Only the type parameters it uses: C# infers each of an overload's.
            $used = implode(', ', array_map(static fn(ParameterSymbol $p): string => $p->type->describe(), $overloadParams)) . ' ' . $overload->type->describe();
            $overload->typeParams = array_values(array_filter($this->methodTemplates, static fn(string $t): bool => preg_match('/\b' . $t . '\b/', $used) === 1));
            $overloads[] = $overload;
        }
        if ($overloads !== []) {
            $member = array_shift($overloads);
            $member->overloads = $overloads;
        }
        $this->methodTemplates = [];

        return [$name, $member];
    }

    /**
     * A static method tagged "@sharp-property" (getTickCount) is the static property TickCount, as for project
     * classes: PHP has no static property hooks.
     */
    private function addStaticAccessorProperties(TypeSymbol $symbol): void
    {
        // A static method tagged "@sharp-property" (getTickCount) is the static property TickCount, as for project
        // classes: PHP has no static property hooks.
        foreach ($symbol->members as $member) {
            if ($member->kind === 'method' && $member->isStatic && str_starts_with($member->name, 'get_') && strlen($member->name) > 4
                && array_filter($member->params, static fn(ParameterSymbol $p): bool => !$p->optional) === []) {
                $name = substr($member->name, 4);
                if (!isset($symbol->members[$name])) {
                    $property = new MemberSymbol('property', $name, true, $member->type, $symbol);
                    $property->isStaticAccessor = true;
                    $property->setter = isset($symbol->members['set_' . $name]) ? 'public' : null;
                    // Console.Out has no setter (Console.SetOut(writer) is a method): SP0200, as C#'s.
                    $property->isGetOnly = $this->isRuntime($symbol) && $property->setter === null;
                    $property->location = $member->location;
                    $symbol->members[$name] = $property;
                }
            }
        }
    }

    /**
     * Members a PHP class has through __call / __callStatic / __get, as its docblock declares them:
     * "@method static Builder where(string $column, mixed $value = null)" on Laravel's facades and
     * models, "@property string $name". Real members win over documented ones.
     *
     * @param \ReflectionClass<object> $class
     */
    private function addMagicMembers(TypeSymbol $symbol, string $doc, \ReflectionClass $class): void
    {
        if ($doc === '') {
            return;
        }
        $location = $class->getFileName() !== false ? [$class->getFileName(), (int) $class->getStartLine(), 1] : null;
        $pattern = '/@method\s+(?<static>static\s+)?(?:(?<type>' . self::TYPE_DOC . ')\s+)?(?<name>\w+)\s*\((?<params>[^)]*)\)/';
        if (preg_match_all($pattern, $doc, $methods, PREG_SET_ORDER) > 0) {
            foreach ($methods as $m) {
                if (isset($symbol->members[$m['name']]) || isset($symbol->members[$m['name'] . '()'])) {
                    continue;
                }
                $type = ($m['type'] ?? '') !== '' ? $this->docType($m['type'], $symbol) : Type::mixed();
                $member = new MemberSymbol('method', $m['name'], ($m['static'] ?? '') !== '', $type, $symbol, $this->docParams($m['params'], $symbol));
                $member->location = $location;
                $symbol->members[$m['name']] = $member;
            }
        }
        if (preg_match_all('/@property(?:-read|-write)?\s+(?<type>' . self::TYPE_DOC . ')\s+\$(?<name>\w+)/', $doc, $properties, PREG_SET_ORDER) > 0) {
            foreach ($properties as $p) {
                if (!isset($symbol->members[$p['name']])) {
                    $member = new MemberSymbol('property', $p['name'], false, $this->docType($p['type'], $symbol), $symbol);
                    $member->location = $location;
                    $symbol->members[$p['name']] = $member;
                }
            }
        }
    }

    /**
     * Parameters of a documented method: "string $uri, array|callable|null $action = null, mixed ...$args".
     *
     * @return list<ParameterSymbol>
     */
    private function docParams(string $list, TypeSymbol $self): array
    {
        $params = [];
        foreach (self::splitTopLevel($list, ',') as $part) {
            if (preg_match('/^(?<out>(?:out|ref)\s+)?(?:(?<type>' . self::CLOSURE_DOC . '|' . self::TYPE_DOC . ')\s+)?(?<ref>&)?(?<variadic>\.\.\.)?\$(?<name>\w+)(?<default>\s*=.*)?$/s', trim($part), $m) !== 1) {
                continue;
            }
            $type = ($m['type'] ?? '') !== '' ? $this->docType($m['type'], $self) : Type::mixed();
            $modifier = ($m['out'] ?? '') !== '' ? trim($m['out']) : (($m['ref'] ?? '') !== '' ? 'ref' : (($m['variadic'] ?? '') !== '' ? 'params' : null));
            // "list<object|null>|null ...$arg" is the array itself (C#'s params object?[]? arg); "object ...$arg" its elements.
            if ($modifier === 'params' && !($type->kind === 'array' && preg_match('/^\??list</', trim($m['type'] ?? '')) === 1)) {
                $type = Type::array($type);
            } elseif ($modifier === 'ref' && ($m['out'] ?? '') === '') {
                $type = Type::mixed();
            }
            $params[] = new ParameterSymbol($m['name'], $type, $modifier, ($m['default'] ?? '') !== '' || $modifier === 'params');
        }

        return $params;
    }

    /**
     * "@sharp-not-null collection dictionary": the C# parameters (of the method or of its overloads) that .NET's method
     * throws ArgumentNullException for, see ParameterSymbol::$notNull.
     *
     * @return list<string>
     */
    private static function notNullNames(\ReflectionFunctionAbstract $method): array
    {
        return preg_match('/@sharp-not-null\s+([\w ]+)/', (string) $method->getDocComment(), $m) === 1 ? preg_split('/\s+/', trim($m[1])) ?: [] : [];
    }

    /**
     * "@sharp-null-array $name": the method takes a null C# array for the parameter as null and does with it what .NET's
     * method does (text.Split((char[])null) splits at white space); see ParameterSymbol::$rawArray.
     */
    private static function takesNullArray(\ReflectionFunctionAbstract $method, string $name): bool
    {
        return preg_match('/@sharp-null-array\s+\$' . $name . '\b/', (string) $method->getDocComment()) === 1;
    }

    /**
     * "@sharp-null-params [string[]] value", "@sharp-null-params IEnumerable values" (a sequence passed alone),
     * "@sharp-null-params [null, null]": see ParameterSymbol::$ifNullArray.
     *
     * @return list<array{0: ?string, 1: string}>
     */
    private static function nullParamsRules(\ReflectionFunctionAbstract $method): array
    {
        preg_match_all('/@sharp-null-params\s+(?:(\S+\[\]|IEnumerable)\s+)?(\w+|\[[^\]\r\n]*\])/', (string) $method->getDocComment(), $rules, PREG_SET_ORDER);

        return array_map(static fn(array $rule): array => [$rule[1] !== '' ? $rule[1] : null, $rule[2]], $rules);
    }

    /**
     * The overloads that a docblock declares, parameters and result: "@sharp-overload fn(int $index, T $item): bool". The
     * parameters stand for those of the PHP method in the same order.
     *
     * @return list<array{0: list<ParameterSymbol>, 1: ?Type}>
     */
    private function docOverloads(\ReflectionFunctionAbstract $method, TypeSymbol $self): array
    {
        if (preg_match_all('/@sharp-overload\s+fn\((?<params>(?:[^()\r\n]|\((?&params)\))*)\)(?:\s*:\s*(?<type>[^\r\n*]+))?/', (string) $method->getDocComment(), $m, PREG_SET_ORDER) < 1) {
            return [];
        }
        $names = array_map(static fn(\ReflectionParameter $p): string => $p->getName(), $method->getParameters());
        $arrays = array_map(static fn(\ReflectionParameter $p): bool|string => !$p->isVariadic() && preg_match('/\barray\b/', (string) $p->getType()) === 1 ? (self::takesNullArray($method, $p->getName()) ? 'null' : true) : false, $method->getParameters());
        $overloads = [];
        // The parameters after the PHP method's last, a variadic one, stand for it too (Console.WriteLine(format,
        // arg0, arg1) of writeLine($value, ...$args)).
        $variadic = $method->getNumberOfParameters() > 0 && $method->getParameters()[$method->getNumberOfParameters() - 1]->isVariadic();
        foreach ($m as $match) {
            $params = [];
            foreach ($this->docParams($match['params'], $self) as $i => $param) {
                if ($variadic && $i >= count($names)) {
                    $i = count($names) - 1;
                }
                // A parameter in place of the PHP method's variadic one is a composite format argument there.
                $inVariadic = $variadic && $i === count($names) - 1;
                $formatArgument = $inVariadic && $param->modifier !== 'params';
                // "@sharp-typed-numbers $value" of the PHP parameter in its place, for an object (Console.WriteLine(format,
                // object? arg0)): a number keeps its C# type there, which a typed parameter (float value) has itself.
                $typed = isset($names[$i]) && ($param->modifier === 'params' ? $param->type->element() : $param->type)->isUnknown() && preg_match('/@sharp-typed-numbers\s+\$' . $names[$i] . '\b(?:\s+(elements|boxed))?/', (string) $method->getDocComment(), $tn) === 1 ? (($tn[1] ?? '') === 'elements' ? 'elements' : ($formatArgument || ($tn[1] ?? '') === 'boxed' ? 'format' : 'value')) : null;
                $params[] = new ParameterSymbol($param->name, $param->type, $param->modifier, $param->optional, typedNumbers: $typed, rawArray: $arrays[$i] ?? false, phpName: $names[$i] ?? null, phpVariadic: $inVariadic);
                if ($param->modifier === 'params') {
                    end($params)->ifNullArray = self::nullParamsRules($method);
                }
                end($params)->notNull = in_array($param->name, self::notNullNames($method), true);
            }
            $type = trim($match['type'] ?? '');
            $overloads[] = [$params, $type !== '' ? $this->docType($type, $self) : null];
        }

        return $overloads;
    }

    /** @return list<ParameterSymbol> */
    private function reflectionParams(\ReflectionFunctionAbstract $method, TypeSymbol $symbol): array
    {
        // "@param T $item" refines untyped (mixed) parameters of generic runtime classes; for an out
        // parameter, "@param-out T $value" is the type of what the method stores (out var x).
        $docTypes = ['param' => [], 'param-out' => []];
        $sharpTyped = [];
        // "@param \Closure(HttpRequest): mixed $handler" types the parameters of a lambda passed to $handler.
        // "@sharp-param T $x" / "@sharp-param-out T $x" state the C# type where PHPStan needs a PHP one.
        if (preg_match_all('/@(?<sharp>sharp-)?(param|param-out)\s+(?<spec>' . self::CLOSURE_DOC . '|' . self::TYPE_DOC . ')\s+&?(?:\.\.\.)?\$(?<name>\w+)/', (string) $method->getDocComment(), $m, PREG_SET_ORDER)) {
            foreach ([false, true] as $sharp) {
                foreach ($m as $match) {
                    if (($match['sharp'] !== '') === $sharp) {
                        $docTypes[$match[2]][$match['name']] = $match['spec'];
                        $sharpTyped[$match['name']] = $sharp;
                    }
                }
            }
        }
        $params = [];
        foreach ($method->getParameters() as $parameter) {
            $type = $this->reflectionType($parameter->getType(), $symbol);
            $name = $parameter->getName();
            $spec = $parameter->isPassedByReference()
                ? $docTypes['param-out'][$name] ?? $docTypes['param'][$name] ?? null
                : $docTypes['param'][$name] ?? null;
            $untypedClosure = $type->kind === 'closure' && $type->args === [];
            // "@param iterable<TSource> $source": the element type, which binds TSource from the receiver.
            $untypedSequence = $type->kind === 'iterable' && $type->element()->isUnknown();
            $untypedArray = $type->isClass() && $type->class === Type::ARRAY_CLASS;
            // "@param IAsyncEnumerable<TSource> $source" of a parameter of a generic interface.
            $untypedGeneric = $type->isClass() && $type->args === [] && str_contains((string) $spec, '<') && (class_exists((string) $type->class) || interface_exists((string) $type->class)) && preg_match('/@template/', (string) (new \ReflectionClass((string) $type->class))->getDocComment()) === 1;
            // "@sharp-param long $value": which of C#'s numbers a PHP int or float is.
            $sized = ($sharpTyped[$name] ?? false) && ($type->isInt() || $type->isFloat() || ($type->isString() && $spec === 'char')) && !$parameter->isPassedByReference();
            if ($spec !== null && ($sized || $type->isUnknown() || $untypedClosure || $untypedSequence || $untypedArray || $untypedGeneric || $parameter->isPassedByReference())) {
                $type = $this->docType($spec, $symbol);
                // "@param-out T|null $value": null when there is none, .NET's [MaybeNullWhen(false)] out T value.
                if ($parameter->isPassedByReference() && $type->kind === 'typeparam' && $type->nullable && $this->isRuntime($symbol)) {
                    $type = $type->withNullable(false);
                }
            }
            $params[] = new ParameterSymbol(
                $parameter->getName(),
                $type,
                $this->csharpModifier($parameter, isset($docTypes['param-out'][$name])),
                $parameter->isOptional(),
                $this->isNumericUnion($parameter->getType()) || preg_match('/@sharp-char-as-int\s+\$' . $name . '\b/', (string) $method->getDocComment()) === 1,
                // "@sharp-caller-argument-expression $paramName argument": the text of the argument passed for $argument.
                preg_match('/@sharp-caller-argument-expression\s+\$' . $name . '\s+(\w+)/', (string) $method->getDocComment(), $cae) === 1 ? ['ArgumentExpression', $cae[1]] : null,
                // "@sharp-typed-numbers $name [elements]": see ParameterSymbol::$typedNumbers.
                preg_match('/@sharp-typed-numbers\s+\$' . $name . '\b(?:\s+(elements|boxed))?/', (string) $method->getDocComment(), $tn) === 1 ? match ($tn[1] ?? '') {
                    'elements' => 'elements',
                    'boxed' => 'format',
                    default => 'value',
                } : null,
                $this->isRuntime($symbol) && !$parameter->isVariadic() && preg_match('/\barray\b/', (string) $parameter->getType()) === 1 ? (self::takesNullArray($method, $name) ? 'null' : true) : false,
            );
            if ($parameter->isVariadic()) {
                end($params)->ifNullArray = self::nullParamsRules($method);
            }
            end($params)->notNull = in_array($name, self::notNullNames($method), true);
            if ($parameter->isDefaultValueAvailable()) {
                end($params)->defaultText = self::defaultText($parameter);
            }
        }

        return $params;
    }

    /**
     * The C# modifier of a parameter of PHP code: a parameter by reference is C#'s out when it has an
     * "@param-out" (TryParse, TryGetValue), else ref (Interlocked.Increment, Array.Resize), but an array
     * passed by reference only so that it changes in place (Array.Sort, PHP's arrays being values) is
     * passed by value in C#.
     */
    private function csharpModifier(\ReflectionParameter $parameter, bool $paramOut): ?string
    {
        if ($parameter->isPassedByReference()) {
            $type = $parameter->getType();
            $phpArray = $type instanceof \ReflectionNamedType && in_array($type->getName(), ['array', 'self', Type::ARRAY_CLASS], true);

            return $phpArray ? ($paramOut ? 'ref' : null) : ($paramOut ? 'out' : 'ref');
        }

        return $parameter->isVariadic() ? 'params' : null;
    }

    private function isNumericUnion(?ReflectionType $type): bool
    {
        if (!$type instanceof ReflectionUnionType) {
            return false;
        }
        $names = array_map(static fn(ReflectionType $t): string => $t instanceof ReflectionNamedType ? $t->getName() : '', $type->getTypes());

        return array_diff($names, ['int', 'float', 'null']) === [];
    }

    private function valueType(mixed $value): Type
    {
        return match (true) {
            is_int($value) => Type::integral(Type::UNSIZED),
            is_float($value) => Type::floating(Type::UNSIZED),
            is_string($value) => Type::string(),
            is_bool($value) => Type::bool(),
            is_array($value) => Type::array(),
            is_object($value) => Type::class($value::class),
            default => Type::mixed(),
        };
    }

    /**
     * The compiler's type for a declared PHP type (of a parameter, property or return value): a named type as
     * namedType() maps it, nullable when it allows null; a union of one type and null as that type, nullable; any other
     * union, an intersection or no declared type is mixed.
     */
    private function reflectionType(?ReflectionType $type, TypeSymbol $self): Type
    {
        if ($type instanceof ReflectionNamedType) {
            $nullable = $type->allowsNull() && !in_array($type->getName(), ['mixed', 'null'], true);

            return $this->namedType($type->getName(), $self)->withNullable($nullable);
        }
        if ($type instanceof ReflectionUnionType) {
            $parts = array_values(array_filter(
                $type->getTypes(),
                static fn(ReflectionType $t): bool => !($t instanceof ReflectionNamedType && $t->getName() === 'null'),
            ));
            if (count($parts) === 1 && $parts[0] instanceof ReflectionNamedType) {
                return $this->namedType($parts[0]->getName(), $self)->withNullable();
            }
        }

        return Type::mixed();
    }

    /**
     * A PHP or docblock type name as the compiler's type: PHP's int and float are unsized (they convert to every C#
     * integral or floating type), the C# names (byte, ulong, char, double, decimal ...) are those types, array is a C#
     * array in the runtime library and a PHP array elsewhere, object and mixed are C#'s object in the runtime library
     * (as .NET types those members: ArrayList's elements, PropertyInfo.GetValue()) and dynamic in PHP code, callable
     * and Closure untyped delegates, self and static the class itself; any other name is a class.
     */
    private function namedType(string $name, TypeSymbol $self): Type
    {
        return match (strtolower($name)) {
            // PHP's int does not say byte or long: it converts to and from every C# integral type.
            'int' => Type::integral(Type::UNSIZED),
            // C#'s integral types in docblocks of the runtime library (@sharp-return byte).
            'byte', 'sbyte', 'short', 'ushort', 'uint', 'long', 'ulong' => Type::integral(strtolower($name)),
            'int32' => Type::int(),
            // PHP's float is double, float and decimal alike (Math.Round(x) for each), as int is every integer.
            'float' => Type::floating(Type::UNSIZED),
            'double' => Type::float(),
            'decimal' => Type::decimal(),
            'single' => Type::floating('float'),
            'string' => Type::string(),
            'char' => Type::char(),
            'bool', 'true', 'false' => Type::bool(),
            'array' => $this->isRuntime($self) ? Type::array() : Type::phpArray(),
            'iterable' => Type::iterable(),
            'void', 'never' => Type::void(),
            'null' => Type::null(),
            'mixed', 'object' => $this->isRuntime($self) ? Type::object() : Type::mixed(),
            'callable', 'closure' => Type::closure(),
            'self', 'static' => $this->selfType($self),
            default => Type::class($name),
        };
    }

    private function selfType(TypeSymbol $self): Type
    {
        // In the docblocks of an integral type's class, self is that type: Int64's "@sharp-return self" is a long.
        if (isset(self::INTEGRAL_CLASSES[$self->fqn])) {
            return Type::integral(self::INTEGRAL_CLASSES[$self->fqn]);
        }

        return Type::class($self->fqn, array_values($self->typeParamTypes));
    }

    private function docTag(string $doc, string $tag, TypeSymbol $self): ?Type
    {
        if ($doc === '' || !preg_match('/@' . $tag . '\s+(?<spec>' . self::CLOSURE_DOC . '|' . self::TYPE_DOC . ')/', $doc, $m)) {
            return null;
        }

        return $this->docType($m['spec'], $self);
    }

    /**
     * Parses a docblock type (PHPStan syntax): null in a union or a leading "?" makes it nullable, any other union is
     * mixed; T[], array<K, V> and list<T> are arrays, iterable<T> and Generator<T> sequences, Closure(int): bool a
     * delegate, Name<A, B> a generic class, refined scalars (positive-int, non-empty-string) their scalar, a template
     * name a type parameter. Class names resolve through the file's use statements and namespace.
     */
    private function docType(string $spec, TypeSymbol $self): Type
    {
        $spec = trim($spec);
        $parts = self::splitTopLevel($spec, '|');
        $nullable = false;
        $parts = array_values(array_filter($parts, static function (string $p) use (&$nullable): bool {
            if (strtolower(trim($p)) === 'null') {
                $nullable = true;

                return false;
            }

            return true;
        }));
        if (count($parts) !== 1) {
            return Type::mixed();
        }
        $s = trim($parts[0]);
        if (str_starts_with($s, '?')) {
            $nullable = true;
            $s = substr($s, 1);
        }
        // "@sharp-param IEnumerable $source": System.Collections' non-generic IEnumerable (ICollection, IList).
        if (in_array($s, ['IEnumerable', 'ICollection', 'IList', 'IDictionary'], true)) {
            return Type::nonGeneric($s)->withNullable($nullable);
        }

        if (str_ends_with($s, '[]')) {
            $element = $this->docType(substr($s, 0, -2), $self);

            return ($this->isRuntime($self) ? Type::array($element) : Type::phpArray($element))->withNullable($nullable);
        }

        // A tuple: object{Offset: int, Length: int}.
        if (preg_match('/^object\{(.*)\}$/s', $s, $m) === 1) {
            $elements = $names = [];
            foreach (self::splitTopLevel($m[1], ',') as $element) {
                [$name, $of] = array_map(trim(...), [...explode(':', $element, 2), 'mixed']);
                $names[] = $name;
                $elements[] = $this->docType($of, $self);
            }

            return Type::tuple($elements, $names)->withNullable($nullable);
        }

        // PHPStan's refined scalars: int<0, max>, positive-int, non-empty-string, class-string<T>, array-key.
        $base = strtolower((string) preg_replace('/\s*<.*$/s', '', $s));
        $scalar = match (true) {
            $base === 'int' && str_contains($s, '<'), str_ends_with($base, '-int'), $base === 'int-mask', $base === 'int-mask-of' => Type::integral(Type::UNSIZED),
            str_ends_with($base, '-string') => Type::string(),
            $base === 'array-key', $base === 'scalar', $base === 'mixed' && str_contains($s, '<') => Type::mixed(),
            str_ends_with($base, '-float') => Type::floating(Type::UNSIZED),
            default => null,
        };
        if ($scalar !== null) {
            return $scalar->withNullable($nullable && !$scalar->isUnknown());
        }

        if (preg_match('/^\\\\?(?:closure|callable)\s*\((.*)\)\s*:\s*(.+)$/is', $s, $m)) {
            $params = trim($m[1]) === '' ? [] : array_map(fn(string $p): Type => $this->docType($p, $self), self::splitTopLevel($m[1], ','));

            return Type::closure([...$params, $this->docType($m[2], $self)])->withNullable($nullable);
        }

        if (preg_match('/^([\\\\\w.]+)\s*<(.*)>$/s', $s, $m)) {
            $args = array_map(fn(string $a): Type => $this->docType($a, $self), self::splitTopLevel($m[2], ','));
            $base = strtolower(ltrim($m[1], '\\'));
            $last = $args[array_key_last($args)] ?? Type::mixed();
            $type = match ($base) {
                'array', 'list', 'non-empty-list', 'non-empty-array' => $this->isRuntime($self) ? Type::array($last) : Type::phpArray($last),
                'iterable', 'iterator', 'traversable', 'generator', 'iteratoraggregate' => Type::iterable($last),
                // C#'s own (@sharp-var ICollection<TKey>): no PHP interfaces.
                'icollection', 'ilist', 'ireadonlycollection', 'ireadonlylist' => Type::iterable($last, $m[1]),
                // self<T> (Span<T>.Slice): the class itself, with those type arguments.
                'self', 'static' => Type::class($self->fqn, $args),
                default => Type::class($this->docClass($m[1], $self), $args),
            };

            return $type->withNullable($nullable);
        }

        if (in_array($s, $self->typeParams, true) || in_array($s, $this->methodTemplates, true)) {
            return Type::typeParam($s)->withNullable($nullable);
        }
        if (isset($this->inheritedTypes[$self->fqn][$s])) {
            return $this->inheritedTypes[$self->fqn][$s]->withNullable($nullable || $this->inheritedTypes[$self->fqn][$s]->nullable);
        }
        if (in_array(strtolower($s), ['int', 'float', 'string', 'char', 'bool', 'array', 'iterable', 'void', 'mixed', 'callable', 'object', 'self', 'static', 'true', 'false', 'never', 'closure', '\\closure', 'byte', 'sbyte', 'short', 'ushort', 'uint', 'long', 'ulong'], true)
            || $s === '$this' || in_array($s, ['double', 'decimal', 'single', 'int32'], true)) {
            return $this->namedType(ltrim($s === '$this' ? 'static' : $s, '\\'), $self)->withNullable($nullable);
        }

        return Type::class($this->docClass($s, $self))->withNullable($nullable);
    }

    private function docClass(string $name, TypeSymbol $self): string
    {
        if ($name === 'ValueTask') {
            return Names::RUNTIME_NAMESPACE . '\\System\\Threading\\Tasks\\Task'; // a ValueTask is a Task
        }
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        // A C# name with dots (Reflection.PropertyInfo, System.Buffers.SearchValues): in the class's namespace or the
        // runtime library's.
        if (str_contains($name, '.') && !str_contains($name, '\\')) {
            $php = str_replace('.', '\\', $name);
            foreach ([Names::namespaceOf($self->fqn) . '\\' . $php, Names::RUNTIME_NAMESPACE . '\\' . $php, Names::RUNTIME_NAMESPACE . '\\System\\' . $php] as $candidate) {
                if (class_exists($candidate) || interface_exists($candidate) || enum_exists($candidate)) {
                    return $candidate;
                }
            }
            $name = $php;
        }
        $first = explode('\\', $name, 2);
        $imports = $this->importsOf($this->docFile);
        if (isset($imports[strtolower($first[0])])) {
            return $imports[strtolower($first[0])] . (isset($first[1]) ? '\\' . $first[1] : '');
        }
        $candidate = Names::namespaceOf($self->fqn) . '\\' . $name;
        if (class_exists($candidate) || interface_exists($candidate)) {
            return $candidate;
        }

        return $name;
    }

    /** @return array<string, string> lowercase alias => FQN */
    private function importsOf(?string $file): array
    {
        if ($file === null) {
            return [];
        }
        if (!isset($this->fileImports[$file])) {
            $imports = [];
            $code = @file_get_contents($file);
            if ($code !== false && preg_match_all('/^use\s+([\w\\\\]+)(?:\s+as\s+(\w+))?\s*;/m', $code, $m, PREG_SET_ORDER)) {
                foreach ($m as $use) {
                    $alias = $use[2] ?? '';
                    $alias = $alias !== '' ? $alias : substr($use[1], (int) strrpos('\\' . $use[1], '\\'));
                    $imports[strtolower($alias)] = ltrim($use[1], '\\');
                }
            }
            $this->fileImports[$file] = $imports;
        }

        return $this->fileImports[$file];
    }

    /** @return list<string> */
    private static function splitTopLevel(string $text, string $separator): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $c = $text[$i];
            if ($c === '<' || $c === '(' || $c === '{') {
                $depth++;
            } elseif ($c === '>' || $c === ')' || $c === '}') {
                $depth--;
            }
            if ($c === $separator && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $c;
        }
        $parts[] = trim($current);

        return $parts;
    }
}
