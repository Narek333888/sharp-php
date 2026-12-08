<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen;

use SharpPhp\Semantics\Type;

/**
 * State of the method/accessor/lambda body being emitted.
 */
final class FunctionContext
{
    /** @var list<'loop'|'switch'> */
    public array $breakables = [];

    /** @var list<int> for each finally block around the current statement, how many loops and switches are outside it */
    public array $finallyBlocks = [];

    /** @var list<string> catch variables, innermost last (for "throw;") */
    public array $catchVariables = [];

    /** @var list<string> out parameters, which must be assigned before the method returns */
    public array $outParams = [];

    /** The documentation of the member being compiled. */
    public ?string $doc = null;

    /** @var list<string> the labels goto may name */
    public array $labels = [];

    /** The method being compiled. */
    public ?\SharpPhp\Semantics\MemberSymbol $member = null;

    private int $lastSwitch = 0;

    public function nextSwitch(): int
    {
        return ++$this->lastSwitch;
    }

    /** @var array{0: string, 1: Type}|null what "field" is in a property's accessor */
    public ?array $backingField = null;

    /** @var list<array{id: int, sections: list<\SharpPhp\Syntax\SwitchSection>}> the switches around, for goto case */
    public array $switches = [];

    /** @var list<Type> what the return statements return, for a lambda whose result they tell */
    public array $returned = [];

    private int $temp = 0;

    /** An async method or lambda: await may be used, returnType is the T of Task<T> (void for Task). */
    public bool $isAsync = false;

    /** The member being compiled ([CallerMemberName]): "Save", ".ctor", "<Main>$"; lambdas take their method's. */
    public ?string $memberName = null;

    /**
     * The variables and parameters this method (not a lambda) assigns after their declaration,
     * lambdas included: a lambda captures them by reference, so it sees later changes as in C#.
     * Null when the body was not analysed (then only the variables a lambda writes are by reference).
     *
     * @var array<string, true>|null
     */
    public ?array $reassigned = null;

    /** @var array<string, true> the names used inside the method's lambdas */
    public array $capturedByLambdas = [];

    /** Values returned go to PHP code as PHP arrays (MemberSymbol::$phpArrayOf: Laravel's rules()). */
    public bool $toPhpArray = false;

    /** The local function this method was compiled from (see Parser::tryParseLocalFunction()). */
    public ?\SharpPhp\Syntax\MethodDecl $localFunction = null;

    /**
     * The types of arguments that EmitsRuntimeCalls::callWithCulture() looked at, by spl_object_id() of the argument:
     * a call in an argument is looked at again by each call that holds it. Kept here, a lambda's parameters keep
     * their types for as long as the lambda's context lives (each delegate tried gets a new one).
     *
     * @var array<int, Type>
     */
    public array $argumentTypes = [];

    /**
     * What overload resolution found each argument to be, on its own, by the argument's node and modifier: found once
     * in the function, as a call in an argument is resolved again by each call that holds it (Math.Max(1, Math.Max(2,
     * ...)) took 2^n). An argument that does not compile keeps its error.
     *
     * @var array<string, Emitted|\SharpPhp\Compiler\CompileError|null>
     */
    public array $argumentValues = [];

    /**
     * @param array<string, Type> $typeParams
     */
    public function __construct(
        public readonly bool $isStatic,
        public readonly Type $returnType,
        public readonly array $typeParams = [],
        public readonly ?FunctionContext $parent = null,
        /** Instance or static constructor: readonly members of the class may be assigned. */
        public readonly bool $isConstructor = false,
    ) {}

    public function root(): self
    {
        $root = $this;
        while ($root->parent !== null) {
            $root = $root->parent;
        }

        return $root;
    }

    public function temp(string $hint = 't'): string
    {
        $root = $this->root();

        return '$__' . $hint . ++$root->temp;
    }
}
