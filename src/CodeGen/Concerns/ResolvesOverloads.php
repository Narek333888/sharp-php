<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\Scope;
use SharpPhp\Compiler\CompileError;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\NodeFinder;
use SharpPhp\Syntax\UnaryExpr;
use SharpPhp\Syntax\ThrowStmt;
use SharpPhp\Syntax\ThrowExpr;
use SharpPhp\Syntax\ReturnStmt;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\Block;
use SharpPhp\Syntax\AwaitExpr;
use SharpPhp\Syntax\AssignExpr;
use SharpPhp\Syntax\CollectionExpr;
use SharpPhp\Syntax\DeclarationExpr;
use SharpPhp\Syntax\DefaultExpr;
use SharpPhp\Syntax\LambdaExpr;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\NewExpr;
use SharpPhp\Syntax\Node;

/**
 * C#'s overload resolution: of the methods of a name that the arguments fit, the one whose parameters fit them best.
 */
trait ResolvesOverloads
{
    /**
     * The overload of $member that a call with these arguments means.
     *
     * @param list<Argument> $args
     * @param list<mixed> $typeArgs explicit type arguments
     * @param array<string, Type> $subst the type parameters of the receiver's class
     */
    private function overload(MemberSymbol $member, array $args, ?TypeSymbol $in, array $typeArgs, array $subst, Node $at): MemberSymbol
    {
        if ($member->owner->external && $member->overloads === []) {
            return $member;
        }
        $candidates = $this->signatures->methods($in !== null && $this->symbols->isSubtypeOf($in->fqn, $member->owner->fqn) ? $in : $member->owner, $member->name);
        if (count($candidates) < 2) {
            return $member;
        }

        return $this->bestOverload($candidates, $args, count($typeArgs), $subst, $member->name, $at);
    }

    /**
     * @param non-empty-list<MemberSymbol> $candidates
     * @param list<Argument> $args
     * @param array<string, Type> $subst
     * @param int $skip leading parameters that are not arguments (an extension method's receiver)
     * @param ?Type $receiver what the receiver of an extension method is, from which its type parameters are inferred
     */
    private function bestOverload(array $candidates, array $args, int $typeArgs, array $subst, string $name, Node $at, int $skip = 0, ?Type $receiver = null): MemberSymbol
    {
        // The runtime library's overloads differ in shape mostly: one that fits needs no look at the arguments' types.
        if ($candidates[0]->owner->external) {
            $fitting = array_values(array_filter($candidates, fn(MemberSymbol $m): bool => $this->shapeFits($m, $args, $skip)));
            if (count($fitting) === 1) {
                return $fitting[0];
            }
            $candidates = $fitting !== [] ? $fitting : $candidates;
        }
        /** @var list<Emitted|null> $values */
        $values = [];
        $failed = null;
        $failedArg = null;
        foreach ($args as $arg) {
            try {
                $values[] = $this->argumentValueOnce($arg);
            } catch (CompileError $error) {
                $failed ??= $error;
                $failedArg ??= $arg;
                $values[] = null;
            }
        }
        // A dynamic argument (not object): C# binds the call at run time, which the PHP method does with the value: the
        // method of the first overload that the other arguments fit (string.Format(format, d) is not Format(provider,
        // format, args)).
        $dynamicCall = $candidates[0]->dynamic !== null && array_filter($values, static fn(?Emitted $v): bool => $v !== null && $v->type->kind === 'mixed' && !$v->type->isObject()) !== [];
        $applicable = [];
        $countFits = null;
        foreach ($candidates as $candidate) {
            if ($typeArgs > 0 && count($candidate->typeParams) !== $typeArgs) {
                continue;
            }
            foreach ([false, true] as $expanded) {
                $params = $this->parametersFor($candidate, $args, $expanded, $skip);
                if ($params === null) {
                    continue;
                }
                $countFits ??= $candidate;
                $fits = true;
                $types = [];
                $known = $subst;
                if ($receiver !== null && isset($candidate->params[0])) {
                    $this->inferTypeArguments($candidate->params[0]->type, $receiver, $candidate->typeParams, $known);
                }
                foreach ($args as $i => $arg) {
                    $types[$i] = $params[$i][1]->substitute($known);
                    $fits = $fits && $this->argumentFits($arg, $values[$i], $params[$i][0], $types[$i], $candidate);
                }
                if ($fits) {
                    $applicable[] = ['member' => $candidate, 'params' => $types, 'expanded' => $expanded, 'defaults' => count($candidate->params) - $skip - count($args)];
                    break;
                }
            }
        }
        if ($dynamicCall) {
            foreach ($applicable as $a) {
                if ($a['member']->dynamic !== null) {
                    return $a['member']->dynamic;
                }
            }

            return $candidates[0]->dynamic ?? $candidates[0];
        }
        if ($applicable === []) {
            if ($countFits !== null) {
                return $countFits; // the call reports what does not fit (CS1503)
            }
            // Math.Max(a: 1, b: 2): a name that no overload's parameter has (CS1739).
            foreach ($args as $arg) {
                if ($arg->name !== null && array_filter($candidates, static fn(MemberSymbol $m): bool => array_filter($m->params, static fn(ParameterSymbol $p): bool => $p->name === $arg->name) !== []) === []) {
                    throw $failed ?? $this->error('SP1739', "The best overload for '$name' does not have a parameter named '{$arg->name}'", $arg);
                }
            }
            throw $failed ?? $this->error('SP1501', "No overload for method '$name' takes " . count($args) . ' arguments', $at);
        }
        // Methods of a derived class win over those of its bases.
        $derived = array_filter($applicable, fn(array $a): bool => array_filter($applicable, fn(array $b): bool => $b['member']->owner !== $a['member']->owner
            && !$b['member']->owner->isInterface() && $this->symbols->isSubtypeOf($b['member']->owner->fqn, $a['member']->owner->fqn)) === []);
        $applicable = array_values($derived !== [] ? $derived : $applicable);

        foreach ($applicable as $i => $a) {
            $best = true;
            foreach ($applicable as $j => $b) {
                $best = $best && ($i === $j || $this->betterOverload($a, $b, $args, $values));
            }
            if ($best) {
                return $a['member'];
            }
        }

        // C# names the first two of those that no other one is better than: Math.Sign(5ul) is Sign(decimal) or
        // Sign(float), Sign(double) being worse than Sign(float).
        $unbeaten = array_values(array_filter($applicable, function (array $a) use ($applicable, $args, $values): bool {
            foreach ($applicable as $b) {
                if ($b !== $a && $this->betterOverload($b, $a, $args, $values)) {
                    return false;
                }
            }

            return true;
        }));
        [$first, $second] = count($unbeaten) >= 2 ? $unbeaten : $applicable;
        // An argument in error itself: its error, from the argument emitted in earnest, so the editor's model has
        // what is in it (the call in Console.WriteLine(title.PadLeft(|).
        if ($failedArg !== null) {
            $this->argumentValue($failedArg);
        }

        throw $failed ?? $this->error('SP0121', "The call is ambiguous between the following methods or properties: '{$first['member']->displayName()}' and '{$second['member']->displayName()}'", $at);
    }

    /**
     * Whether the arguments of a call may be those of the overload, as far as they show without their types: their
     * number and names, ref and out, and the lambdas, with their parameters, where it takes delegates.
     *
     * @param list<Argument> $args
     */
    private function shapeFits(MemberSymbol $candidate, array $args, int $skip): bool
    {
        foreach ([false, true] as $expanded) {
            $params = $this->parametersFor($candidate, $args, $expanded, $skip);
            $fits = $params !== null;
            foreach ($params ?? [] as $i => [$param, $type]) {
                $value = $args[$i]->value;
                $byReference = in_array($param->modifier, ['ref', 'out'], true) ? $param->modifier : null;
                $fits = $fits && $byReference === (in_array($args[$i]->modifier, ['ref', 'out'], true) ? $args[$i]->modifier : null);
                if ($value instanceof LambdaExpr) {
                    $fits = $fits && ($type->isUnknown() || ($type->kind === 'closure' && ($type->args === [] || $value->anyParameters || count($type->args) - 1 === count($value->params))));
                } elseif ($value instanceof LiteralExpr && $value->kind !== 'null') {
                    $fits = $fits && $type->kind !== 'closure';
                }
            }
            if ($fits) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{member: MemberSymbol, params: array<int, Type>, expanded: bool, defaults: int} $a
     * @param array{member: MemberSymbol, params: array<int, Type>, expanded: bool, defaults: int} $b
     * @param list<Argument> $args
     * @param list<Emitted|null> $values
     */
    private function betterOverload(array $a, array $b, array $args, array $values): bool
    {
        $better = false;
        foreach ($a['params'] as $i => $param) {
            $other = $b['params'][$i];
            $value = $args[$i]->value;
            $comparison = $value instanceof LambdaExpr
                ? $this->betterDelegate($value, $param, $other)
                : $this->betterConversion(isset($values[$i]) ? $values[$i]->type : null, $param, $other);
            if ($comparison < 0) {
                return false;
            }
            $better = $better || $comparison > 0;
        }
        if ($better) {
            return true;
        }
        // Equally good arguments: not generic, not params, no defaults used, more specific.
        $generic = count($a['member']->typeParams) <=> count($b['member']->typeParams);
        if ($generic !== 0) {
            return $generic < 0;
        }
        if ($a['expanded'] !== $b['expanded']) {
            return !$a['expanded'];
        }
        if ($a['defaults'] !== $b['defaults']) {
            return $a['defaults'] < $b['defaults'];
        }
        // F(1, 2) of F(params ReadOnlySpan<int>) and F(params int[]), both expanded: the better params collection (C# 13).
        $last = static fn(MemberSymbol $m): ?Type => $m->params !== [] ? $m->params[array_key_last($m->params)]->type : null;
        $p = $last($a['member']);
        $q = $last($b['member']);

        return $a['expanded'] && $p !== null && $q !== null && $this->betterCollection($p, $q) > 0;
    }

    /**
     * C#'s better conversion target of two params collections: ReadOnlySpan<T> over Span<T>, a span over an array,
     * an array interface or a string, else the one that converts to the other. 1 for $p, -1 for $q, 0 for neither.
     */
    private function betterCollection(Type $p, Type $q): int
    {
        $span = fn(Type $t): ?string => $this->paramsSpan($t);
        $arrayLike = static fn(Type $t): bool => $t->isArray() || $t->kind === 'iterable' || $t->isString();
        if ($span($p) !== null || $span($q) !== null) {
            return match (true) {
                $span($p) === 'ReadOnlySpan' && $span($q) === 'Span', $span($p) !== null && $arrayLike($q) => 1,
                $span($q) === 'ReadOnlySpan' && $span($p) === 'Span', $span($q) !== null && $arrayLike($p) => -1,
                default => 0,
            };
        }
        $pq = $this->conversions->isImplicit($p, $q);
        $qp = $this->conversions->isImplicit($q, $p);

        return $pq === $qp ? 0 : ($pq ? 1 : -1);
    }

    /** 1 when an argument converts better to $a, -1 when to $b, 0 when neither. */
    private function betterConversion(?Type $type, Type $a, Type $b): int
    {
        $same = $this->signatures->identity($a) === $this->signatures->identity($b);
        if ($same) {
            return 0;
        }
        if ($type !== null) {
            // A PHP number of no known size (of PHP code, or a runtime method's int) is taken for an int or a double:
            // BitConverter.GetBytes(list.Count) is GetBytes(int), not GetBytes(short).
            if ($type->isInt() && $type->integralName() === Type::UNSIZED) {
                $type = Type::int()->withNullable($type->nullable);
            } elseif ($type->isFloat() && $type->floatingName() === Type::UNSIZED) {
                $type = Type::float()->withNullable($type->nullable);
            }
            $identity = $this->signatures->identity($type);
            $exact = ($identity === $this->signatures->identity($a) ? 1 : 0) - ($identity === $this->signatures->identity($b) ? 1 : 0);
            if ($exact !== 0) {
                return $exact;
            }
        }
        $ab = $this->conversions->isImplicit($a, $b);
        $ba = $this->conversions->isImplicit($b, $a);
        // Arrays of reference types are covariant: a string[] converts to an object[], so the one whose elements are the
        // better target is (string.Join(",", null) is Join(string, params string[])).
        if ($a->isArray() && $b->isArray() && $a->rank() === $b->rank() && !$this->isValueType($a->element()) && !$this->isValueType($b->element())) {
            $elements = $this->betterConversion(null, $a->element(), $b->element());
            if ($elements !== 0) {
                return $elements;
            }
        }
        if ($a->isUnknown() !== $b->isUnknown()) {
            return $a->isUnknown() ? -1 : 1; // anything is better than object
        }
        if ($ab !== $ba) {
            return $ab ? 1 : -1;
        }
        // int over uint, long over ulong.
        if ($a->isInt() && $b->isInt()) {
            $unsigned = ['byte', 'ushort', 'uint', 'ulong'];

            return (in_array($b->integralName(), $unsigned, true) ? 1 : 0) - (in_array($a->integralName(), $unsigned, true) ? 1 : 0);
        }

        return 0;
    }

    /**
     * The parameter of each argument and its type, or null when the arguments' number or names do not fit.
     *
     * @param list<Argument> $args
     * @return array<int, array{0: ParameterSymbol, 1: Type}>|null
     */
    private function parametersFor(MemberSymbol $method, array $args, bool $expanded, int $skip): ?array
    {
        $params = array_slice($method->params, $skip);
        $last = $params !== [] ? $params[array_key_last($params)] : null;
        $hasParams = $last?->modifier === 'params';
        if ($expanded && !$hasParams) {
            return null;
        }
        $result = [];
        $given = [];
        foreach ($args as $i => $arg) {
            $index = null;
            if ($arg->name !== null) {
                foreach ($params as $j => $param) {
                    if ($param->name === $arg->name) {
                        $index = $j;
                    }
                }
                if ($index === null) {
                    return null;
                }
            } else {
                $index = $expanded && $i >= count($params) - 1 ? count($params) - 1 : $i;
            }
            $param = $params[$index] ?? null;
            if ($param === null) {
                return null;
            }
            $given[$index] = true;
            $type = $param->type;
            if ($expanded && $param === $last) {
                $type = $this->elementTypeOf($type);
            }
            $result[$i] = [$param, $type];
        }
        foreach ($params as $j => $param) {
            if (!isset($given[$j]) && !$param->optional && !($expanded && $param === $last)) {
                return null;
            }
            if (!isset($given[$j]) && !$expanded && $param === $last && $hasParams) {
                return null; // F() of F(params int[] xs) is the expanded form
            }
        }

        return $result;
    }

    private function argumentFits(Argument $arg, ?Emitted $value, ParameterSymbol $param, Type $expected, MemberSymbol $method): bool
    {
        $type = $value?->type;
        $byReference = in_array($param->modifier, ['ref', 'out'], true) ? $param->modifier : null;
        if ($byReference !== (in_array($arg->modifier, ['ref', 'out'], true) ? $arg->modifier : null)) {
            return false;
        }
        if ($arg->value instanceof DeclarationExpr) {
            return $arg->value->type === null || $type === null || $this->signatures->identity($type) === $this->signatures->identity($expected);
        }
        if ($arg->value instanceof LambdaExpr) {
            return $this->lambdaFits($arg->value, $expected, $method);
        }
        if ($type === null) {
            // default, new(...), [1, 2]: take their type from the parameter.
            return match (true) {
                $arg->value instanceof CollectionExpr => in_array($expected->kind, ['array', 'iterable'], true) || $expected->isClass(),
                $arg->value instanceof NewExpr => $expected->isClass(),
                default => true,
            };
        }
        if ($type->isNull()) {
            return $expected->nullable || !$this->isValueType($expected);
        }
        if ($byReference !== null) {
            return $expected->kind === 'typeparam' || $this->signatures->identity($type) === $this->signatures->identity($expected);
        }
        if ($type->kind === 'closure' && $expected->kind === 'closure' && $type->args !== [] && count($type->args) < count($expected->args)) {
            return false; // a method (or a Func) with fewer parameters than the delegate
        }
        if ($this->mentions($expected, $method->typeParams)) {
            return $this->fitsGeneric($type, $expected);
        }
        // A value of an unconstrained type parameter converts to object only (and to a type parameter): Console.WriteLine(
        // item) of a T item is WriteLine(object?).
        if ($type->kind === 'typeparam' && $type->class === null && !$expected->isUnknown()) {
            return false;
        }

        if ($type->kind === 'closure' && $expected->kind === 'closure' && $value->kind === 'method') {
            return true;
        }
        // Arrays are covariant for reference types only: an int[] is no object[] (string.Concat(numbers) is
        // Concat<int>(IEnumerable<int>), string.Format("{0}", numbers) Format(string, object)).
        if ($type->isArray() && $expected->isArray() && !$type->isPhpArray() && $this->isValueType($type->element()) && !$this->isValueType($expected->element())) {
            return false;
        }

        return $this->conversions->isImplicit($type, $expected) || $this->constantFits($arg, $value, $expected);
    }

    /** @param list<string> $names */
    private function mentions(Type $type, array $names): bool
    {
        if ($type->kind === 'typeparam' && in_array($type->param, $names, true)) {
            return true;
        }
        foreach ($type->args as $arg) {
            if ($this->mentions($arg, $names)) {
                return true;
            }
        }

        return false;
    }

    /** Whether type parameters can be inferred: T from anything, List<T> from a List<int>. */
    private function fitsGeneric(Type $type, Type $expected): bool
    {
        if ($expected->kind === 'typeparam') {
            return true;
        }
        if ($expected->kind === 'iterable') {
            // System.Collections' IEnumerable and ArrayList are no IEnumerable<T> (string.Join(",", items) of one joins
            // its ToString()); a Stack<T>, a LINQ result, dict.Keys are.
            $symbol = $type->isClass() ? $this->symbols->symbolForType($type) : null;

            return (in_array($type->kind, ['array', 'iterable', 'string'], true) && !$type->isNonGeneric()) || $this->conversions->collectionName($type) !== null
                || ($symbol !== null && !$this->symbols->isNonGenericOnly($symbol) && $this->symbols->elementType($type) !== null);
        }
        if ($expected->kind === 'class') {
            return $type->kind === 'class' && $this->symbols->isSubtypeOf((string) $type->class, (string) $expected->class);
        }
        // T[] takes arrays of one dimension: an int[,] is not one (Array.Sort(Array) is its overload).
        if ($expected->isArray() && $type->isArray()) {
            return $type->rank() === $expected->rank();
        }

        return $type->kind === $expected->kind;
    }

    /** byte b parameter, argument 5: an int constant converts to a smaller type that holds it. */
    private function constantFits(Argument $arg, Emitted $value, Type $expected): bool
    {
        if (!$expected->isInt()) {
            return $expected->isClass() && $this->conversions->isEnum($expected) && $arg->value instanceof \SharpPhp\Syntax\LiteralExpr && $arg->value->value === 0;
        }
        [$min, $max] = Type::INTEGRAL_RANGES[$expected->withNullable(false)->integralName()] ?? [0, -1];
        // C#'s implicit constant conversions: of an int constant to a smaller type that holds it, of a long one to ulong.
        $source = $value->type->isInt() ? $value->type->integralName() : null;
        $converts = in_array($source, ['int', Type::UNSIZED], true) || ($source === 'long' && $expected->withNullable(false)->integralName() === 'ulong');

        return $converts && $value->intValue !== null && $value->intValue >= $min && $value->intValue <= $max;
    }

    /** argumentValue(), found once in a function (see FunctionContext::$argumentValues). */
    private function argumentValueOnce(Argument $arg): ?Emitted
    {
        if ($this->fn === null) {
            return $this->trial(fn(): ?Emitted => $this->argumentValue($arg));
        }
        $key = spl_object_id($arg->value) . ':' . ($arg->modifier ?? '');
        if (!array_key_exists($key, $this->fn->argumentValues)) {
            try {
                $this->fn->argumentValues[$key] = $this->trial(fn(): ?Emitted => $this->argumentValue($arg));
            } catch (CompileError $error) {
                $this->fn->argumentValues[$key] = $error;
            }
        }
        $value = $this->fn->argumentValues[$key];
        if ($value instanceof CompileError) {
            throw $value;
        }

        return $value;
    }

    /** An argument on its own: null when it takes its type from the parameter. */
    private function argumentValue(Argument $arg): ?Emitted
    {
        $value = $arg->value;
        if ($value instanceof LambdaExpr || $value instanceof CollectionExpr || ($value instanceof DefaultExpr && $value->type === null) || ($value instanceof NewExpr && $value->type === null)) {
            return null;
        }
        if ($value instanceof DeclarationExpr) {
            return $value->type !== null ? Emitted::value('', $this->resolveType($value->type)) : null;
        }
        if ($arg->modifier === 'out' || $arg->modifier === 'ref') {
            if ($value instanceof NameExpr && $value->name === '_' && $this->scope->lookup('_') === null) {
                return null;
            }

            return $this->place($value, reference: true);
        }

        return $this->expr($value);
    }

    /**
     * Emits something only to learn its type, leaving no trace.
     *
     * @template T
     * @param callable(): T $emit
     * @return T
     */
    private function trial(callable $emit): mixed
    {
        $flow = $this->flow->save();
        [$scope, $model, $hint] = [$this->scope, $this->model, $this->delegateHint];
        $this->scope = new Scope($scope);
        $this->model = null;
        $this->delegateHint = null;
        try {
            return $emit();
        } finally {
            [$this->scope, $this->model, $this->delegateHint] = [$scope, $model, $hint];
            $this->flow->restore($flow);
        }
    }

    /** Whether a lambda converts to a delegate: its parameters, and whether its body returns what the delegate does. */
    private function lambdaFits(LambdaExpr $lambda, Type $delegate, MemberSymbol $method): bool
    {
        if ($delegate->kind !== 'closure' || ($delegate->args === [] && !$delegate->isUnknown())) {
            return $delegate->kind === 'closure' || $delegate->isUnknown();
        }
        if ($delegate->isUnknown()) {
            return true;
        }
        $params = array_slice($delegate->args, 0, -1);
        if (!$lambda->anyParameters && count($params) !== count($lambda->params)) {
            return false;
        }
        foreach ($lambda->params as $i => $param) {
            if ($param->type !== null && $this->signatures->identity($this->resolveType($param->type)) !== $this->signatures->identity($params[$i])) {
                return false;
            }
        }
        $returns = $delegate->closureReturn();
        $isVoid = $returns->kind === 'void' || ($lambda->isAsync && $this->asyncResultType($returns)?->kind === 'void');
        if ($lambda->body instanceof Block) {
            $value = self::returnsValue($lambda->body);
            $ends = $value || NodeFinder::contains($lambda->body, static fn(Node $n): bool => $n instanceof ThrowStmt);
            if ($isVoid ? $value : !$ends && !$returns->isUnknown()) {
                return false;
            }
        } elseif ($isVoid && !self::isStatementExpression($lambda->body)) {
            return false;
        }
        if ($this->mentions($returns, $method->typeParams) || $returns->isUnknown()) {
            return $isVoid || $lambda->body instanceof Block || $this->lambdaResult($lambda, $delegate)?->kind !== 'void';
        }
        if ($isVoid) {
            return true;
        }
        $result = $this->lambdaResult($lambda, $delegate);
        if ($result === null || $result->kind === 'void') {
            return false;
        }
        $expected = $lambda->isAsync ? $this->asyncResultType($returns) : $returns;

        return $expected !== null && ($result->isUnknown() || ($result->isNull() ? $expected->nullable || !$this->isValueType($expected) : $this->conversions->isImplicit($result, $expected)));
    }

    /** What a lambda returns, given the parameters of $delegate; null when its body does not compile with them. */
    private function lambdaResult(LambdaExpr $lambda, Type $delegate): ?Type
    {
        $params = array_map(static fn(Type $t): Type => $t->kind === 'typeparam' ? Type::mixed() : $t, array_slice($delegate->args, 0, -1));
        try {
            if ($lambda->body instanceof Block) {
                // Its return statements are checked against the delegate's result.
                $returns = $delegate->closureReturn();
                $this->trial(fn(): Emitted => $this->lambda($lambda, Type::closure([...$params, $returns->kind === 'typeparam' ? Type::mixed() : $returns])));

                return Type::mixed();
            }
            $result = $this->trial(fn(): Emitted => $this->lambda($lambda, Type::closure([...$params, Type::mixed()])))->type->closureReturn();

            return $lambda->isAsync ? ($this->asyncResultType($result) ?? $result) : $result;
        } catch (CompileError) {
            return null;
        }
    }

    private static function returnsValue(Node $body): bool
    {
        return NodeFinder::contains($body, static fn(Node $n): bool => $n instanceof ReturnStmt && $n->value !== null, true);
    }

    private static function isStatementExpression(Node $e): bool
    {
        return $e instanceof InvocationExpr || $e instanceof AssignExpr || $e instanceof NewExpr || $e instanceof AwaitExpr
            || ($e instanceof UnaryExpr && in_array($e->operator, ['++', '--'], true)) || $e instanceof ThrowExpr;
    }

    /** 1 when a lambda converts better to the delegate $a: a result over none, then the better result. */
    private function betterDelegate(LambdaExpr $lambda, Type $a, Type $b): int
    {
        if ($a->kind !== 'closure' || $b->kind !== 'closure' || $a->args === [] || $b->args === []) {
            return $this->betterConversion(null, $a, $b);
        }
        $returnA = $a->closureReturn();
        $returnB = $b->closureReturn();
        foreach (array_slice($a->args, 0, -1) as $i => $param) {
            if (!isset($b->args[$i]) || $this->signatures->identity($param) !== $this->signatures->identity($b->args[$i])) {
                return 0;
            }
        }
        if (($returnA->kind === 'void') !== ($returnB->kind === 'void')) {
            return $returnA->kind === 'void' ? -1 : 1;
        }
        if ($lambda->isAsync) {
            $returnA = $this->asyncResultType($returnA) ?? $returnA;
            $returnB = $this->asyncResultType($returnB) ?? $returnB;
            if (($returnA->kind === 'void') !== ($returnB->kind === 'void')) {
                return $returnA->kind === 'void' ? -1 : 1;
            }
        }
        $result = $this->lambdaResult($lambda, $a);

        return $this->betterConversion($result === null || $result->isUnknown() ? null : $result, $returnA, $returnB);
    }

    /** An overload of the method that is static (or is not), if there is one: C.F(1) and this.F(1) of both kinds. */
    private function anyOverload(MemberSymbol $member, bool $static): MemberSymbol
    {
        if ($member->isStatic !== $static) {
            foreach ($member->overloads as $overload) {
                if ($overload->isStatic === $static) {
                    return $overload;
                }
            }
        }

        return $member;
    }

    /** Of the overloads of a method group, the one that fits the delegate it is converted to. */
    private function overloadForDelegate(MemberSymbol $member, ?TypeSymbol $in): MemberSymbol
    {
        if ($this->delegateHint === null) {
            return $member;
        }
        // A runtime method's overloads are mostly one PHP method, which the method itself stands for; one of another
        // PHP method (Func<string, object[], string> f = string.Format of Format(provider, ...) and Format(format,
        // args)) is that one.
        if ($member->owner->external) {
            $chosen = $this->delegateOverload($member, $in);

            return $chosen->emittedName() === $member->emittedName() ? $member : $chosen;
        }

        return $this->delegateOverload($member, $in);
    }

    /** The overload of the method group that the delegate's parameters fit, exactly if one does. */
    private function delegateOverload(MemberSymbol $member, ?TypeSymbol $in): MemberSymbol
    {
        if ($this->delegateHint === null) {
            return $member;
        }
        $wanted = array_slice($this->delegateHint->args, 0, -1);
        $fitting = [];
        foreach ($this->signatures->methods($in ?? $member->owner, $member->name) as $candidate) {
            $fits = count($candidate->params) === count($wanted);
            foreach ($fits ? $candidate->params : [] as $i => $param) {
                $fits = $fits && ($wanted[$i]->isUnknown() || $this->conversions->isImplicit($wanted[$i], $param->type));
            }
            if ($fits) {
                $fitting[] = $candidate;
            }
        }
        foreach ($fitting as $candidate) {
            $exact = true;
            foreach ($candidate->params as $i => $param) {
                $exact = $exact && $this->signatures->identity($param->type) === $this->signatures->identity($wanted[$i]);
            }
            if ($exact) {
                return $candidate;
            }
        }

        return $fitting[0] ?? $member;
    }

    /**
     * The constructor that new T(args), base(args) or this(args) means, with its number when there are several.
     *
     * @param list<Argument> $args
     * @return array{0: MemberSymbol, 1: int}|null null when the class has not more than one
     */
    private function constructorOverload(TypeSymbol $symbol, array $args, Node $at, ?Type $type = null): ?array
    {
        $owner = $symbol;
        while ($owner->constructors === [] && !$owner->hasConstructor && $owner->baseClass !== null && ($base = $this->symbols->find($owner->baseClass)) !== null) {
            $owner = $base;
        }
        if (count($owner->constructors) < 2) {
            return null;
        }
        $subst = [];
        if ($type !== null && $owner->typeParams !== []) {
            $arguments = $this->symbols->supertypeArgs($symbol, $type->args, $owner->fqn) ?? [];
            foreach ($owner->typeParams as $i => $param) {
                $subst[$param] = $arguments[$i] ?? Type::mixed();
            }
        }
        $constructor = $this->bestOverload($owner->constructors, $args, 0, $subst, $symbol->shortName(), $at);

        if (!$this->access->canAccess($this->class, $owner, $constructor->visibility)) {
            throw $this->error('SP0122', "'{$owner->displayName()}.{$owner->shortName()}(" . ParameterSymbol::describeTypes($constructor->params) . ")' is inaccessible due to its protection level", $at);
        }

        return [$constructor, (int) array_search($constructor, $owner->constructors, true)];
    }
}
