<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\EmittedExpr;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\AnonymousObjectExpr;
use SharpPhp\Syntax\ArrayCreationExpr;
use SharpPhp\Syntax\AsExpr;
use SharpPhp\Syntax\AssignExpr;
use SharpPhp\Syntax\AwaitExpr;
use SharpPhp\Syntax\BaseExpr;
use SharpPhp\Syntax\BinaryExpr;
use SharpPhp\Syntax\CastExpr;
use SharpPhp\Syntax\CheckedExpr;
use SharpPhp\Syntax\CollectionExpr;
use SharpPhp\Syntax\ConditionalExpr;
use SharpPhp\Syntax\DeclarationExpr;
use SharpPhp\Syntax\DefaultExpr;
use SharpPhp\Syntax\ElementAccessExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\InterpolatedStringExpr;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\IsPatternExpr;
use SharpPhp\Syntax\LambdaExpr;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\NameOfExpr;
use SharpPhp\Syntax\NewExpr;
use SharpPhp\Syntax\PredefinedTypeExpr;
use SharpPhp\Syntax\SwitchExpr;
use SharpPhp\Syntax\ThisExpr;
use SharpPhp\Syntax\ThrowExpr;
use SharpPhp\Syntax\TupleExpr;
use SharpPhp\Syntax\TypeOfExpr;
use SharpPhp\Syntax\UnaryExpr;
use SharpPhp\Syntax\WithExpr;

/**
 * Expressions: the dispatch by syntax kind (exprOf()), ?. chains, the conditional operator and the type it
 * gives (unify(), bestCommonType()), this, await, throw expressions and expression statements.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsExpressions
{
    private function expr(Expr $e, ?Type $expected = null): Emitted
    {
        $result = $this->exprOf($e, $expected);
        if ($e === $this->temporaryReceiver) {
            // new Box().V = 5: PHP cannot write through "new Box()", only through a variable or a call.
            $this->temporaryReceiver = null;
            $result = Emitted::value($this->runtime('Op') . '::writable(' . $result->code . ')', $result->type);
        }

        // Implicit numeric conversion of char (int i = 'a'; Math.Max(c, 10)).
        if ($expected !== null && $expected->isNumeric() && $result->type->isChar() && !$result->type->nullable) {
            return $this->charToInt($result);
        }

        return $result;
    }

    /**
     * The PHP code and type of an expression, by its syntax kind (expr() adds the implicit char to number conversion);
     * a member access, call or element access with a ?. in its chain goes through conditionalAccess() first.
     * $expected is the target type, used by literals, lambdas, new(), default, array creation, conditional, switch and
     * collection expressions. SP0175 (base), SP0119 (a type keyword), SP8185 (a declaration), SP1010 for the rest.
     */
    private function exprOf(Expr $e, ?Type $expected): Emitted
    {
        if (($e instanceof MemberAccessExpr || $e instanceof InvocationExpr || $e instanceof ElementAccessExpr)
            && ($guarded = $this->conditionalAccess($e, $expected)) !== null) {
            return $guarded;
        }

        return match (true) {
            $e instanceof EmittedExpr => $e->value,
            $e instanceof LiteralExpr => $this->literal($e, $expected),
            $e instanceof InterpolatedStringExpr => $this->formattable($e, $expected) ?? $this->interpolatedString($e),
            $e instanceof NameExpr => $this->valueOf($this->name($e, 'value'), $e),
            $e instanceof MemberAccessExpr => $this->valueOf($this->memberAccess($e, 'value'), $e),
            $e instanceof InvocationExpr => $this->invocation($e),
            $e instanceof ElementAccessExpr => $this->elementAccess($e),
            $e instanceof UnaryExpr => $this->unary($e),
            $e instanceof BinaryExpr => $this->binary($e, $expected),
            $e instanceof AssignExpr => $this->assignment($e),
            $e instanceof ConditionalExpr => $this->conditional($e, $expected),
            $e instanceof IsPatternExpr => $this->isPatternExpr($e),
            $e instanceof AsExpr => $this->asExpr($e),
            $e instanceof CastExpr => $this->cast($e),
            $e instanceof NewExpr => $this->newExpr($e, $expected),
            $e instanceof AnonymousObjectExpr => $this->anonymousObject($e),
            $e instanceof AwaitExpr => $this->awaitExpr($e),
            $e instanceof ArrayCreationExpr => $this->arrayCreation($e, $expected),
            $e instanceof TupleExpr => $this->tuple($e, $expected),
            $e instanceof \SharpPhp\Syntax\RangeExpr => $this->rangeValue($e),
            $e instanceof \SharpPhp\Syntax\StackAllocExpr => $this->spanOf($this->expr($e->array), 'Span'),
            $e instanceof CheckedExpr => $this->withOverflow($e->checked, fn(): Emitted => $this->expr($e->expr, $expected)),
            $e instanceof CollectionExpr => $this->collectionExpr($e, $expected),
            $e instanceof LambdaExpr => $this->lambda($e, $expected),
            $e instanceof ThisExpr => $this->thisExpr($e),
            $e instanceof TypeOfExpr => $this->typeOf($e),
            $e instanceof NameOfExpr => $this->nameOf($e),
            $e instanceof DefaultExpr => $this->defaultValue($e->type !== null ? $this->resolveType($e->type) : $expected),
            $e instanceof SwitchExpr => $this->switchExpr($e, $expected),
            $e instanceof WithExpr => $this->withExpr($e),
            $e instanceof ThrowExpr => Emitted::value('throw ' . $this->thrown($this->expr($e->value), $e->value)->code, Type::mixed(), Prec::LOWEST),
            $e instanceof BaseExpr => throw $this->error('SP0175', "Use of keyword 'base' is not valid in this context", $e),
            $e instanceof PredefinedTypeExpr => throw $this->error('SP0119', "'{$e->keyword}' is a type, which is not valid in the given context", $e),
            $e instanceof DeclarationExpr => throw $this->error('SP8185', 'A declaration is not allowed in this context', $e),
            default => throw $this->error('SP1010', 'Unsupported expression', $e),
        };
    }

    /** Statement expression whose value is discarded (x++; in a for iterator, ...). */
    private function effect(Expr $e): string
    {
        $outer = $this->discarded;
        $this->discarded = $e;
        try {
            return $this->expr($e)->code;
        } finally {
            $this->discarded = $outer;
        }
    }

    /**
     * A ?. chain as C# evaluates it: a?.B.C() is null when a is null, and a.B.C() otherwise, the rest of the
     * chain being skipped. Each access is emitted on the one before it, so a guard on a?.B alone would hand
     * null on to .C(), and to the helpers that stand for members (String_::ToUpper(null), Ext::Twice(null),
     * \count(null)): $a === null ? null : Ext::Twice(\mb_strlen($a)) instead (see splitConditional()).
     * Null when the chain has no ?. before its last access (a?.B is guarded by nullSafe()).
     */
    private function conditionalAccess(MemberAccessExpr|InvocationExpr|ElementAccessExpr $e, ?Type $expected): ?Emitted
    {
        $split = $this->splitConditional($e, includeTop: false, write: false);
        if ($split === null) {
            return null;
        }
        [$guard, $plain] = $split;
        $rest = $this->exprOf($plain, $expected);

        return Emitted::value("$guard ? null : " . $this->wrap($rest, Prec::TERNARY + 1), $rest->type->withNullable(), Prec::TERNARY);
    }

    /** Whether a chain of accesses and calls has a ?. in it: n?.Count, n?.Items[0], n?.Next.Count. */
    private static function hasConditionalAccess(Expr $e): bool
    {
        while ($e instanceof MemberAccessExpr || $e instanceof InvocationExpr || $e instanceof ElementAccessExpr) {
            if (!$e instanceof InvocationExpr && $e->nullConditional) {
                return true;
            }
            $e = $e instanceof InvocationExpr ? $e->callee : $e->target;
        }

        return false;
    }

    /**
     * Splits a ?. chain at its first ?.: the receiver of that access is evaluated once, and the chain is built
     * again on its value, known not to be null, with that access made plain. Further ?. in the rest are split
     * in turn when it is emitted. Gives the PHP condition under which the whole chain is null ("$a === null")
     * and the chain built again; null when the chain has no ?. (none below its top, unless $includeTop).
     *
     * @param bool $write the chain is assigned to: an array receiver is written in place, not through a copy
     * @return array{string, MemberAccessExpr|InvocationExpr|ElementAccessExpr}|null
     */
    private function splitConditional(MemberAccessExpr|InvocationExpr|ElementAccessExpr $e, bool $includeTop, bool $write): ?array
    {
        // The links of the chain from $e down (targets of accesses, callees of calls), and the first ?. in it.
        $links = [];
        $first = null;
        for ($node = $e; $node instanceof MemberAccessExpr || $node instanceof InvocationExpr || $node instanceof ElementAccessExpr;
            $node = $node instanceof InvocationExpr ? $node->callee : $node->target) {
            if ($node->parenthesized && $links !== []) {
                break; // (a?.b).c: the chain ends at the parenthesis
            }
            $links[] = $node;
            if (!$node instanceof InvocationExpr && $node->nullConditional) {
                $first = count($links) - 1;
            }
        }
        if ($first === null || ($first === 0 && !$includeTop) || $this->fn === null) {
            return null;
        }
        $conditional = $links[$first];
        assert(!$conditional instanceof InvocationExpr);
        $receiver = $this->expr($conditional->target);
        $known = $receiver->type->withNullable(false);
        if ($receiver->isSimple() || ($write && $receiver->type->isPhpArray() && $receiver->isRepeatablePath())) {
            $guard = "{$receiver->code} === null";
            $value = new Emitted($receiver->code, $known, $receiver->prec, local: $receiver->local);
        } else {
            $temp = $this->currentFunction()->temp();
            $guard = "($temp = {$receiver->code}) === null";
            $value = Emitted::value($temp, $known);
        }

        $node = (new EmittedExpr($value))->at($conditional->target);
        $node = $conditional instanceof MemberAccessExpr
            ? new MemberAccessExpr($node, $conditional->name, false, $conditional->typeArgs)
            : new ElementAccessExpr($node, $conditional->indexes, false);
        $node->at($conditional);
        for ($i = $first - 1; $i >= 0; $i--) {
            $link = $links[$i];
            $node = match (true) {
                $link instanceof InvocationExpr => new InvocationExpr($node, $link->args),
                $link instanceof MemberAccessExpr => new MemberAccessExpr($node, $link->name, $link->nullConditional, $link->typeArgs),
                default => new ElementAccessExpr($node, $link->indexes, $link->nullConditional),
            };
            $node->at($link);
        }

        return [$guard, $node];
    }

    private function conditional(ConditionalExpr $e, ?Type $expected): Emitted
    {
        $condition = $this->truth($e->condition);
        $then = $this->expr($e->then, $expected);
        $else = $this->expr($e->else, $expected ?? $then->type);
        if ($expected === null) {
            $this->checkConditionalType($then, $else, $e);
        }

        return Emitted::value(
            $this->wrap($condition, Prec::TERNARY + 1) . ' ? ' . $this->wrap($then, Prec::TERNARY + 1) . ' : ' . $this->wrap($else, Prec::TERNARY + 1),
            $this->unify($then->type, $else->type),
            Prec::TERNARY,
        );
    }

    /**
     * C#'s CS0173: without a target type (var v = c ? 1 : "a"), a conditional expression takes the type
     * one branch converts to; there must be one. With a target type (object o = c ? 1 : "a") C# 9 converts
     * each branch to it instead. Only branches whose types are known (see operandKind()) are checked.
     */
    private function checkConditionalType(Emitted $then, Emitted $else, \SharpPhp\Syntax\Node $at): void
    {
        $a = $this->operandKind($then->type);
        $b = $this->operandKind($else->type);
        if ($a === null || $b === null || ($a === 'null' && $b === 'null')) {
            return;
        }
        if ($a === 'null' || $b === 'null') {
            // null and a value type have no type in common (int? is the target type's business).
            $other = $a === 'null' ? $else : $then;
            $ok = $other->type->nullable || in_array($this->operandKind($other->type), ['string', 'class', 'object'], true);
        } else {
            $ok = $this->conversions->isImplicit($then->type, $else->type, $then->type->isInt() && $then->intValue === 0)
                || $this->conversions->isImplicit($else->type, $then->type, $else->type->isInt() && $else->intValue === 0);
        }
        if (!$ok) {
            throw $this->error('SP0173', "Type of conditional expression cannot be determined because there is no implicit conversion between '{$then->type->describe()}' and '{$else->type->describe()}'", $at);
        }
    }

    /**
     * The type of a value that is one of two (the branches of ?:, the arms of a switch expression, the operands of ??):
     * the type when both are equal, the other one made nullable for null, the wider of two integers (long when neither
     * converts to the other), an unsized float for other numbers, the nullable one of a type and its nullable form,
     * and mixed otherwise.
     */
    private function unify(Type $a, Type $b): Type
    {
        if ($a->equals($b)) {
            return $a;
        }
        if ($a->isNull()) {
            return $b->withNullable();
        }
        if ($b->isNull()) {
            return $a->withNullable();
        }
        if ($a->isInt() && $b->isInt()) {
            // cond ? aByte : anInt is an int: the type both convert to.
            $plainA = $a->withNullable(false);
            $plainB = $b->withNullable(false);
            $wider = $this->conversions->isImplicit($plainA, $plainB) ? $plainB : ($this->conversions->isImplicit($plainB, $plainA) ? $plainA : Type::integral('long'));

            return $wider->withNullable($a->nullable || $b->nullable);
        }
        if ($a->isNumeric() && $b->isNumeric()) {
            // c ? 1.5f : n is a float: an integer converts to the other operand's type.
            $real = $a->isFloat() ? $a : $b;
            $other = $a->isFloat() ? $b : $a;
            $type = $other->isFloat() && !$real->withNullable(false)->equals($other->withNullable(false)) ? Type::float() : $real->withNullable(false);

            return $type->withNullable($a->nullable || $b->nullable);
        }
        if ($a->withNullable(false)->equals($b->withNullable(false))) {
            return $a->withNullable();
        }
        // c ? o : 1 is an object: every value converts to it.
        if ($a->isObject() || $b->isObject()) {
            return Type::object();
        }

        return Type::mixed();
    }

    /**
     * C#'s best common type: the element type all the others convert to implicitly ({ 1, 2.5 } is double,
     * { 1, 2L } long, { "a", null } string); null when there is none or a type is not known.
     *
     * @param list<Type> $types
     */
    private function bestCommonType(array $types): ?Type
    {
        $known = array_values(array_filter($types, static fn(Type $t): bool => !$t->isNull()));
        if ($known === [] || array_filter($known, static fn(Type $t): bool => ($t->isUnknown() && !$t->isObject()) || $t->kind === 'closure') !== []) {
            return null;
        }
        foreach ($known as $candidate) {
            if ($candidate->isInt() && $candidate->integralName() === Type::UNSIZED) {
                continue; // an integer of PHP code fits any integral type
            }
            $all = true;
            foreach ($types as $t) {
                if (!$this->conversions->isImplicit($t, $candidate)) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * What a throw statement or expression throws: an exception (C#'s CS0029 for throw "error"; a class
     * of PHP code is PHP's business); throw null throws a NullReferenceException, as in C#.
     */
    private function thrown(Emitted $value, \SharpPhp\Syntax\Node $at): Emitted
    {
        if ($value->type->isNull()) {
            return Emitted::value('new ' . $this->runtime('System\\NullReferenceException') . '()', Type::class(Names::RUNTIME_NAMESPACE . '\\System\\NullReferenceException'));
        }
        $kind = $this->operandKind($value->type);
        $exception = $value->type->kind === 'class' && $this->symbols->isThrowable((string) $value->type->class);
        if ($kind !== null && !$exception) {
            if ($this->conversions->isExplicit($value->type, Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Exception'))) {
                throw $this->error('SP0266', "Cannot implicitly convert type '{$value->type->describe()}' to 'System.Exception'. An explicit conversion exists (are you missing a cast?)", $at);
            }
            throw $this->error('SP0029', "Cannot implicitly convert type '{$value->type->describe()}' to 'System.Exception'", $at);
        }

        return $value;
    }

    private function thisExpr(ThisExpr $e): Emitted
    {
        if ($this->class === null || $this->fn === null || $this->fn->isStatic) {
            throw $this->error('SP0026', "Keyword 'this' is not valid in a static property, static method, or static field initializer", $e);
        }

        return Emitted::value('$this', Type::class($this->class->fqn, array_values($this->class->typeParamTypes)));
    }

    /** await task => Task::await($task): the T of Task<T> (void for Task). */
    private function awaitExpr(AwaitExpr $e): Emitted
    {
        if ($this->fn === null || !$this->fn->isAsync) {
            throw $this->error('SP4034', "The 'await' operator can only be used within an async lambda expression. Consider marking this lambda expression with the 'async' modifier.", $e);
        }
        $task = $this->expr($e->operand);
        $type = $task->type;
        $result = match (true) {
            $this->hasObjectMembersOnly($type) => throw $this->error('SP1061', "'{$type->withNullable(false)->describe()}' does not contain a definition for 'GetAwaiter' and no accessible extension method 'GetAwaiter' accepting a first argument of type '{$type->withNullable(false)->describe()}' could be found", $e),
            $type->isUnknown() => Type::mixed(),
            $type->kind === 'class' && (strcasecmp((string) $type->class, self::TASK_CLASS) === 0 || $this->symbols->isSubtypeOf((string) $type->class, self::TASK_CLASS)) => $type->args[0] ?? Type::void(),
            $type->kind === 'void' => throw $this->error('SP4008', "Cannot await 'void'", $e),
            default => throw $this->error('SP1061', "'{$type->describe()}' does not contain a definition for 'GetAwaiter' (only tasks can be awaited)", $e),
        };

        return Emitted::value($this->classRef(self::TASK_CLASS) . '::await(' . $task->code . ')', $result);
    }
}
