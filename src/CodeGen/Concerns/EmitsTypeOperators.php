<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\NameOfExpr;
use SharpPhp\Syntax\PredefinedTypeExpr;
use SharpPhp\Syntax\TypeOfExpr;
use SharpPhp\Syntax\TypeRef;

/**
 * typeof, nameof and default, and the .NET names of types ("System.Int32[]") that typeof and GetType() give.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsTypeOperators
{
    private function typeOf(TypeOfExpr $e): Emitted
    {
        $type = $this->resolveType($e->type);
        $typeClass = $this->runtime('System\\Type');
        $reified = $type->kind === 'typeparam' ? $this->reifiedParam((string) $type->param) : null;
        if ($reified !== null) {
            return Emitted::value("$typeClass::ofArgument($reified)", self::systemType());
        }
        $code = $type->isClass() && !$type->isTuple()
            ? "$typeClass::ofClass(" . $this->classRef((string) $type->class) . '::class)'
            : "$typeClass::named(" . PhpLiteral::string($this->dotNetName($e->type, $type)) . ')';
        // typeof(List<int>): the generic type with its type arguments.
        if ($type->isClass() && !$type->isTuple() && $type->args !== [] && $e->type->unbound === 0 && $this->symbolForType($type)?->kind !== 'delegate') {
            $code .= '->makeGenericType(' . implode(', ', array_map(fn(Type $arg): string => "$typeClass::named(" . PhpLiteral::string($this->netTypeName($arg)) . ')', $type->args)) . ')';
        }

        return Emitted::value($code, self::systemType());
    }

    /** .NET names of the C# keyword types, for typeof(long).Name == "Int64". */
    private const KEYWORD_TYPE_NAMES = [
        'int' => 'Int32', 'long' => 'Int64', 'short' => 'Int16', 'byte' => 'Byte', 'sbyte' => 'SByte',
        'uint' => 'UInt32', 'ulong' => 'UInt64', 'ushort' => 'UInt16', 'float' => 'Single', 'double' => 'Double',
        'decimal' => 'Decimal', 'bool' => 'Boolean', 'char' => 'Char', 'string' => 'String', 'object' => 'Object',
    ];

    /** "System.Int64" for long, "System.Int32[]" for int[], the parameter name for T. */
    private function dotNetName(TypeRef $ref, Type $type): string
    {
        return match (true) {
            $type->isTuple() => 'System.ValueTuple`' . count($type->args) . '[' . implode(',', array_map($this->netTypeName(...), $type->args)) . ']',
            str_starts_with($ref->name, '[') => $this->dotNetName($ref->args[0], $type->element()) . $ref->name,
            isset(self::KEYWORD_TYPE_NAMES[$ref->name]) => 'System.' . self::KEYWORD_TYPE_NAMES[$ref->name],
            $type->kind === 'typeparam' => (string) $type->param,
            $type->isClass() => Names::csharpName((string) $type->class),
            default => \SharpPhp\Runtime\TypeName::ofSpec($type->withNullable(false)->runtimeSpec()),
        };
    }

    private static function systemType(): Type
    {
        return Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Type');
    }

    /** The .NET name of a type, as GetType().ToString() gives it: "System.Int32[]", "System.Int64". */
    private function netTypeName(Type $type): string
    {
        $integrals = ['sbyte' => 'SByte', 'byte' => 'Byte', 'short' => 'Int16', 'ushort' => 'UInt16', 'int' => 'Int32', 'uint' => 'UInt32', 'long' => 'Int64', 'ulong' => 'UInt64'];

        return match (true) {
            $type->isArray() => $this->netArrayName($type),
            $type->isInt() => 'System.' . ($integrals[$type->integralName()] ?? 'Int32'),
            $type->isChar() => 'System.Char',
            $type->isString() => 'System.String',
            $type->isBool() => 'System.Boolean',
            $type->kind === 'float' => match ($type->floatingName()) {
                'float' => 'System.Single',
                'decimal' => 'System.Decimal',
                default => 'System.Double',
            },
            $type->isClass() => \SharpPhp\Runtime\TypeName::ofClass((string) $type->class),
            default => 'System.Object',
        } . ($type->nullable && $this->conversions->isValueType($type) && $type->kind !== 'array' ? '' : '');
    }

    /** int[][,] is System.Int32[,][] to .NET, whose names put the innermost brackets first. */
    private function netArrayName(Type $type): string
    {
        return $this->netTypeName($type->element()) . '[' . str_repeat(',', $type->rank() - 1) . ']';
    }

    private function nameOf(NameOfExpr $e): Emitted
    {
        $name = match (true) {
            $e->expr instanceof NameExpr => $e->expr->name,
            $e->expr instanceof MemberAccessExpr => $e->expr->name,
            $e->expr instanceof PredefinedTypeExpr => $e->expr->keyword,
            default => throw $this->error('SP8081', 'Expression does not have a name', $e),
        };
        if ($e->expr instanceof NameExpr) {
            $this->name($e->expr, 'nameof'); // validates that the name exists
        }

        return Emitted::value(PhpLiteral::string($name), Type::string());
    }

    /**
     * default(T): 0, 0.0, false, '\0'; an enum's member of value 0 (PHP enums hold only their members, so
     * an enum without one gives null); new T() for a struct of the runtime library (DateTime.MinValue,
     * TimeSpan.Zero); null for every other type, and for every nullable one (default(int?)).
     */
    private function defaultValue(?Type $type): Emitted
    {
        if ($type !== null && $type->nullable) {
            return Emitted::value('null', $type);
        }
        $symbol = $type !== null && $type->isClass() ? $this->symbolForType($type) : null;
        if ($type !== null && $symbol !== null && $symbol->isEnum() && $this->isIntBackedEnum($symbol)) {
            return Emitted::value($this->enumZero($symbol) ?? ($this->canHoldNumbers($symbol) ? $this->enumOf($type, '0') : $this->classRef($symbol->fqn) . '::tryFrom(0)'), $type);
        }
        if ($type !== null && $type->isTuple()) {
            return $this->newTuple('[' . implode(', ', array_map(fn(Type $t): string => $this->defaultValue($t)->code, $type->args)) . ']', $type);
        }
        if ($type !== null && $symbol !== null && $symbol->isStruct && $symbol->external) {
            // A runtime struct's default value: Guid.Empty, TimeSpan.Zero, DateTime.MinValue.
            foreach (['Empty', 'Zero', 'MinValue'] as $name) {
                $member = $symbol->members[$name] ?? null;
                // (Not ImmutableArray.Empty, a getter: default(ImmutableArray<int>) is the one without an array.)
                if ($member !== null && $member->isStatic && $member->kind === 'property' && !$member->isStaticAccessor) {
                    return Emitted::value($this->classRef($symbol->fqn) . '::$' . $name, $type);
                }
            }

            // default(KeyValuePair<string, int>): of its type arguments; default(ValueTask<int>) as new ValueTask<int>().
            $args = array_filter($symbol->constructorParams ?? [], static fn(ParameterSymbol $p): bool => !$p->optional) !== []
                ? implode(', ', array_map(fn(Type $arg): string => $this->defaultValue($arg)->code, $type->args))
                : '';
            foreach ($args === '' ? $symbol->constructors : [] as $constructor) {
                if ($constructor->params === [] && $constructor->defaultOf !== null) {
                    $args = $this->typeDefault($constructor, $symbol->substitutionFor($type), '');
                }
            }

            return Emitted::value('new ' . $this->classRef($symbol->fqn) . "($args)", $type);
        }
        if ($type !== null && $symbol !== null && $symbol->isStruct && !$symbol->external) {
            // default(Point) of a struct: every field at its default, no constructor run.
            return Emitted::value($this->runtime('Op') . '::defaultStruct(' . $this->classRef($symbol->fqn) . '::class)', $type);
        }

        return match ($type?->kind) {
            'int' => Emitted::value('0', Type::int()),
            'float' => Emitted::value('0.0', Type::float()),
            'bool' => Emitted::value('false', Type::bool()),
            'char' => Emitted::value('"\\0"', Type::char()),
            default => Emitted::value('null', $type?->withNullable() ?? Type::null()),
        };
    }

    /**
     * Lets the enums that a value of $type holds hold numbers that no member has, as JsonSerializer.Deserialize<T>
     * reads them: an enum's, those of its elements, and those of the properties and fields of a class of the program
     * (and of theirs); every enum of the program when the type is not known (object, a type parameter).
     *
     * @param array<string, true> $seen the classes already looked into
     */
    private function holdNumbersIn(Type $type, array &$seen = []): void
    {
        $type = $type->withNullable(false);
        if ($type->isUnknown() || $type->kind === 'typeparam') {
            foreach ($this->symbols->projectTypes() as $symbol) {
                if ($this->canHoldNumbers($symbol)) {
                    $symbol->holdsNumbers = true;
                }
            }

            return;
        }
        foreach ($type->args as $argument) {
            $this->holdNumbersIn($argument, $seen);
        }
        $symbol = $type->isClass() ? $this->symbolForType($type) : null;
        if ($symbol === null || isset($seen[$symbol->fqn])) {
            return;
        }
        $seen[$symbol->fqn] = true;
        if ($this->canHoldNumbers($symbol)) {
            $symbol->holdsNumbers = true;
        }
        if ($symbol->external || $symbol->isEnum()) {
            return;
        }
        $map = $symbol->substitutionFor($type);
        for ($class = $symbol; $class !== null; $class = $class->baseClass !== null ? $this->symbols->find($class->baseClass) : null) {
            foreach ($class->members as $member) {
                if ($member->isValue() && !$member->isStatic) {
                    $this->holdNumbersIn($member->type->substitute($map), $seen);
                }
            }
        }
    }

    /**
     * An enum of the program that is a PHP enum: C# lets it hold numbers that no member has, which are EnumNumbers
     * (not a [Flags] enum, a class that holds any number, nor an enum of a library).
     */
    private function canHoldNumbers(?TypeSymbol $symbol): bool
    {
        return $symbol !== null && $symbol->isEnum() && !$symbol->external && !$symbol->isFlags;
    }

    /**
     * The value of an enum of a number ($number: the PHP code of an int): its member (`Color::from($n)`), or for an
     * enum of the program, which holds any number as in C#, the member or the number (`EnumNumber::of(Color::class,
     * $n)`), which makes the enum's type `Color|EnumNumber` (see EnumNumbers). A constant that a member has gives it.
     */
    private function enumOf(Type $enum, string $number): string
    {
        $symbol = $this->symbolForType($enum->withNullable(false));
        $class = $this->classRef((string) $enum->class);
        if ($symbol === null || !$this->canHoldNumbers($symbol)) {
            return "$class::from($number)";
        }
        if (preg_match('/^-?\d+$/', $number) === 1) {
            foreach ($this->declarator->declarationOf($symbol)->enumMembers ?? [] as $member) {
                if ($this->enumMemberValue($symbol, $member->name) === (int) $number) {
                    return "$class::from($number)";
                }
            }
        }
        $symbol->holdsNumbers = true;

        return $this->runtime('EnumNumber') . "::of($class::class, $number)";
    }

    /**
     * The member of value 0 of an enum that is a PHP enum, which C# gives a field, an array item and default(T) of
     * the enum: Color::Red (a constant expression); null when it has none, or is a class (a [Flags] enum).
     */
    private function enumZero(TypeSymbol $enum): ?string
    {
        if ($enum->isFlags || !$enum->isEnum()) {
            return null;
        }
        if (!$enum->external) {
            foreach ($this->declarator->declarationOf($enum)->enumMembers ?? [] as $member) {
                if ($this->enumMemberValue($enum, $member->name) === 0) {
                    return $this->classRef($enum->fqn) . '::' . $member->name;
                }
            }

            return null;
        }
        $zero = null;
        if ($this->isIntBackedEnum($enum) && enum_exists($enum->fqn)) {
            foreach ((new \ReflectionEnum($enum->fqn))->getCases() as $case) {
                $zero ??= $case instanceof \ReflectionEnumBackedCase && $case->getBackingValue() === 0 ? $case->getName() : null;
            }
        }

        return $zero !== null ? $this->classRef($enum->fqn) . '::' . $zero : null;
    }

    /**
     * Project enums compile to int-backed PHP enums, or classes whose values are numbers (as the runtime library's
     * RegexOptions and HttpStatusCode); a PHP library's enum may be backed by strings, or not at all.
     */
    private function isIntBackedEnum(TypeSymbol $symbol): bool
    {
        if (!$symbol->external || $symbol->isFlags) {
            return true;
        }

        return enum_exists($symbol->fqn) && (string) (new \ReflectionEnum($symbol->fqn))->getBackingType() === 'int';
    }
}
