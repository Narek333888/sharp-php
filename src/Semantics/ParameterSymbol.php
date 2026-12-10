<?php

declare(strict_types=1);

namespace SharpPhp\Semantics;

/**
 * A parameter of a method or constructor: name, type, modifier (ref, out, params) and whether it may be omitted.
 */
final class ParameterSymbol
{
    public function __construct(
        public readonly string $name,
        public readonly Type $type,
        public readonly ?string $modifier = null,
        public readonly bool $optional = false,
        /** Takes a number: a char argument is passed as its code (int|float in PHP, or "@sharp-char-as-int $name"). */
        public readonly bool $numeric = false,
        /** @var array{0: string, 1: ?string}|null see Parameter::$callerInfo */
        public readonly ?array $callerInfo = null,
        /**
         * "@sharp-typed-numbers $name": the method writes the argument as text, which for a double, float
         * or decimal depends on its C# type: it gets the number's text, or, for a params parameter
         * (composite format arguments, which "{0:F2}" formats), the number with its type (a TypedNumber).
         * 'elements': also the elements of a sequence, as text (string.Join, string.Concat). 'format': a
         * composite format argument that is no params parameter (arg0 of .NET's Console.WriteLine(string format,
         * object? arg0)), which gets the number with its type too; "@sharp-typed-numbers $value boxed" asks for that
         * for a value the method writes in a culture of its own (a TextWriter's FormatProvider).
         *
         * @var 'value'|'elements'|'format'|null
         */
        public readonly ?string $typedNumbers = null,
        /** A runtime method's parameter that takes the PHP array in a C# array ('null': null for a null array, "@sharp-null-array"). */
        public readonly bool|string $rawArray = false,
        /** The PHP name of a runtime method's parameter, where the C# overload calls it otherwise. */
        public readonly ?string $phpName = null,
        /**
         * A parameter of a runtime method's C# overload in place of the PHP method's variadic one (arg0 of
         * Console.WriteLine(string format, object? arg0) of writeLine($value, ...$args)): PHP cannot pass it by name.
         */
        public readonly bool $phpVariadic = false,
    ) {}

    /** The default value as C# writes it ("null", "1", "\" \""), for editors; null when it is not known. */
    public ?string $defaultText = null;

    /**
     * A runtime method's params parameter: what .NET's method does with a null array ("@sharp-null-params"), by the
     * C# type of the array ("string[]"; "IEnumerable" for a sequence passed alone, see EmitsArguments::sequenceRule()) or
     * for any (null): the name of the parameter of its ArgumentNullException
     * ("value"), or the PHP array of the elements it takes instead ("[]", "[null, null]"). None: an
     * ArgumentNullException of the parameter's name.
     *
     * @var list<array{0: ?string, 1: string}>
     */
    public array $ifNullArray = [];

    /** A runtime method's parameter that .NET's method does not take null for ("@sharp-not-null"), see Op::notNull(). */
    public bool $notNull = false;

    /**
     * "int, out string" for a parameter list, as C#'s messages show it.
     *
     * @param list<ParameterSymbol> $params
     * @param array<string, Type> $subst the type arguments of the type parameters in them
     */
    public static function describeTypes(array $params, array $subst = []): string
    {
        // (Without the "this" of an extension method's receiver, as C# shows a method in its messages.)
        return implode(', ', array_map(static fn(self $p): string => ($p->modifier !== null && $p->modifier !== 'this' ? $p->modifier . ' ' : '') . $p->type->substitute($subst)->display(), $params));
    }
}
