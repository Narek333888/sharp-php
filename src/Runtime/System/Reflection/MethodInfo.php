<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Reflection;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Type;

/**
 * System.Reflection.MethodInfo: a method of a type, which calls it by name; its parameters and return type are C#'s
 * when the program uses reflection (the compiler records them), else what PHP's types say.
 */
class MethodInfo extends MemberInfo
{
    /**
     * @param array{0: string, 1: string, 2: list<array{0: string, 1: string, 2: string}>}|null $signature the C# name,
     *        return type and parameters (name, type, modifier) the compiler recorded
     */
    public function __construct(string $name, Type $declaringType, private readonly string $phpName, public readonly bool $IsStatic, private readonly ?array $signature = null)
    {
        parent::__construct($name, $declaringType);
    }

    public bool $IsPublic {
        get => true;
    }

    public bool $IsPrivate {
        get => false;
    }

    public bool $IsAbstract {
        get => $this->php()?->isAbstract() ?? false;
    }

    public bool $IsVirtual {
        get => !$this->IsStatic && !($this->php()?->isFinal() ?? true);
    }

    public bool $IsFinal {
        get => $this->php()?->isFinal() ?? true;
    }

    public bool $IsGenericMethod {
        get => false;
    }

    public bool $IsConstructor {
        get => false;
    }

    public bool $IsSpecialName {
        get => str_starts_with($this->Name, 'get_') || str_starts_with($this->Name, 'set_');
    }

    /** The type it returns (System.Void for none). */
    public Type $ReturnType {
        get => $this->signature !== null ? Type::fromSpec($this->signature[1]) : Type::fromPhpType($this->php()?->getReturnType());
    }

    /** Its return value as a parameter (Position -1). */
    public ParameterInfo $ReturnParameter {
        get => new ParameterInfo(null, -1, false, $this->ReturnType, member: $this);
    }

    public function memberType(): MemberTypes
    {
        return MemberTypes::from(MemberTypes::Method);
    }

    /**
     * The parameters.
     *
     * @return Array_<ParameterInfo>
     * @sharp-return ParameterInfo[]
     */
    public function getParameters(): Array_
    {
        $parameters = [];
        $declared = $this->signature[2] ?? null;
        $php = $this->php();
        foreach ($php !== null ? $php->getParameters() : [] as $i => $parameter) {
            if (str_starts_with($parameter->getName(), 'type') && $parameter->isOptional() && !isset($declared[$i])) {
                continue; // the type of a generic method's type parameter, which the compiler passes
            }
            [$name, $spec, $modifier] = $declared[$i] ?? [$parameter->getName(), null, $parameter->isPassedByReference() ? 'ref' : ($parameter->isVariadic() ? 'params' : '')];
            $type = $spec !== null ? Type::fromSpec($spec) : Type::fromPhpType($parameter->getType());
            $hasDefault = $parameter->isDefaultValueAvailable();
            $parameters[] = new ParameterInfo($name, count($parameters), $parameter->isOptional() && $modifier !== 'params', $type, $modifier, $hasDefault, $hasDefault ? $parameter->getDefaultValue() : null, $this);
        }

        return new Array_($parameters, ParameterInfo::class);
    }

    /**
     * Calls it on the object (null for a static method) with the arguments.
     *
     * @param Array_<mixed>|null $parameters
     * @sharp-param object[] $parameters
     */
    public function invoke(?object $obj, ?Array_ $parameters = null): mixed
    {
        $arguments = $parameters->items ?? [];
        $php = $this->php() ?? throw new TargetException();
        try {
            return $this->IsStatic ? $php->invoke(null, ...$arguments) : $php->invoke($obj ?? throw new TargetException('Non-static method requires a target.'), ...$arguments);
        } catch (\ArgumentCountError) {
            throw new TargetParameterCountException('Parameter count mismatch.');
        }
    }

    /** A delegate that calls it (on $target, for an instance method). */
    public function createDelegate(?Type $delegateType = null, ?object $target = null): \Closure
    {
        $php = $this->php() ?? throw new TargetException();
        if ($this->IsStatic) {
            return $php->getClosure(null);
        }

        return $php->getClosure($target ?? throw new \SharpPhp\Runtime\System\ArgumentException('Delegate to an instance method cannot have null \'this\'.'));
    }

    /** The method it overrides first declared it: itself here. */
    public function getBaseDefinition(): self
    {
        return $this;
    }

    /**
     * Its type arguments: none, as a method here is not generic at run time.
     *
     * @return Array_<Type>
     * @sharp-return Type[]
     */
    public function getGenericArguments(): Array_
    {
        return new Array_([], Type::class);
    }

    /**
     * @param Type ...$typeArguments
     * @sharp-null-params methodInstantiation
     */
    public function makeGenericMethod(Type ...$typeArguments): self
    {
        return $this;
    }

    /** "Int64 Add(Int32, Int64, System.String)", as .NET writes a method. */
    public function toString(): string
    {
        // Primitive types by their short names, the others by their full ones, as .NET writes them.
        $primitive = ['Boolean', 'Byte', 'SByte', 'Int16', 'UInt16', 'Int32', 'UInt32', 'Int64', 'UInt64', 'Char', 'Double', 'Single', 'IntPtr', 'UIntPtr', 'Void'];
        $name = static fn(Type $t): string => $t->Namespace === 'System' && in_array(rtrim($t->Name, '[]&'), $primitive, true) ? $t->Name : $t->FullName;
        $parameters = array_map(static fn(ParameterInfo $p): string => $name($p->ParameterType), $this->getParameters()->items);

        return $name($this->ReturnType) . ' ' . $this->Name . '(' . implode(', ', $parameters) . ')';
    }

    protected function phpAttributes(): array
    {
        return $this->php()?->getAttributes() ?? [];
    }

    private function php(): ?\ReflectionMethod
    {
        $class = $this->DeclaringType->phpClass();

        return $class !== null && method_exists($class, $this->phpName) ? new \ReflectionMethod($class, $this->phpName) : null;
    }
}
