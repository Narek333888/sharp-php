<?php

declare(strict_types=1);

namespace SharpPhp\Semantics;

/**
 * C#'s implicit and explicit conversions between the types SharpPHP knows.
 *
 * The compiler does not know every type (object, dynamic, unconstrained T, untyped PHP code),
 * so a conversion counts as impossible only when both types are known and C# would never
 * allow it.
 */
final class Conversions
{
    private readonly Signatures $signatures;

    public function __construct(private readonly SymbolTable $symbols)
    {
        $this->signatures = new Signatures($symbols);
    }

    /**
     * C#'s implicit conversion: a standard one, or an operator the types define (see isStandardImplicit()).
     */
    public function isImplicit(Type $from, Type $to, bool $isZeroLiteral = false, bool $charAsString = false): bool
    {
        return $this->isStandardImplicit($from, $to, $isZeroLiteral, $charAsString) || $this->userConversion($from, $to) !== null;
    }

    /**
     * Whether a class of the program implements IComparable, IComparable<T> or IEquatable<T>: the non-generic one where
     * it declares it (one PHP interface stands for both), the generic ones of its type argument (IComparable<Dog> of an
     * IComparable<Animal>, the interface being contravariant).
     */
    private function implementsScalarInterface(TypeSymbol $symbol, Type $from, Type $to): bool
    {
        $interface = (string) $to->class;
        if (!$this->symbols->isSubtypeOf($symbol->fqn, $interface)) {
            return false;
        }
        if ($to->args === []) {
            for ($current = $symbol; $current !== null; $current = $current->baseClass !== null ? $this->symbols->find($current->baseClass) : null) {
                foreach ([$current, ...$this->symbols->interfacesOf($current)] as $type) {
                    if (isset($type->nonGenericInterfaces[strtolower($interface)])) {
                        return true;
                    }
                }
            }

            return false;
        }
        $declared = $this->symbols->supertypeArgs($symbol, $from->args, $interface)[0] ?? null;
        $want = $to->args[0];
        if ($declared === null || $declared->kind === 'typeparam' || $want->kind === 'typeparam' || $declared->isUnknown() || $want->isUnknown()) {
            return true;
        }

        return $declared->withNullable(false)->describe() === $want->withNullable(false)->describe()
            || ($interface === Type::SCALAR_INTERFACES[0] && $want->isClass() && $declared->isClass() && $this->symbols->isSubtypeOf((string) $want->class, (string) $declared->class));
    }

    /**
     * The conversion operator (implicit operator T) of either type that converts $from to $to, with standard
     * conversions before and after it: Money m = 5 through Money(decimal).
     */
    public function userConversion(Type $from, Type $to, bool $explicit = false): ?MemberSymbol
    {
        // A lifted operator converts S? to T? only: int? is no decimal (CS0266), as long? is no long.
        if (!$explicit && $from->nullable && !$to->nullable && $this->isValueType($from) && $this->isValueType($to)) {
            return null;
        }
        $from = $from->withNullable(false);
        $to = $to->withNullable(false);
        $candidates = [];
        foreach ([$from, $to] as $type) {
            $symbol = $type->kind === 'class' ? $this->symbols->symbolForType($type) : null;
            if ($symbol === null || ($symbol->external && !str_starts_with($symbol->fqn, Names::RUNTIME_NAMESPACE . '\\')) || $symbol->isEnum()) {
                continue;
            }
            foreach ($explicit ? ['op_Implicit', 'op_Explicit'] : ['op_Implicit'] as $name) {
                $methods = $symbol->external ? array_filter($symbol->members, static fn(MemberSymbol $m): bool => $m->kind === 'method' && explode('#', $m->name)[0] === $name) : $this->signatures->methods($symbol, $name);
                foreach ($methods as $method) {
                    if (count($method->params) !== 1) {
                        continue;
                    }
                    $subst = $symbol->substitutionFor($type);
                    $param = $method->params[0]->type->substitute($subst);
                    $result = $method->type->substitute($subst);
                    $accepts = $this->isStandardImplicit($from, $param) || ($explicit && $this->isExplicit($from, $param, userDefined: false)) || self::isDecimalStep($from, $param, $explicit);
                    $gives = $this->isStandardImplicit($result, $to) || ($explicit && $this->isExplicit($result, $to, userDefined: false)) || self::isDecimalStep($result, $to, $explicit);
                    if ($accepts && $gives) {
                        $exact = fn(Type $a, Type $b): int => $this->signatures->identity($a->withNullable(false)) === $this->signatures->identity($b) ? 1 : 0;
                        // The one that needs no conversion of its own first, then the exact types.
                        $standard = ($this->isStandardImplicit($from, $param) ? 8 : 0) + ($this->isStandardImplicit($result, $to) ? 4 : 0);
                        $candidates[] = [$standard + 2 * $exact($param, $from) + $exact($result, $to), $method];
                    }
                }
            }
        }
        usort($candidates, static fn(array $a, array $b): int => $b[0] <=> $a[0]);

        return $candidates[0][1] ?? null;
    }

    /**
     * C#'s numeric conversions of decimal, which are standard ones though System.Decimal makes them here: an integer
     * converts to a decimal implicitly; double and float to it, and it to every number, explicitly.
     */
    private static function isDecimalStep(Type $from, Type $to, bool $explicit): bool
    {
        if ($to->isDecimal()) {
            return $from->isInt() || $from->isChar() || ($explicit && $from->isFloat());
        }

        return $explicit && $from->isDecimal() && ($to->isInt() || $to->isFloat() || $to->isChar());
    }

    /**
     * @param bool $isZeroLiteral the value is the literal 0 (which converts to any enum)
     * @param bool $charAsString the target is a parameter of the runtime library, whose string
     *                           parameters stand for C#'s char overloads too ("a,b".Split(','))
     */
    public function isStandardImplicit(Type $from, Type $to, bool $isZeroLiteral = false, bool $charAsString = false): bool
    {
        if ($to->isUnknown() || $to->kind === 'typeparam' || $to->kind === 'void') {
            return true;
        }
        // int.Parse(text.AsSpan()): the runtime library's string parameters stand for ReadOnlySpan<char> too.
        if ($charAsString && $to->isString() && self::isCharSpan($from)) {
            return true;
        }
        if ($from->kind === 'void') {
            return false;
        }
        // object converts implicitly to object and dynamic only (above): to any other type it needs a cast.
        if ($from->isObject()) {
            return false;
        }
        if ($from->isUnknown() || $from->kind === 'typeparam') {
            return true;
        }
        if ($from->isNull()) {
            return $to->nullable || !$this->isValueType($to);
        }
        // int? to int needs a cast (a number of PHP code, ?int, does not).
        if ($from->nullable && !$to->nullable && $this->isValueType($from) && $this->isValueType($to)
            && !($from->isInt() && $from->integralName() === Type::UNSIZED) && !($from->isFloat() && $from->floatingName() === Type::UNSIZED)) {
            return false;
        }
        // A string is an ICloneable (its Clone() is the string itself).
        if ($to->isClass() && $to->class === Names::RUNTIME_NAMESPACE . '\\System\\ICloneable' && $from->withNullable(false)->isString()) {
            return true;
        }
        // IComparable, IComparable<T> and IEquatable<T>: a number, a char, a bool or a string implements those of its own
        // type (IComparable<int> of an int, not IComparable<long>), an enum IComparable; classes as they declare.
        if ($to->isClass() && in_array($to->class, Type::SCALAR_INTERFACES, true)) {
            $plain = $from->withNullable(false);
            if (in_array($plain->kind, ['int', 'float', 'char', 'bool', 'string'], true)) {
                $of = $to->args[0] ?? null;

                return $of === null
                    ? $to->class === Type::SCALAR_INTERFACES[0]
                    : $of->kind === 'typeparam' || $of->isUnknown() || $of->withNullable(false)->describe() === $plain->describe();
            }
            if ($this->isEnum($plain)) {
                return $to->args === [] && $to->class === Type::SCALAR_INTERFACES[0];
            }
            $fromSymbol = $plain->isClass() ? $this->symbols->symbolForType($plain) : null;
            // A class of the program as it declares them; the runtime library's (DateTime, TimeSpan, ...) as before.
            if ($fromSymbol !== null) {
                return $fromSymbol->external || $this->implementsScalarInterface($fromSymbol, $plain, $to);
            }
            if ($plain->kind === 'array' || $plain->kind === 'callable') {
                return false;
            }
        }

        // An enum (a Color? too) boxes to System.Enum, the base class of the enums; a number and an enum to IFormattable.
        if ($to->isClass() && $to->class === Type::ENUM_CLASS && $this->isEnum($from->withNullable(false))) {
            return true;
        }
        if ($to->isClass() && $to->class === Names::RUNTIME_NAMESPACE . '\\System\\IFormattable'
            && ($from->withNullable(false)->isNumeric() || $from->withNullable(false)->isDecimal() || $this->isEnum($from->withNullable(false)) || $from->withNullable(false)->class === Type::ENUM_CLASS)) {
            return true;
        }
        if ($this->isPhpArrayBoundary($from, $to)) {
            return true;
        }
        if ($this->spanClass($from, $to) !== null || $this->isIndexConversion($from, $to)) {
            return true;
        }

        return match ($from->kind) {
            'int' => ($to->kind === 'int' && self::integralConverts($from->integralName(), $to->integralName()))
                || $to->kind === 'float' || ($isZeroLiteral && $this->isEnum($to)),
            'float' => $to->kind === 'float' && self::floatingConverts($from->floatingName(), $to->floatingName()),
            'bool' => $to->kind === 'bool',
            // Arrays are covariant: Dog[] is an Animal[], an IEnumerable<Animal> and an IList<Animal>.
            'array' => match (true) {
                // (System.Array is a non-generic IList: every array is.)
                $to->kind === 'iterable' => $to->isNonGeneric() ? $to->collectionInterface() !== 'IDictionary' : (($from->rank() === 1 || $to->element()->isUnknown()) && $this->argumentConverts($from->element(), $to->element(), 'out')),
                $to->isClass() && $from->isArray() => $this->symbols->isSubtypeOf(Type::ARRAY_CLASS, (string) $to->class),
                default => $to->kind === 'array' && $from->rank() === $to->rank() && $this->argumentConverts($from->element(), $to->element(), 'out'),
            },
            'char' => in_array($to->kind, ['char', 'float'], true) || ($to->kind === 'int' && self::integralConverts('ushort', $to->integralName()))
                || ($charAsString && $to->isString()),
            'string' => $to->kind === 'string' || ($to->kind === 'iterable' && $to->collectionInterface() === 'IEnumerable' && ($to->isNonGeneric() || $this->argumentConverts(Type::char(), $to->element(), null))),
            'closure' => ($to->kind === 'closure' && $this->delegateConverts($from, $to)) || ($to->isClass() && strcasecmp((string) $to->class, 'Closure') === 0),
            'iterable' => $to->kind === 'iterable' ? $this->sequenceConverts($from, $to) : $this->sequenceToClass($to),
            'class' => $this->isImplicitFromClass($from, $to),
            default => true,
        };
    }

    private const string NUMERICS = Names::RUNTIME_NAMESPACE . '\\System\\Numerics\\';

    /** The operators that the interfaces of System.Numerics give a type parameter. */
    private const array NUMBER_OPERATORS = [
        'IAdditionOperators' => ['+'], 'ISubtractionOperators' => ['-'], 'IMultiplyOperators' => ['*'], 'IDivisionOperators' => ['/'], 'IModulusOperators' => ['%'],
        'IComparisonOperators' => ['<', '>', '<=', '>=', '==', '!='], 'IEqualityOperators' => ['==', '!='], 'IBitwiseOperators' => ['&', '|', '^', '~'], 'IShiftOperators' => ['<<', '>>', '>>>'],
        'IIncrementOperators' => ['++'], 'IDecrementOperators' => ['--'], 'IUnaryNegationOperators' => ['u-'], 'IUnaryPlusOperators' => ['u+'],
        'INumberBase' => ['+', '-', '*', '/', '==', '!=', '++', '--', 'u-', 'u+'],
        'INumber' => ['+', '-', '*', '/', '%', '<', '>', '<=', '>=', '==', '!=', '++', '--', 'u-', 'u+'],
        'IBinaryNumber' => ['+', '-', '*', '/', '%', '<', '>', '<=', '>=', '==', '!=', '++', '--', 'u-', 'u+', '&', '|', '^', '~'],
        'IBinaryInteger' => ['+', '-', '*', '/', '%', '<', '>', '<=', '>=', '==', '!=', '++', '--', 'u-', 'u+', '&', '|', '^', '~', '<<', '>>', '>>>'],
        'IFloatingPoint' => ['+', '-', '*', '/', '%', '<', '>', '<=', '>=', '==', '!=', '++', '--', 'u-', 'u+'],
        'IFloatingPointIeee754' => ['+', '-', '*', '/', '%', '<', '>', '<=', '>=', '==', '!=', '++', '--', 'u-', 'u+'],
    ];

    /** INumber, of a constraint that is an interface of System.Numerics. */
    public static function numericInterface(Type $constraint): ?string
    {
        return $constraint->isClass() && str_starts_with((string) $constraint->class, self::NUMERICS) ? substr((string) $constraint->class, strlen(self::NUMERICS)) : null;
    }

    /** @return list<string> */
    public static function operatorsOf(string $interface): array
    {
        return self::NUMBER_OPERATORS[$interface] ?? [];
    }

    /** Whether int, double, decimal, ... is an INumber<int>, an IFloatingPoint<double>, ... */
    private function isNumberOf(Type $from, string $interface): bool
    {
        if (!$from->isNumeric() && !$from->isChar() && !$from->isDecimal()) {
            return false;
        }
        $integer = $from->isInt() || $from->isChar();
        $name = $from->isDecimal() ? 'decimal' : ($integer ? $from->integralName() : $from->floatingName());

        return match ($interface) {
            'IBinaryInteger', 'IShiftOperators' => $integer,
            'IBitwiseOperators', 'IBinaryNumber' => $integer || $name !== 'decimal',
            'ISignedNumber' => !$integer || in_array($name, ['sbyte', 'short', 'int', 'long', Type::UNSIZED], true),
            'IUnsignedNumber' => $integer && in_array($name, ['byte', 'ushort', 'uint', 'ulong'], true),
            'IFloatingPoint' => !$integer,
            'IFloatingPointIeee754', 'IRootFunctions', 'IPowerFunctions', 'IExponentialFunctions', 'ILogarithmicFunctions', 'ITrigonometricFunctions' => !$integer && $name !== 'decimal',
            default => true,
        };
    }

    /** Whether a type argument meets a constraint of System.Numerics: numbers do, and types that declare the operators. */
    public function meetsNumeric(Type $argument, Type $constraint): bool
    {
        $interface = self::numericInterface($constraint);

        return $interface !== null && $this->isNumberOf($argument->withNullable(false), $interface);
    }

    /** ReadOnlySpan<char> or Span<char>. */
    public static function isCharSpan(Type $type): bool
    {
        return $type->isClass() && in_array($type->class, [Names::RUNTIME_NAMESPACE . '\\System\\ReadOnlySpan', Names::RUNTIME_NAMESPACE . '\\System\\Span'], true) && ($type->args[0] ?? Type::mixed())->isChar();
    }

    /** Index i = 1; */
    public function isIndexConversion(Type $from, Type $to): bool
    {
        return $to->isClass() && $to->class === Names::RUNTIME_NAMESPACE . '\\System\\Index' && $from->isInt() && !$from->nullable && !in_array($from->integralName(), ['long', 'uint', 'ulong'], true);
    }

    /** "Span" or "ReadOnlySpan", when an array (a string, a span) converts to that. */
    public function spanClass(Type $from, Type $to): ?string
    {
        $prefix = Names::RUNTIME_NAMESPACE . '\\System\\';
        $target = $to->isClass() ? match ($to->class) {
            $prefix . 'Span' => 'Span',
            $prefix . 'ReadOnlySpan' => 'ReadOnlySpan',
            default => null,
        } : null;
        $converts = $target !== null && match (true) {
            $from->isArray() => $from->rank() === 1 && $this->argumentConverts($from->element(), $to->args[0] ?? Type::mixed(), null),
            $from->isString() => $target === 'ReadOnlySpan' && ($to->args[0] ?? Type::char())->isChar(),
            default => $target === 'ReadOnlySpan' && $from->isClass() && $from->class === $prefix . 'Span',
        };

        return $converts ? $target : null;
    }

    /**
     * Whether a receiver of type $from can be the "this" argument of an extension method taking $to: C#
     * allows an identity, implicit reference or boxing conversion only. 5.M() does not call M(this long x)
     * or M(this int? x), though an int converts to both; it calls M(this object x) or M(this IComparable<int> x).
     */
    public function isReceiverConversion(Type $from, Type $to): bool
    {
        if (!$this->isStandardImplicit($from, $to)) {
            return false;
        }
        if ($from->isUnknown() || $from->kind === 'typeparam' || $to->isUnknown() || $to->kind === 'typeparam' || !$this->isValueType($from)) {
            return true;
        }

        // A value type: boxed (to object or an interface it implements), or of the same type.
        return !$this->isValueType($to) || $this->sameValueType($from, $to);
    }

    /** int and int, int? and int?; a number of PHP code (of unknown size) is of any size of its kind. */
    private function sameValueType(Type $a, Type $b): bool
    {
        if ($a->nullable !== $b->nullable || $a->kind !== $b->kind) {
            return false;
        }

        return match ($a->kind) {
            'int' => $a->integralName() === $b->integralName() || in_array(Type::UNSIZED, [$a->integralName(), $b->integralName()], true),
            'float' => $a->floatingName() === $b->floatingName() || in_array(Type::UNSIZED, [$a->floatingName(), $b->floatingName()], true),
            default => $a->withNullable(false)->equals($b->withNullable(false)),
        };
    }

    /**
     * C#'s implicit conversions between double, float and decimal: float to double only (double to float,
     * and either to decimal or back, need a cast). A float of PHP code converts to and from all.
     */
    public static function floatingConverts(string $from, string $to): bool
    {
        return $from === $to || $from === Type::UNSIZED || $to === Type::UNSIZED || ($from === 'float' && $to === 'double');
    }

    /**
     * C#'s implicit numeric conversions between integral types: to a type that holds every value
     * (byte -> int, int -> long, uint -> ulong), never to a narrower one (int -> byte, long -> int).
     */
    public static function integralConverts(string $from, string $to): bool
    {
        if ($from === $to || $from === Type::UNSIZED || $to === Type::UNSIZED) {
            return true;
        }

        return in_array($to, match ($from) {
            'sbyte' => ['short', 'int', 'long'],
            'byte' => ['short', 'ushort', 'int', 'uint', 'long', 'ulong'],
            'short' => ['int', 'long'],
            'ushort' => ['int', 'uint', 'long', 'ulong'],
            'int' => ['long'],
            'uint' => ['long', 'ulong'],
            default => [],
        }, true);
    }

    /**
     * A PHP array where SharpPHP wants a List, Dictionary or HashSet, or the other way round: converted
     * at run time (see ChecksTypes::converted()), so SharpPHP and PHP code can call each other. A
     * sequence (a LINQ query: implode(", ", names.Where(...))) becomes a PHP array too.
     */
    public function isPhpArrayBoundary(Type $from, Type $to): bool
    {
        return ($from->isPhpArray() && $this->collectionName($to, exact: true) !== null)
            || ($to->isPhpArray() && ($this->collectionName($from) !== null || $from->kind === 'iterable' || $this->isRuntimeCollection($from)));
    }

    /** A collection of the runtime library: SortedSet<T>, ImmutableList<T> ... */
    private function isRuntimeCollection(Type $type): bool
    {
        $symbol = $type->isClass() ? $this->symbols->symbolForType($type) : null;

        return $symbol !== null && $symbol->external && $symbol->elementType !== null && str_starts_with($symbol->fqn, Names::RUNTIME_NAMESPACE . '\\');
    }

    /**
     * "List", "Dictionary" or "HashSet" for those runtime collections, "Array" for an array, else null. Classes derived from
     * them count too unless $exact (a PHP array can become a List, not a class derived from it).
     */
    public function collectionName(Type $type, bool $exact = false): ?string
    {
        if ($type->isArray()) {
            return 'Array';
        }
        $symbol = $type->kind === 'class' ? $this->symbols->symbolForType($type) : null;
        if ($symbol === null) {
            return null;
        }
        $prefix = Names::RUNTIME_NAMESPACE . '\\System\\Collections\\Generic\\';
        foreach (['List_' => 'List', 'Dictionary' => 'Dictionary', 'HashSet' => 'HashSet'] as $class => $name) {
            if (strcasecmp($symbol->fqn, $prefix . $class) === 0 || (!$exact && $this->symbols->isSubtypeOf($symbol->fqn, $prefix . $class))) {
                return $name;
            }
        }

        return null;
    }

    /** Casts C# accepts where an implicit conversion is not allowed (double -> int, Base -> Derived). */
    public function isExplicit(Type $from, Type $to, bool $userDefined = true): bool
    {
        // (int)o unboxes, (string)o and (Dog)o check the type when the program runs.
        if ($from->isObject()) {
            return $to->kind !== 'void';
        }
        if ($from->nullable && !$to->nullable && $this->isValueType($from) && $this->isStandardImplicit($from->withNullable(false), $to)) {
            return true;
        }
        if ($userDefined && $this->userConversion($from, $to, explicit: true) !== null) {
            return true;
        }
        $numeric = static fn(Type $t): bool => in_array($t->kind, ['int', 'float', 'char'], true);
        if ($numeric($from) && $numeric($to)) {
            return true;
        }
        if (($from->isInt() && $this->isEnum($to)) || ($this->isEnum($from) && $to->isInt())) {
            return true;
        }
        if ($from->isTuple() && $to->isTuple()) {
            return count($from->args) === count($to->args)
                && array_filter($from->args, fn(Type $t, int $i): bool => !$this->isStandardImplicit($t, $to->args[$i]) && !$this->isExplicit($t, $to->args[$i]), ARRAY_FILTER_USE_BOTH) === [];
        }
        // (List<int>)query, (IList<int>)sequence, (IList<int>)set: checked when the program runs. A sealed class (BitArray,
        // the key collection of a Dictionary) that is no IList is never one: no cast (SP0029), as to other interfaces.
        if ($from->isClass() && $to->kind === 'iterable') {
            $symbol = $this->symbols->symbolForType($from);

            return $symbol === null || !($symbol->isSealed || $symbol->isStruct) || $this->isStandardImplicit($from, $to);
        }
        if ($from->kind === 'iterable' && ($to->kind === 'iterable' || $to->kind === 'array' || $to->isClass())) {
            return true;
        }
        if ($from->kind === 'closure' && $to->kind === 'closure') {
            return $this->isVariantDelegateCast($from, $to);
        }
        $fromSymbol = $this->symbols->symbolForType($from);
        $toSymbol = $this->symbols->symbolForType($to);
        if ($fromSymbol === null || $toSymbol === null) {
            return false;
        }
        // A class that others may derive from, and an interface it does not implement: one of those may.
        $open = static fn(TypeSymbol $s): bool => !$s->isSealed && !$s->isStruct && !$s->isEnum() && !$s->isStatic;
        if (($toSymbol->isInterface() && $open($fromSymbol)) || ($fromSymbol->isInterface() && $open($toSymbol))) {
            return true;
        }
        if (!$this->symbols->isSubtypeOf($toSymbol->fqn, $fromSymbol->fqn)) {
            return false;
        }
        // A downcast (Animal to Dog, IBox<Animal> to Box<Animal>) keeps the generic arguments: a
        // List<Dog> never is a List<Animal>, so there is no cast either. Interfaces may be implemented
        // with other arguments by some class, so casts between them are allowed, as in C#.
        return $fromSymbol->isInterface() || $toSymbol->isInterface() || $this->genericArgumentsConvert($toSymbol, $to, $fromSymbol, $from);
    }

    /**
     * (Func<Dog>)animals of a Func<Animal>: a cast between two Func or Action delegates, which C# checks when the program
     * runs. Their parameters (contravariant) are the same or both reference types; their results (covariant) are the
     * same or convert to each other as references.
     */
    private function isVariantDelegateCast(Type $from, Type $to): bool
    {
        if ($from->delegateShape() !== null || $to->delegateShape() !== null || $from->args === [] || count($from->args) !== count($to->args)) {
            return false;
        }
        $last = count($from->args) - 1;
        foreach ($from->args as $i => $source) {
            $target = $to->args[$i];
            if ($source->equals($target)) {
                continue;
            }
            if ($source->isUnknown() || $target->isUnknown() || $this->isValueType($source) || $this->isValueType($target) || $source->kind === 'void' || $target->kind === 'void') {
                return false;
            }
            if ($i === $last && !$this->isStandardImplicit($source, $target) && !$this->isStandardImplicit($target, $source) && !$this->isExplicit($source, $target, false)) {
                return false;
            }
        }

        return true;
    }

    /** Types whose variables cannot hold null unless declared nullable (numbers, bool, char, enums). */
    public function isValueType(Type $type): bool
    {
        return $type->isValueType() || $this->isEnum($type) || ($type->isClass() && $this->symbols->symbolForType($type)?->isStruct === true);
    }

    public function isEnum(Type $type): bool
    {
        return $this->symbols->symbolForType($type)?->isEnum() ?? false;
    }

    /**
     * C#'s rules for the generic arguments of a conversion to a generic class or interface: List<Dog>
     * is not a List<Animal> (invariant), IBox<Dog> is an IBox<Animal> when IBox<out T>, ISink<Animal>
     * is an ISink<Dog> when ISink<in T>.
     */
    private function genericArgumentsConvert(TypeSymbol $fromSymbol, Type $from, TypeSymbol $toSymbol, Type $to): bool
    {
        if ($toSymbol->typeParams === [] || $to->args === []) {
            return true;
        }
        $args = $this->symbols->supertypeArgs($fromSymbol, $from->args, $toSymbol->fqn);
        if ($args === null) {
            return true; // not known (a PHP class): PHP checks at run time
        }
        foreach ($toSymbol->typeParams as $i => $name) {
            if (isset($args[$i], $to->args[$i]) && !$this->argumentConverts($args[$i], $to->args[$i], $toSymbol->variance[$name] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A generic argument $from where $to is expected: the same type, or, for a variant parameter, a
     * reference conversion (out: Dog to Animal, in: Animal to Dog). Value types are never variant:
     * IEnumerable<int> is not an IEnumerable<object>.
     *
     * @param 'in'|'out'|null $variance
     */
    public function argumentConverts(Type $from, Type $to, ?string $variance): bool
    {
        if ($from->isUnknown() || $to->isUnknown() || $from->kind === 'typeparam' || $to->kind === 'typeparam') {
            return true;
        }
        if ($this->sameType($from, $to)) {
            return true;
        }
        // KeyValuePair<string, int> where a KeyValuePair<K, V> of unknown K and V is expected.
        if ($from->kind === 'class' && $to->kind === 'class' && $from->class === $to->class && $to->args !== [] && count($from->args) === count($to->args)
            && array_filter($to->args, fn(Type $arg, int $i): bool => !$this->argumentConverts($from->args[$i], $arg, null), ARRAY_FILTER_USE_BOTH) === []) {
            return true;
        }
        if ($variance === null || !$this->isReferenceType($from) || !$this->isReferenceType($to)) {
            return false;
        }

        return $variance === 'out' ? $this->isStandardImplicit($from, $to) : $this->isStandardImplicit($to, $from);
    }

    /** Func<in T, out TResult> / Action<in T>: parameters are contravariant, the result covariant. */
    private function delegateConverts(Type $from, Type $to): bool
    {
        // Untyped delegates (a PHP Closure), or a lambda whose parameter count differs: PHP decides.
        if ($from->args === [] || $to->args === [] || count($from->args) !== count($to->args)) {
            return true;
        }
        // var f = Sum of Sum(params int[] xs) is not a Func<int[], int>: one passes the elements, the other the array.
        if (($from->delegateShape()['params'] ?? false) !== ($to->delegateShape()['params'] ?? false)) {
            return false;
        }
        $last = count($to->args) - 1;
        foreach ($to->args as $i => $toArg) {
            $fromArg = $from->args[$i];
            if ($i === $last) {
                // Any result where none is used (Action) or where it is untyped (a PHP "mixed" callback).
                if ($toArg->kind !== 'void' && !$toArg->isUnknown() && ($fromArg->kind === 'void' || !$this->argumentConverts($fromArg, $toArg, 'out'))) {
                    return false;
                }
            } elseif (!$this->argumentConverts($toArg, $fromArg, 'out')) {
                return false;
            }
        }

        return true;
    }

    /** The same type, ignoring nullable annotations of reference types (string? and string). */
    private function sameType(Type $a, Type $b): bool
    {
        $a = $this->isValueType($a) ? $a : $a->withNullable(false);
        $b = $this->isValueType($b) ? $b : $b->withNullable(false);

        return $a->describe() === $b->describe();
    }

    /** Classes (not enums or structs), strings, arrays, sequences, delegates: what variance applies to. */
    private function isReferenceType(Type $type): bool
    {
        if (in_array($type->kind, ['string', 'array', 'iterable', 'closure', 'mixed', 'null'], true)) {
            return true;
        }
        if ($type->kind !== 'class') {
            return false;
        }
        $symbol = $this->symbols->symbolForType($type);

        return $symbol === null || (!$symbol->isEnum() && !$symbol->isStruct);
    }

    /**
     * IEnumerable<T>, IReadOnlyCollection<T> and IReadOnlyList<T> are covariant (out T); ICollection<T>
     * and IList<T> are not.
     *
     * @return 'out'|null
     */
    private static function collectionVariance(Type $interface): ?string
    {
        return in_array($interface->collectionInterface(), ['ICollection', 'IList'], true) ? null : 'out';
    }

    /**
     * Between sequence interfaces: IEnumerable<T>, ICollection and IList are a (non-generic) IEnumerable, IList an
     * ICollection; ICollection<T> and IList<T> are no ICollection and IList, and an IEnumerable is no IEnumerable<object>.
     */
    private function sequenceConverts(Type $from, Type $to): bool
    {
        if ($to->isNonGeneric()) {
            return $to->collectionInterface() === 'IEnumerable' || ($from->isNonGeneric() && $from->isCollection($to->collectionInterface()));
        }

        return !$from->isNonGeneric() && $from->isCollection($to->collectionInterface())
            && $this->argumentConverts($from->element(), $to->element(), self::collectionVariance($to));
    }

    /**
     * A sequence where a class is expected: as in C#, a List<T> = someEnumerable needs a cast (the
     * value may be a query or another collection), except for a PHP class (not SharpPHP's library),
     * which PHP checks when the value arrives.
     */
    private function sequenceToClass(Type $to): bool
    {
        if (!$to->isClass()) {
            return false;
        }
        $symbol = $this->symbols->symbolForType($to);

        return $symbol === null || ($symbol->external && !str_starts_with($symbol->fqn, Names::RUNTIME_NAMESPACE . '\\'));
    }

    /**
     * Whether a class is System.Collections' IEnumerable (any sequence is), ICollection or IList: as a project class
     * declares, as a runtime collection's .NET type does (@sharp-nongeneric; HashSet<T> is no ICollection), as a PHP
     * class's interfaces allow (Countable, ArrayAccess).
     *
     * @param list<Type> $declared the sequences a project class declares
     */
    private function implementsNonGeneric(TypeSymbol $symbol, array $declared, string $interface): bool
    {
        if ($interface === 'IEnumerable') {
            return true;
        }
        foreach ($declared as $sequence) {
            if ($sequence->isNonGeneric() && $sequence->isCollection($interface)) {
                return true;
            }
        }
        $runtime = false;
        for ($current = $symbol; $current !== null; $current = $current->baseClass !== null ? $this->symbols->find($current->baseClass) : null) {
            if (in_array($interface, $current->nonGenericCollections, true)) {
                return true;
            }
            $runtime = $runtime || str_starts_with($current->fqn, Names::RUNTIME_NAMESPACE . '\\') || !$current->external;
        }
        foreach ($this->symbols->interfacesOf($symbol) as $implemented) {
            if (in_array($interface, $implemented->nonGenericCollections, true)) {
                return true;
            }
        }

        return !$runtime && $interface !== 'IDictionary' && $this->symbols->isSubtypeOf($symbol->fqn, 'Countable') && ($interface !== 'IList' || $this->symbols->isSubtypeOf($symbol->fqn, 'ArrayAccess'));
    }

    /**
     * The collection interfaces a runtime collection implements, as its .NET type does (Dictionary is
     * an ICollection of its pairs, a Queue only an IReadOnlyCollection); null for other classes.
     *
     * @return list<string>|null
     */
    private function collectionInterfacesOf(TypeSymbol $symbol): ?array
    {
        $collections = [];
        for ($current = $symbol; $current !== null; $current = $current->baseClass !== null ? $this->symbols->find($current->baseClass) : null) {
            array_push($collections, ...$current->collections);
        }
        foreach ($this->symbols->interfacesOf($symbol) as $interface) {
            array_push($collections, ...$interface->collections);
        }

        return $collections === [] ? null : $collections;
    }

    /**
     * Implicit conversions from a class type: to a class or interface it derives from (generic arguments by variance);
     * to a sequence (IEnumerable<T>, IList<T> ...) when it is a collection implementing that interface, as its .NET
     * type does, with a convertible element type; to a delegate only from Closure; to a primitive or an array only from
     * a PHP class (not an enum) outside the runtime library. A class the compiler does not know converts to classes,
     * sequences and delegates.
     */
    private function isImplicitFromClass(Type $from, Type $to): bool
    {
        if ($from->isTuple() && $to->isTuple()) {
            return count($from->args) === count($to->args)
                && array_filter($from->args, fn(Type $t, int $i): bool => !$this->isStandardImplicit($t, $to->args[$i]), ARRAY_FILTER_USE_BOTH) === [];
        }
        $fromSymbol = $this->symbols->symbolForType($from);
        if ($to->isClass()) {
            $toSymbol = $this->symbols->symbolForType($to);
            if ($fromSymbol === null || $toSymbol === null) {
                return true;
            }
            if (!$this->symbols->isSubtypeOf($fromSymbol->fqn, $toSymbol->fqn)) {
                return false;
            }

            return $this->genericArgumentsConvert($fromSymbol, $from, $toSymbol, $to);
        }
        if ($to->kind === 'iterable') {
            // Collections, including project classes derived from them (class Bag : List<int>).
            $known = $fromSymbol !== null && (!$fromSymbol->external || str_starts_with($fromSymbol->fqn, Names::RUNTIME_NAMESPACE . '\\'));
            if ($known && !$this->symbols->isSubtypeOf((string) $fromSymbol->fqn, 'Traversable')) {
                return false;
            }
            $interface = $to->collectionInterface();
            $declared = $fromSymbol !== null && !$fromSymbol->external ? $this->symbols->sequencesOf($fromSymbol) : [];
            if ($to->isNonGeneric()) {
                return $fromSymbol === null || $this->implementsNonGeneric($fromSymbol, $declared, $interface);
            }
            if ($fromSymbol !== null && $this->symbols->isNonGenericOnly($fromSymbol)) {
                return false; // an ArrayList is no IEnumerable<object>
            }
            if ($declared !== [] && !$to->element()->isUnknown()) {
                foreach ($declared as $sequence) {
                    if ($sequence->isCollection($interface) && $this->argumentConverts($sequence->substitute($fromSymbol->substitutionFor($from))->element(), $to->element(), self::collectionVariance($to))) {
                        return true;
                    }
                }
                $element = $this->symbols->elementType($from);

                return $interface === 'IEnumerable' && $element !== null && $this->argumentConverts($element, $to->element(), 'out');
            }
            if ($fromSymbol !== null && $interface !== 'IEnumerable' && $declared === []) {
                // The runtime collections implement what their .NET types do; a PHP class, what its PHP
                // interfaces allow (a count: Countable, an indexer: ArrayAccess too).
                $implements = $this->collectionInterfacesOf($fromSymbol);
                if ($implements !== null ? !in_array($interface, $implements, true) : (
                    !$fromSymbol->external
                    || !$this->symbols->isSubtypeOf($fromSymbol->fqn, 'Countable')
                    || (in_array($interface, ['IList', 'IReadOnlyList'], true) && !$this->symbols->isSubtypeOf($fromSymbol->fqn, 'ArrayAccess'))
                )) {
                    return false;
                }
            }
            $element = $this->symbols->elementType($from);

            return $element === null || $this->argumentConverts($element, $to->element(), self::collectionVariance($to));
        }
        if ($to->kind === 'closure') {
            return $fromSymbol === null || strcasecmp($fromSymbol->fqn, 'Closure') === 0;
        }

        // To a primitive or an array: only untyped PHP objects (not the runtime library) might still work.
        return $fromSymbol !== null && $fromSymbol->external && !$fromSymbol->isEnum()
            && !str_starts_with($fromSymbol->fqn, Names::RUNTIME_NAMESPACE . '\\');
    }
}
