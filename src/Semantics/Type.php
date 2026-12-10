<?php

declare(strict_types=1);

namespace SharpPhp\Semantics;

/**
 * Static type of an expression as far as the compiler can tell.
 *
 * kinds: int float string char bool mixed void null array iterable closure class typeparam
 *  - char:      a C# char; at runtime it is a one-character string, but it converts to int like in C#
 *  - class:     $class is the PHP FQN, $args are generic arguments
 *  - array:     $args[0] is the element type
 *  - iterable:  $args[0] is the element type
 *  - closure:   $args are parameter types followed by the return type (Func<int, string>)
 *  - typeparam: $param is the name, $class is the constraint (if any)
 */
final class Type
{
    /** Constraints that numbers and strings satisfy too, so they cannot become PHP type declarations. */
    public const SCALAR_INTERFACES = [
        'SharpPhp\\Runtime\\System\\IComparable',
        'SharpPhp\\Runtime\\System\\IEquatable',
    ];

    /** Interfaces that strings or numbers implement in .NET: a PHP declaration of one of them is mixed. */
    private const PRIMITIVE_INTERFACES = [
        ...self::SCALAR_INTERFACES,
        'SharpPhp\\Runtime\\System\\ICloneable',
        'SharpPhp\\Runtime\\System\\IFormattable',
    ];

    /** Marks the array type of PHP code (see phpArray()). */
    public const PHP_ARRAY = 'php';

    /** Start of an anonymous type's name ("<anonymous type: int Id>"); see SymbolTable::anonymousType(). */
    public const ANONYMOUS_PREFIX = '<anonymous type';

    /** The runtime class of every anonymous object. */
    public const ANONYMOUS_CLASS = Names::RUNTIME_NAMESPACE . '\\AnonymousObject';

    /** @var array<string, self> shared instances of the simple types */
    private static array $cache = [];

    /**
     * @param list<Type> $args
     */
    public function __construct(
        public readonly string $kind,
        public readonly ?string $class = null,
        public readonly array $args = [],
        public readonly bool $nullable = false,
        public readonly ?string $param = null,
        /** A type parameter constrained to value types (where T : struct): its T? is Nullable<T>. */
        public readonly bool $valueParam = false,
    ) {}

    /** @var (\Closure(Type): bool)|null whether a class type is a value type (a struct, an enum): see substitute() */
    private static ?\Closure $valueTypes = null;

    /**
     * How substitute() tells a struct or an enum of the program or the runtime library from a class (SymbolTable).
     *
     * @param \Closure(Type): bool $isValueType
     */
    public static function valueTypesBy(\Closure $isValueType): void
    {
        self::$valueTypes = $isValueType;
    }

    /** @var (\Closure(string): ?array{string, int})|null the name of a class in messages and its type parameters of outer types */
    private static ?\Closure $displayNames = null;

    /**
     * How display() names a class: TypeSymbol::displayName() without type parameters, and how many of its type
     * parameters are those of the types it is nested in (SymbolTable).
     *
     * @param \Closure(string): ?array{string, int} $displayName
     */
    public static function displayNamesBy(\Closure $displayName): void
    {
        self::$displayNames = $displayName;
    }

    public static function int(): self
    {
        return self::$cache['int'] ??= new self('int');
    }

    /**
     * An integer of unknown size: an int of PHP code or of the runtime library (whose signatures do not
     * say byte or long). It converts to and from every integral type.
     */
    public const UNSIZED = '*';

    /** C#'s integral types and their ranges (ulong is limited to PHP's int). */
    public const INTEGRAL_RANGES = [
        'sbyte' => [-128, 127],
        'byte' => [0, 255],
        'short' => [-32768, 32767],
        'ushort' => [0, 65535],
        'int' => [-2147483648, 2147483647],
        'uint' => [0, 4294967295],
        'long' => [PHP_INT_MIN, PHP_INT_MAX],
        'ulong' => [0, PHP_INT_MAX],
    ];

    /** byte, short, long, ... (all PHP ints at run time); "int" is Type::int(). */
    public static function integral(string $name): self
    {
        return $name === 'int' ? self::int() : (self::$cache["int:$name"] ??= new self('int', null, [], false, $name));
    }

    /** byte, short, int, long, ... of an integral type; "*" for one of unknown size (see UNSIZED). */
    public function integralName(): string
    {
        return $this->kind === 'int' ? ($this->param ?? 'int') : 'int';
    }

    /** double. */
    public static function float(): self
    {
        return self::$cache['float'] ??= new self('float');
    }

    /**
     * double, float or decimal (all PHP floats), or Type::UNSIZED: a float of PHP code or the runtime
     * library, which converts to and from all three (Math.Round takes and gives any of them).
     */
    public const string DECIMAL_CLASS = Names::RUNTIME_NAMESPACE . '\\System\\Decimal';

    /** C#'s decimal: System.Decimal, an exact number that is an object of the runtime library. */
    public static function decimal(): self
    {
        return self::class(self::DECIMAL_CLASS);
    }

    public function isDecimal(): bool
    {
        return $this->kind === 'class' && $this->class === self::DECIMAL_CLASS;
    }

    public static function floating(string $name): self
    {
        if ($name === 'decimal') {
            return self::decimal();
        }
        return $name === 'double' ? self::float() : (self::$cache["float:$name"] ??= new self('float', null, [], false, $name));
    }

    /** "double", "float", "decimal" or Type::UNSIZED, for a float type. */
    public function floatingName(): string
    {
        return $this->kind === 'float' ? ($this->param ?? 'double') : 'double';
    }

    public static function string(): self
    {
        return self::$cache['string'] ??= new self('string');
    }

    public static function char(): self
    {
        return self::$cache['char'] ??= new self('char');
    }

    public static function bool(): self
    {
        return self::$cache['bool'] ??= new self('bool');
    }

    public static function mixed(): self
    {
        return self::$cache['mixed'] ??= new self('mixed');
    }

    /**
     * C#'s object: any value, as mixed (the same PHP code), but with object's members only (ToString, Equals,
     * GetHashCode, GetType), no operators but == and != with a reference type and + with a string, and an explicit
     * conversion to any other type. dynamic, and values whose type the compiler does not know, are mixed().
     */
    public static function object(): self
    {
        return self::$cache['object'] ??= new self('mixed', null, [], false, 'object');
    }

    /** Whether the type is C#'s object (object?, System.Object), not dynamic. */
    public function isObject(): bool
    {
        return $this->kind === 'mixed' && $this->param === 'object';
    }

    public static function void(): self
    {
        return self::$cache['void'] ??= new self('void');
    }

    public static function null(): self
    {
        return self::$cache['null'] ??= new self('null');
    }

    public static function array(?Type $element = null): self
    {
        return new self('array', null, [$element ?? self::mixed()]);
    }

    /**
     * PHP's own array type, from the signatures of PHP code (functions, Composer packages): a list or a
     * key => value map. SharpPHP converts List, Dictionary and HashSet to and from it at the boundary.
     */
    public static function phpArray(?Type $element = null): self
    {
        return new self('array', null, [$element ?? self::mixed()], false, self::PHP_ARRAY);
    }

    public function isPhpArray(): bool
    {
        return $this->kind === 'array' && $this->param === self::PHP_ARRAY;
    }

    /** The class of C#'s arrays (int[], int[,]). */
    public const string ARRAY_CLASS = Names::RUNTIME_NAMESPACE . '\\System\\Array_';

    /** System.Enum, the base class of the enums: its values are enum values, PHP enums or classes (EnumValue). */
    public const string ENUM_CLASS = Names::RUNTIME_NAMESPACE . '\\System\\Enum_';

    public const string TUPLE_CLASS = Names::RUNTIME_NAMESPACE . '\\System\\ValueTuple';

    public const string ASYNC_SEQUENCE_CLASS = Names::RUNTIME_NAMESPACE . '\\System\\Collections\\Generic\\IAsyncEnumerable';

    public const string ENUMERATOR_CLASS = Names::RUNTIME_NAMESPACE . '\\System\\Collections\\Generic\\IEnumerator';

    /** System.Collections.IEnumerator, which IEnumerator<T> extends: its Current is an object. */
    public const string NONGENERIC_ENUMERATOR_CLASS = Names::RUNTIME_NAMESPACE . '\\System\\Collections\\IEnumerator';

    /**
     * (int x, string): the types of a tuple's elements, and their names.
     *
     * @param list<Type> $elements
     * @param list<?string> $names
     */
    public static function tuple(array $elements, array $names = []): self
    {
        return new self('class', self::TUPLE_CLASS, $elements, false, array_filter($names) === [] ? null : implode(',', array_map(strval(...), $names)));
    }

    public function isTuple(): bool
    {
        return $this->kind === 'class' && $this->class === self::TUPLE_CLASS;
    }

    /** IAsyncEnumerable<T> */
    public function isAsyncSequence(): bool
    {
        return $this->kind === 'class' && $this->class === self::ASYNC_SEQUENCE_CLASS;
    }

    /** @return list<?string> the names of a tuple's elements */
    public function tupleNames(): array
    {
        if ($this->param === null) {
            return array_fill(0, count($this->args), null);
        }

        return array_map(static fn(string $n): ?string => $n === '' ? null : $n, explode(',', $this->param));
    }

    /** Where the element called $name (x, or Item2) of a tuple is. */
    public function tupleIndex(string $name): ?int
    {
        $index = array_search($name, $this->tupleNames(), true);
        if ($index !== false) {
            return $index;
        }

        return preg_match('/^Item([1-9]\d*)$/', $name, $m) === 1 && (int) $m[1] <= count($this->args) ? (int) $m[1] - 1 : null;
    }

    /** int[,]: an array of several dimensions. */
    public static function multiArray(self $element, int $rank): self
    {
        return $rank === 1 ? self::array($element) : new self('array', null, [$element], false, 'rank:' . $rank);
    }

    /** The number of dimensions of an array type. */
    public function rank(): int
    {
        return $this->param !== null && str_starts_with($this->param, 'rank:') ? (int) substr($this->param, 5) : 1;
    }

    /** A C# array (int[]), an object at run time; not the arrays of PHP code. */
    public function isArray(): bool
    {
        return $this->kind === 'array' && $this->param !== self::PHP_ARRAY;
    }

    /** The C# type of an array's elements as the runtime's arrays keep it ("int", "App\\Person", "int[]"); null when it is not known. */
    public function elementSpec(): ?string
    {
        $base = match ($this->kind) {
            'int' => $this->param === null || $this->param === self::UNSIZED ? 'int' : $this->param,
            'float' => $this->param === null || $this->param === self::UNSIZED ? 'double' : $this->param,
            'string', 'char', 'bool' => $this->kind,
            'class' => $this->isAnonymous() ? null : (string) $this->class,
            'array' => $this->isPhpArray() ? null : $this->runtimeSpec(),
            'closure' => 'Closure',
            default => null,
        };

        return $base !== null && $this->nullable && $this->isValueType() ? '?' . $base : $base;
    }

    /** The type as JsonReader reads it: "int", "?double", "App\\Person", "SharpPhp\\...\\List_<App\\Person>", "string[]", "!T". */
    public function jsonSpec(): string
    {
        $base = match ($this->kind) {
            'array' => $this->element()->jsonSpec() . '[]',
            'iterable' => 'sequence<' . $this->element()->jsonSpec() . '>',
            'class' => (string) $this->class . ($this->args !== [] ? '<' . implode(',', array_map(static fn(Type $t): string => $t->jsonSpec(), $this->args)) . '>' : ''),
            'typeparam' => '!' . $this->param,
            default => $this->withNullable(false)->elementSpec() ?? 'mixed',
        };

        return ($this->nullable ? '?' : '') . $base;
    }

    /**
     * C#'s collection interfaces, each with those it extends. All are the kind "iterable"; the
     * interface says which members a value of it has: Count (all but IEnumerable), an indexer (the
     * lists), Add, Remove, Clear (ICollection, IList), Insert, RemoveAt, IndexOf (IList).
     */
    public const COLLECTION_INTERFACES = [
        'IEnumerable' => ['IEnumerable'],
        'IReadOnlyCollection' => ['IReadOnlyCollection', 'IEnumerable'],
        'IReadOnlyList' => ['IReadOnlyList', 'IReadOnlyCollection', 'IEnumerable'],
        'ICollection' => ['ICollection', 'IEnumerable'],
        'IList' => ['IList', 'ICollection', 'IEnumerable'],
        // System.Collections' IDictionary only (IDictionary<TKey, TValue> is a class type).
        'IDictionary' => ['IDictionary', 'ICollection', 'IEnumerable'],
    ];

    /** IEnumerable<T>, or another collection interface (see COLLECTION_INTERFACES). */
    public static function iterable(?Type $element = null, string $interface = 'IEnumerable'): self
    {
        return new self('iterable', null, [$element ?? self::mixed()], false, $interface === 'IEnumerable' ? null : $interface);
    }

    /**
     * System.Collections' IEnumerable, ICollection or IList: a sequence of objects that is not IEnumerable<object>.
     * IEnumerable<T> extends IEnumerable; ICollection<T> and IList<T> do not extend ICollection and IList.
     */
    public static function nonGeneric(string $interface = 'IEnumerable'): self
    {
        return new self('iterable', null, [], false, $interface === 'IEnumerable' ? null : $interface);
    }

    /** Whether this is one of System.Collections' non-generic IEnumerable, ICollection and IList. */
    public function isNonGeneric(): bool
    {
        return $this->kind === 'iterable' && $this->args === [];
    }

    /** "IEnumerable", "IList", ... for a sequence type. */
    public function collectionInterface(): string
    {
        return $this->kind === 'iterable' ? ($this->param ?? 'IEnumerable') : 'IEnumerable';
    }

    /** Whether a value of this sequence type is (or derives from) the collection interface $interface. */
    public function isCollection(string $interface): bool
    {
        return $this->kind === 'iterable' && in_array($interface, self::COLLECTION_INTERFACES[$this->collectionInterface()] ?? ['IEnumerable'], true);
    }

    /**
     * A delegate type: the parameter types, then the return type. $shape, for a declared delegate (delegate int
     * D(int first, int second = 5)) and for the natural type of a method or lambda whose parameters are not all
     * required (var f = Sum of Sum(params int[] xs), an anonymous delegate type), is what a call needs to know beyond
     * the types: the name of the delegate, the parameters' names, how many of them are required and whether the last
     * one is params. Func and Action have none.
     *
     * @param list<Type> $args
     * @param array{name?: string, names?: list<string>, required?: int, params?: bool, decl?: string, refs?: list<string>} $shape
     */
    public static function closure(array $args = [], array $shape = []): self
    {
        if ($shape === []) {
            return new self('closure', null, $args);
        }
        $parts = ['required=' . ($shape['required'] ?? count($args) - 1)];
        if ($shape['params'] ?? false) {
            $parts[] = 'params';
        }
        if (isset($shape['name'])) {
            $parts[] = 'name=' . $shape['name'];
        }
        if (($shape['names'] ?? []) !== []) {
            $parts[] = 'names=' . implode(',', $shape['names']);
        }
        if (isset($shape['decl'])) {
            $parts[] = 'decl=' . $shape['decl'];
        }
        if (array_filter($shape['refs'] ?? []) !== []) {
            $parts[] = 'refs=' . implode(',', $shape['refs'] ?? []);
        }

        return new self('closure', null, $args, false, implode(';', $parts));
    }

    /** A lambda or method converted to a delegate type: its type with the delegate's shape (see closure()). */
    public function withShapeOf(Type $delegate): self
    {
        return $this->kind !== 'closure' || $delegate->kind !== 'closure' || $delegate->param === $this->param
            ? $this : new self('closure', null, $this->args, $this->nullable, $delegate->param);
    }

    /**
     * See closure(): null for Func and Action.
     *
     * @return array{name: ?string, names: list<string>, required: int, params: bool, decl: ?string, refs: list<string>}|null
     */
    public function delegateShape(): ?array
    {
        if ($this->kind !== 'closure' || $this->param === null) {
            return null;
        }
        $shape = ['name' => null, 'names' => [], 'required' => max(0, count($this->args) - 1), 'params' => false, 'decl' => null, 'refs' => []];
        foreach (explode(';', $this->param) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            match ($key) {
                'required' => $shape['required'] = (int) $value,
                'params' => $shape['params'] = true,
                'name' => $shape['name'] = $value,
                'names' => $shape['names'] = explode(',', $value),
                'decl' => $shape['decl'] = $value,
                'refs' => $shape['refs'] = explode(',', $value),
                default => null,
            };
        }

        return $shape;
    }

    /** @param list<Type> $args */
    public static function class(string $fqn, array $args = [], bool $nullable = false): self
    {
        return new self('class', ltrim($fqn, '\\'), $args, $nullable);
    }

    /** @param bool $valueParam where T : struct (or unmanaged): T? is Nullable<T> */
    public static function typeParam(string $name, ?string $constraint = null, bool $valueParam = false): self
    {
        return new self('typeparam', $constraint, [], false, $name, $valueParam);
    }

    public function withNullable(bool $nullable = true): self
    {
        return $this->nullable === $nullable ? $this : new self($this->kind, $this->class, $this->args, $nullable, $this->param, $this->valueParam);
    }

    public function isInt(): bool
    {
        return $this->kind === 'int';
    }

    public function isFloat(): bool
    {
        return $this->kind === 'float';
    }

    public function isNumeric(): bool
    {
        return $this->kind === 'int' || $this->kind === 'float';
    }

    public function isString(): bool
    {
        return $this->kind === 'string';
    }

    public function isChar(): bool
    {
        return $this->kind === 'char';
    }

    public function isBool(): bool
    {
        return $this->kind === 'bool';
    }

    public function isClass(): bool
    {
        return $this->kind === 'class';
    }

    public function isNull(): bool
    {
        return $this->kind === 'null';
    }

    /** An anonymous type (new { Id = 1 }). */
    public function isAnonymous(): bool
    {
        return $this->kind === 'class' && self::isAnonymousName((string) $this->class);
    }

    public static function isAnonymousName(string $class): bool
    {
        return str_starts_with($class, self::ANONYMOUS_PREFIX);
    }

    /** True when nothing useful is known statically. */
    public function isUnknown(): bool
    {
        return $this->kind === 'mixed' || ($this->kind === 'typeparam' && $this->class === null);
    }

    /**
     * Whether, as a type argument, it is a value type: a number, bool, char, tuple, struct or enum (not one made
     * nullable, int?), or a type parameter constrained to value types.
     */
    private function isValueTypeArgument(): bool
    {
        if ($this->nullable) {
            return false;
        }

        return $this->isValueType() || $this->isTuple() || ($this->kind === 'typeparam' && $this->valueParam)
            || ($this->kind === 'class' && self::$valueTypes !== null && (self::$valueTypes)($this));
    }

    /** Scalars that are copied by value and have a non-null default. */
    public function isValueType(): bool
    {
        return in_array($this->kind, ['int', 'float', 'bool', 'char'], true);
    }

    public function element(): self
    {
        return match ($this->kind) {
            'array', 'iterable' => $this->args[0] ?? self::mixed(),
            'string' => self::char(),
            default => self::mixed(),
        };
    }

    /** Return type of a closure type (last generic argument). */
    public function closureReturn(): self
    {
        return $this->kind === 'closure' && $this->args !== [] ? $this->args[array_key_last($this->args)] : self::mixed();
    }

    /**
     * @param array<string, Type> $map
     */
    public function substitute(array $map): self
    {
        if ($map === []) {
            return $this;
        }
        if ($this->kind === 'typeparam' && isset($map[$this->param])) {
            $replacement = $map[$this->param];
            // T? of a T without the struct constraint is T for a value type, as C# has it (T? Find() of a List<int>
            // is an int); the T? of a struct T is Nullable<T>, an int?.
            if ($this->nullable && !$this->valueParam && $replacement->isValueTypeArgument()) {
                return $replacement;
            }

            return $this->nullable ? $replacement->withNullable() : $replacement;
        }
        if ($this->args === []) {
            return $this;
        }

        return new self($this->kind, $this->class, array_map(static fn(Type $t): Type => $t->substitute($map), $this->args), $this->nullable, $this->param);
    }

    /**
     * PHP type declaration for this type, or null when no declaration should be emitted.
     *
     * @param callable(string): string $classRef how to write a class name (imports)
     */
    public function phpDeclaration(callable $classRef): ?string
    {
        $base = match ($this->kind) {
            'int', 'float', 'string', 'bool', 'iterable', 'void' => $this->kind,
            'array' => $this->isPhpArray() ? 'array' : $classRef(self::ARRAY_CLASS),
            'char' => 'string',
            'mixed', 'null' => 'mixed',
            'closure' => '\\Closure',
            // IComparable c = 5: a number or a string, which PHP's declaration of the interface would reject; Enum e:
            // a PHP enum or a class.
            'class' => in_array($this->class, self::PRIMITIVE_INTERFACES, true) || $this->class === self::ENUM_CLASS ? 'mixed' : $classRef((string) $this->class),
            'typeparam' => $this->class !== null && !in_array($this->class, self::PRIMITIVE_INTERFACES, true) && $this->class !== self::ENUM_CLASS ? $classRef($this->class) : 'mixed',
            default => null,
        };
        if ($base === null) {
            return null;
        }
        if ($this->nullable && !in_array($base, ['mixed', 'void'], true)) {
            return '?' . $base;
        }

        return $base;
    }

    /** Type spec string understood by the runtime type checks (SharpPhp\Runtime\TypeCheck). */
    public function runtimeSpec(): string
    {
        $base = match ($this->kind) {
            'int', 'float', 'string', 'char', 'bool' => $this->kind,
            'array' => $this->isPhpArray() ? 'array' : ($this->element()->elementSpec() ?? 'mixed') . '[' . str_repeat(',', $this->rank() - 1) . ']',
            'class' => $this->isAnonymous() ? self::ANONYMOUS_CLASS : (string) $this->class,
            'closure' => 'Closure',
            default => 'mixed',
        };

        return $this->nullable && $base !== 'mixed' ? '?' . $base : $base;
    }

    public function equals(Type $other): bool
    {
        return $this->describe() === $other->describe() || (str_contains($this->describe(), '(') && $this->withoutNames()->describe() === $other->withoutNames()->describe());
    }

    /** The type without the names of tuple elements, which make no difference to what it is. */
    private function withoutNames(): self
    {
        return new self($this->kind, $this->class, array_map(static fn(Type $t): Type => $t->withoutNames(), $this->args), $this->nullable, $this->isTuple() ? null : $this->param);
    }

    /** Func<int, string> / Action<int> for a closure type; "delegate" when its signature is unknown. */
    public function delegateName(): string
    {
        if ($this->kind !== 'closure' || $this->args === []) {
            return 'delegate';
        }
        $return = $this->closureReturn();
        $args = array_slice($this->args, 0, -1);
        if ($return->kind !== 'void') {
            $args[] = $return;
        }
        $base = $return->kind === 'void' ? 'Action' : 'Func';

        return $args === [] ? $base : $base . '<' . implode(', ', array_map(static fn(Type $t): string => $t->describe(), $args)) . '>';
    }

    private function describeTuple(): string
    {
        $names = $this->tupleNames();

        return '(' . implode(', ', array_map(static fn(Type $t, ?string $n): string => $t->describe() . ($n !== null ? " $n" : ''), $this->args, $names)) . ')';
    }

    /**
     * int[][,] is an array of int[,]: the outermost brackets come first.
     *
     * @param ?bool $qualified how text() shows the element type; describe()'s way when null
     */
    private function describeArray(?bool $qualified = null): string
    {
        $suffix = '';
        $type = $this;
        do {
            $suffix .= '[' . str_repeat(',', $type->rank() - 1) . ']';
            $type = $type->element();
        } while ($type->isArray() && !$type->nullable);

        return ($qualified === null ? $type->describe() : $type->text($qualified)) . $suffix;
    }

    /** "Func<int, string>", "System.Action<int>": the delegate as text() shows it. */
    private function delegateText(bool $qualified): string
    {
        $return = $this->closureReturn();
        $args = array_slice($this->args, 0, -1);
        if ($return->kind !== 'void') {
            $args[] = $return;
        }
        $base = ($qualified ? 'System.' : '') . ($return->kind === 'void' ? 'Action' : 'Func');

        return $args === [] ? $base : $base . '<' . implode(', ', array_map(static fn(Type $t): string => $t->text($qualified), $args)) . '>';
    }

    /**
     * The type as C#'s messages show it, without namespaces: "List<int>", "Order.Line", "Dictionary<string, int>"
     * (C#'s conversion errors show them: qualified()).
     */
    public function display(): string
    {
        return $this->text(false);
    }

    /** The type with the namespaces of its types, as C#'s conversion errors show it: "System.Collections.Generic.List<int>". */
    public function qualified(): string
    {
        return $this->text(true);
    }

    private function text(bool $qualified): string
    {
        $text = match ($this->kind) {
            'null' => '<null>',
            'array' => $this->isPhpArray() ? 'array' : $this->describeArray($qualified),
            'iterable' => ($qualified ? ($this->isNonGeneric() ? 'System.Collections.' : 'System.Collections.Generic.') : '') . $this->collectionInterface() . ($this->args === [] ? '' : '<' . $this->element()->text($qualified) . '>'),
            'closure' => $this->args === [] ? 'delegate' : $this->delegateText($qualified),
            'class' => $this->isTuple() ? '(' . implode(', ', array_map(static fn(Type $t, ?string $n): string => $t->text($qualified) . ($n !== null ? " $n" : ''), $this->args, $this->tupleNames())) . ')' : $this->className($qualified),
            default => $this->withNullable(false)->describe(),
        };

        return $this->nullable && $this->kind !== 'null' ? $text . '?' : $text;
    }

    /** A class with its type arguments: "Dictionary<string, int>.KeyCollection" for one nested in a generic class. */
    private function className(bool $qualified): string
    {
        if ($this->class === self::DECIMAL_CLASS) {
            return 'decimal';
        }
        [$name, $outer] = (self::$displayNames !== null ? (self::$displayNames)((string) $this->class) : null) ?? [Names::csharpName((string) $this->class), 0];
        if ($qualified) {
            $name = Names::csharpName((string) $this->class);
        } elseif (self::$displayNames === null) {
            $name = substr((string) strrchr('.' . $name, '.'), 1);
        }
        $args = array_map(static fn(Type $t): string => $t->text($qualified), $this->args);
        $dot = strrpos($name, '.');
        if ($outer > 0 && $dot !== false && count($args) >= $outer) {
            $name = substr($name, 0, $dot) . '<' . implode(', ', array_slice($args, 0, $outer)) . '>' . substr($name, $dot);
            $args = array_slice($args, $outer);
        }

        return $args === [] ? $name : $name . '<' . implode(', ', $args) . '>';
    }

    /** C#-style description for diagnostics. */
    public function describe(): string
    {
        $text = match ($this->kind) {
            'int' => $this->param === null || $this->param === self::UNSIZED ? 'int' : $this->param,
            'float' => $this->param === null || $this->param === self::UNSIZED ? 'double' : $this->param,
            'string', 'char', 'bool', 'void' => $this->kind,
            'mixed' => 'object',
            'null' => 'null',
            'array' => $this->isPhpArray() ? 'array' : $this->describeArray(),
            'iterable' => $this->collectionInterface() . ($this->args === [] ? '' : '<' . $this->element()->describe() . '>'),
            'closure' => $this->delegateName(),
            'typeparam' => (string) $this->param,
            'class' => $this->isTuple() ? $this->describeTuple() : Names::csharpName((string) $this->class) . ($this->args !== []
                ? '<' . implode(', ', array_map(static fn(Type $t): string => $t->describe(), $this->args)) . '>'
                : ''),
            default => $this->kind,
        };

        return $this->nullable ? $text . '?' : $text;
    }
}
