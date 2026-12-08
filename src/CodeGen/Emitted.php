<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen;

use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;

/**
 * Result of emitting an expression: PHP code, its static type and precedence.
 *
 * kind:
 *  - value      a regular PHP expression
 *  - type       a class reference ($code is the class name as it should be written)
 *  - namespace  a namespace prefix of a qualified name ($namespace is dotted)
 *  - base       the "base" keyword
 *  - method     a method group; $code is the receiver prefix ("$this->", "self::", "Foo::")
 *  - function   a global PHP function ($code is the function name)
 */
final class Emitted
{
    /**
     * A storage location whose code can be evaluated again: a variable or a static property, then any
     * property and element accesses, with indexes made of names, numbers and arithmetic. No ++ or --
     * anywhere, as those change a variable each time the code runs.
     */
    private const string REPEATABLE_PATH = '/^(?!.*(?:\+\+|--))
        (?: \$[A-Za-z_\x80-\xff][\w\x80-\xff]*                # $local, $this
          | [\w\\\\]+::\$[A-Za-z_\x80-\xff][\w\x80-\xff]* )   # self::$field, \App\Config::$field
        (?: ->[A-Za-z_\x80-\xff][\w\x80-\xff]*                # ->property
          | \[[\w\x80-\xff$ +*\/%-]+\] )*                     # [$i], [0], [$i + 1]
    $/x';

    public function __construct(
        public readonly string $code,
        public readonly Type $type,
        public readonly int $prec = Prec::ATOM,
        public readonly string $kind = 'value',
        public readonly ?TypeSymbol $symbol = null,
        public readonly ?MemberSymbol $member = null,
        public readonly ?string $namespace = null,
        /** For values: name of the local variable this expression is, if any. */
        public readonly ?string $local = null,
        /** For int literals their value; for char literals the character's code ('A' => 65). */
        public readonly ?int $intValue = null,
        /** For what is assigned by calling a method (a static property with accessors, an indexer): the call up to the value, "self::setTotal(". */
        public readonly ?string $setter = null,
        /** For a C# array that the code makes from a PHP array: that PHP array, for what only reads it. */
        public readonly ?string $items = null,
    ) {}

    /**
     * Integer arithmetic before C#'s wrap, for a larger expression to wrap once: the code without the wrap, the bits
     * its value may take (an int's), and for a long the code that is exact when PHP's result is a float.
     *
     * @var array{0: Emitted, 1: int, 2: ?string}|null
     */
    public ?array $lazy = null;

    /**
     * A value that is never null: the result of a runtime method that does not return null (list.Select(...),
     * dictionary.Keys), which a check of a method's argument for null leaves out (EmitsArguments::mayBeNull()).
     */
    public bool $notNull = false;

    /**
     * A method used as a value (a method group, "F" of "Func<int> f = F"): the method meant, for C#'s checks of what it
     * converts to (CS0123, CS0407, CS0428), and how many methods it may mean (CS8917 for "var f = F" of several).
     */
    public ?MemberSymbol $group = null;

    public int $overloads = 1;

    public static function value(string $code, Type $type, int $prec = Prec::ATOM, ?string $local = null): self
    {
        return new self($code, $type, $prec, 'value', null, null, null, $local);
    }

    public function isValue(): bool
    {
        return $this->kind === 'value';
    }

    /** True when evaluating the code twice is harmless (a variable or $this->prop). */
    public function isSimple(): bool
    {
        return $this->kind === 'value'
            && preg_match('/^\$[A-Za-z_\x80-\xff][\w\x80-\xff]*(->[A-Za-z_\x80-\xff][\w\x80-\xff]*)?$/', $this->code) === 1;
    }

    /**
     * True when the code is a storage location that can be evaluated again without side effects
     * ($a, self::$a, $this->a->b, $grid[$i + 1]), so that it can be repeated where it must be the same
     * place: $a[Op::index($a, $i)] = ... checks the bounds of the very array that is written to.
     *
     * Wider than isSimple(), which decides where repeating the code is cheaper than a temporary
     * variable; a write cannot go through a temporary, as it would change a copy of the array.
     */
    public function isRepeatablePath(): bool
    {
        return $this->kind === 'value' && preg_match(self::REPEATABLE_PATH, $this->code) === 1;
    }
}
