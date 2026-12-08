<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Compiler\CompileError;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\AnonymousObjectExpr;
use SharpPhp\Syntax\ArrayCreationExpr;
use SharpPhp\Syntax\AsExpr;
use SharpPhp\Syntax\AssignExpr;
use SharpPhp\Syntax\BinaryExpr;
use SharpPhp\Syntax\CastExpr;
use SharpPhp\Syntax\CollectionExpr;
use SharpPhp\Syntax\ConditionalExpr;
use SharpPhp\Syntax\ElementAccessExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\NewExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\SwitchExpr;
use SharpPhp\Syntax\ThisExpr;
use SharpPhp\Syntax\TupleExpr;

/**
 * Assignments: =, ??= and compound assignments to variables, fields, properties (also static ones with
 * accessors), indexers and the elements of arrays and collections, and the rules on what may be assigned (CS1612).
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsAssignments
{
    /**
     * =, ??= and compound assignments, giving the assigned value. C# 14's `a?.B = 5` assigns only when a is not null;
     * dict[k] += v goes through Op::update(), a static property through its setter, a delegate's += through
     * Delegate::combine(). A compound assignment keeps the target's type: a char through \mb_chr(), a byte or short
     * wraps (Op::narrow()), the value must convert to it implicitly (SP0266), a nullable target is lifted; PHP's own
     * operator (+=, .=, %=) is used where it means the same, else `$x = $x op value`.
     */
    private function assignment(AssignExpr $e): Emitted
    {
        if ($e->operator === '=' || $e->operator === '??=') {
            return $this->assignmentOf($e);
        }
        try {
            return $this->assignmentOf($e);
        } catch (CompileError $error) {
            // b += 1 of a bool: C# names the compound operator ("Operator '+=' cannot be applied ..."), reported where
            // the assignment starts; an operator inside the value is reported where that starts.
            $binary = substr($e->operator, 0, -1);
            $d = $error->diagnostic;
            if ($d->code !== 'SP0019' || [$d->line, $d->column] !== $e->start() || !str_starts_with($d->message, "Operator '$binary' ")) {
                throw $error;
            }
            throw $this->error('SP0019', "Operator '{$e->operator}' " . substr($d->message, strlen("Operator '$binary' ")), $e);
        }
    }

    private function assignmentOf(AssignExpr $e): Emitted
    {
        $special = $this->assignmentOfSpecialTarget($e);
        if ($special !== null) {
            return $special;
        }
        // button.Clicked += handler: an event allows += and -= from outside its class.
        $this->eventTargetOfAddOrRemove = $e->operator === '+=' || $e->operator === '-=';
        $this->compoundPlace = $e->operator !== '=';
        try {
            $target = $this->place($e->target);
        } finally {
            $this->eventTargetOfAddOrRemove = false;
            $this->compoundPlace = false;
        }
        $type = $target->type;
        $op = $e->operator;

        if ($target->setter !== null) {
            return $this->staticPropertyAssignment($e, $target);
        }

        if ($op !== '=' && $e->target instanceof NameExpr) {
            $this->requireAssigned($e->target->name, $e->target);
        }
        if ($op === '=') {
            $value = $this->convert($e->value, $type);
            $this->markAssigned($e->target);

            return Emitted::value($target->code . ' = ' . $this->wrap($value, Prec::ASSIGN), $type->isUnknown() ? $value->type : $type, Prec::ASSIGN);
        }
        if ($op === '??=') {
            $value = $this->convert($e->value, $type);

            return Emitted::value($target->code . ' ??= ' . $this->wrap($value, Prec::ASSIGN), $type, Prec::ASSIGN);
        }

        return $this->receiverEvaluatedOnce($target, $e, fn(Emitted $place): Emitted => $this->compoundAssignment($e, $place));
    }

    /**
     * x op= v and x++ read x and write it: when x is a member of a call or of a temporary (Make().B += 10,
     * new Box().Changed += h), the object is evaluated once, into a temporary, as C# evaluates it: $emit gets the
     * target as $__t1->B, which may be read and written again, and the code becomes Op::then($__t1 = make(), ...).
     *
     * @param \Closure(Emitted): Emitted $emit
     */
    private function receiverEvaluatedOnce(Emitted $target, Node $at, \Closure $emit): Emitted
    {
        if ($target->isRepeatablePath() || $target->setter !== null || $this->readAgain($target) !== $target
            || preg_match('/^(.+[^?])(->[A-Za-z_\x80-\xff][\w\x80-\xff]*)$/s', $target->code, $m) !== 1) {
            return $emit($target);
        }
        $temp = $this->temp($at);
        $place = new Emitted($temp . $m[2], $target->type, $target->prec, $target->kind, $target->symbol, $target->member, $target->namespace, null, $target->intValue);
        $result = $emit($place);

        return Emitted::value($this->runtime('Op') . "::then($temp = {$m[1]}, {$result->code})", $result->type);
    }

    /**
     * Assignments that are not a store into a place: a discard (_ = Work()), C# 14's null-conditional assignment,
     * a compound assignment of a collection's element (Op::update()), deconstruction into a tuple, the ref result
     * of a method, and this = of a struct. Null for the others.
     */
    private function assignmentOfSpecialTarget(AssignExpr $e): ?Emitted
    {
        // _ = Work(); a discard: the value is computed and dropped.
        if ($e->operator === '=' && $e->target instanceof NameExpr && $e->target->name === '_' && $this->scope->lookup('_') === null
            && ($this->class === null || $this->symbols->findMember($this->class, '_') === null)) {
            $value = $this->expr($e->value);
            if ($value->type->isNull()) {
                throw $this->error('SP8183', "Cannot infer the type of implicitly-typed discard.", $e);
            }

            return $value;
        }
        // order?.Total = 5, order?.Lines[0].Qty = 5, list?[0] = 5 (C# 14): assigns, and evaluates 5, only when
        // order (list) is not null; the value is null otherwise.
        if (($e->target instanceof MemberAccessExpr || $e->target instanceof ElementAccessExpr)
            && ($split = $this->splitConditional($e->target, includeTop: true, write: true)) !== null) {
            [$guard, $plain] = $split;
            $assigned = $this->assignment((new AssignExpr($e->operator, $plain, $e->value))->at($e));

            return Emitted::value("($guard ? null : " . $this->wrap($assigned, Prec::TERNARY + 1) . ')', $assigned->type->withNullable());
        }
        if ($e->operator !== '=' && $e->operator !== '??=') {
            $update = $this->collectionElementUpdate($e->target, substr($e->operator, 0, -1), $e->value, $e);
            if ($update !== null) {
                return $update;
            }
        }
        if ($e->target instanceof TupleExpr) {
            if ($e->operator !== '=') {
                throw $this->error('SP0131', 'The left-hand side of an assignment must be a variable, property or indexer', $e->target);
            }

            return $this->deconstruction($e->target, $e->value, $e);
        }
        // c.At(0) = 5, of a method with a ref result.
        if ($e->target instanceof InvocationExpr) {
            $call = $this->expr($e->target);
            if ($call->member?->returnsRef === true) {
                $value = $e->operator === '='
                    ? $this->convert($e->value, $call->type)
                    : $this->binaryOperation(substr($e->operator, 0, -1), new Emitted('$old', $call->type), $this->expr($e->value), $e);
                $code = $e->operator === '=' ? $value->code : "static fn (mixed \$old): mixed => {$value->code}";

                return Emitted::value($this->runtime('Op') . ($e->operator === '=' ? '::assign(' : '::change(') . "{$call->code}, $code)", $call->type);
            }
        }
        // this = new Point { X = 1 }: every field of the struct is assigned.
        if ($e->target instanceof ThisExpr && $e->operator === '=' && $this->class?->isStruct === true) {
            return Emitted::value($this->runtime('Op') . '::assignStruct($this, ' . $this->convert($e->value, Type::class($this->class->fqn, array_values($this->class->typeParamTypes)))->code . ')', Type::class($this->class->fqn));
        }

        return null;
    }

    /** An assignment to a static property with accessors, through its setter; ??= sets it only when it is null. */
    private function staticPropertyAssignment(AssignExpr $e, Emitted $target): Emitted
    {
        $type = $target->type;
        $op = $e->operator;
        if ($op === '??=') {
            // Only a null value is replaced: Type::get_X() ?? Type::set_X(value)
            $set = $this->callStaticSetter($target, $this->convert($e->value, $type), $e);

            return Emitted::value($target->code . ' ?? ' . $this->wrap($set, Prec::COALESCE), $type, Prec::COALESCE);
        }
        $value = $op === '='
            ? $this->convert($e->value, $type)
            : $this->binaryOperation(substr($op, 0, -1), $target, $this->expr($e->value), $e);
        if ($type->isChar() && !$value->type->isChar() && !$value->type->isString()) {
            $value = $this->intToChar($value);
        }

        return $this->callStaticSetter($target, $value, $e);
    }

    /**
     * x op= value of a variable, field, property or indexer: an event's add or remove accessor for += and -=, a char
     * through \mb_chr(), a byte or short cut to its type, ints and longs that wrap (or throw in checked code), a
     * nullable target lifted, a float in single precision; the value must convert to the target's type (SP0266).
     */
    private function compoundAssignment(AssignExpr $e, Emitted $target): Emitted
    {
        $type = $target->type;
        $binaryOp = substr($e->operator, 0, -1);
        // Clicked += () => ...: the lambda gets the delegate's parameter types.
        $value = $this->expr($e->value, $type->kind === 'closure' ? $type->withNullable(false) : null);
        if ($target->member?->hasEventAccessors === true) {
            if ($binaryOp !== '+' && $binaryOp !== '-') {
                throw $this->error('SP0079', "The event '{$target->member->owner->displayName()}.{$target->member->name}' can only appear on the left hand side of += or -=", $e);
            }
            $accessor = ($binaryOp === '+' ? 'add' : 'remove') . ucfirst($target->member->name);

            return Emitted::value(preg_replace('/(->|::)\$?' . preg_quote($target->member->name, '/') . '$/', '$1' . $accessor, $target->code) . '(' . $this->converted($value, $type, $e->value)->code . ')', Type::void());
        }
        $vt = $value->type;

        // c += 1 is CS0266 in C#: the value of a compound assignment must convert to the target's type implicitly
        // (no int constant does to char), except for a shift (c <<= 1); c += 'b' and c++ are fine.
        if ($type->isChar() && !in_array($binaryOp, ['<<', '>>', '>>>'], true) && !$this->conversions->isImplicit($vt, $type)) {
            throw $this->conversionError($value, $type, $e->target, null);
        }
        if ($type->isChar() && !$vt->isString()) {
            // c += 'b' => $c = \mb_chr(\mb_ord($c) + \mb_ord('b'))
            $combined = $this->intToChar($this->binaryOperation($binaryOp, $target, $value, $e));

            return Emitted::value($target->code . ' = ' . $combined->code, $type, Prec::ASSIGN);
        }
        if ($vt->isChar() && !$type->isString()) {
            $value = $this->charToInt($value);
            $vt = $value->type;
        }
        // byte b += 10: C# computes in int and stores the result cut to the variable's type (b = (byte)(b + 10)),
        // when the value converts to that type (b += 1000 is CS0031, b += anInt CS0266).
        $narrow = $type->isInt() ? $type->withNullable(false)->integralName() : null;
        if ($narrow !== null && in_array($narrow, self::NARROW_INTEGRALS, true) && $vt->isInt()) {
            if (!in_array($binaryOp, ['<<', '>>', '>>>'], true)) {
                // (C# reports what does not convert at the start of the assignment.)
                $this->converted($value, $type->withNullable(false), $e->target);
            }
            $combined = $this->binaryOperation($binaryOp, $target, $value, $e);

            return Emitted::value($target->code . ' = ' . $this->runtime('Op') . "::narrow({$combined->code}, '$narrow')", $type, Prec::ASSIGN);
        }
        $bothNumeric = $type->isNumeric() && $vt->isNumeric();
        $bothInt = $type->isInt() && $vt->isInt();
        $sized = ($target->isRepeatablePath() || $this->readAgain($target) !== $target) && in_array($type->integralName(), ['int', 'long', 'ulong'], true) && in_array($vt->integralName(), ['int', 'long', 'ulong', 'uint', 'byte', 'sbyte', 'short', 'ushort'], true) && $this->conversions->isImplicit($vt, $type);
        if (($this->overflow !== null || $sized) && $bothInt && !$type->nullable && !$vt->nullable && (in_array($binaryOp, ['+', '-', '*'], true) || ($sized && in_array($binaryOp, ['<<', '>>'], true)))) {
            return Emitted::value($target->code . ' = ' . $this->binaryOperation($binaryOp, $this->readAgain($target), $value, $e)->code, $type, Prec::ASSIGN);
        }
        // i += 1.5, i += aLong: the value must convert to the variable's type (CS0266), as C# stores the
        // result without a cast; a constant that fits it does (ul += 1).
        if ($bothNumeric && !in_array($binaryOp, ['<<', '>>', '>>>'], true)) {
            [$min, $max] = $type->isInt() ? Type::INTEGRAL_RANGES[$type->withNullable(false)->integralName()] ?? [PHP_INT_MIN, PHP_INT_MAX] : [0, -1];
            $constantFits = $vt->isInt() && $value->intValue !== null && $type->isInt() && $value->intValue >= $min && $value->intValue <= $max;
            if (!$constantFits && !$this->conversions->isImplicit($vt, $type)) {
                throw $this->conversionError($value, $type, $e->target, null);
            }
        }
        // n += 5 of an int? that is null stays null (lifted); f += x of a float keeps single precision.
        if ((($type->nullable || $vt->nullable) && $bothNumeric) || ($type->nullable && $type->isBool())
            || ($type->kind === 'float' && $type->floatingName() === 'float' && $bothNumeric)) {
            $combined = $this->binaryOperation($binaryOp, $target, $value, $e);

            return Emitted::value($target->code . ' = ' . $this->wrap($combined, Prec::ASSIGN), $type, Prec::ASSIGN);
        }

        return $this->phpCompoundAssignment($e, $target, $binaryOp, $value);
    }

    /**
     * x op= value with PHP's compound operator where it means the same as C#'s (+=, .= of strings, %= of ints, the
     * bitwise and shift operators of numbers), else `$x = $x op value` with C#'s binary operator; s -= "b" is still
     * CS0019, and class operands go through binaryOperation(), which finds the operators classes define first.
     */
    private function phpCompoundAssignment(AssignExpr $e, Emitted $target, string $binaryOp, Emitted $value): Emitted
    {
        $type = $target->type;
        $vt = $value->type;
        $bothNumeric = $type->isNumeric() && $vt->isNumeric();
        $bothInt = $type->isInt() && $vt->isInt();
        if (!$type->isClass() && !$vt->isClass()) {
            $this->checkBinaryOperands($binaryOp, $target, $value, $e);
        }
        $compound = match ($binaryOp) {
            '+' => $type->isString() || $vt->isString() ? '.=' : ($bothNumeric ? '+=' : null),
            '/' => null, // intdiv() or fdiv(), never PHP's "/"
            '%' => $bothInt ? '%=' : null,
            // Objects have no PHP operators: date -= span goes through binaryOperation() (operatorMethod()).
            '-', '*', '<<', '>>', '&', '|', '^' => $type->isClass() || $vt->isClass() || $type->kind === 'closure' || $vt->kind === 'closure' ? null : $binaryOp . '=',
            default => null,
        };
        if ($compound !== null) {
            $right = $compound === '.=' ? $this->asString($value) : $value;

            return Emitted::value($target->code . " $compound " . $this->wrap($right, Prec::ASSIGN), $type, Prec::ASSIGN);
        }

        $combined = $this->binaryOperation($binaryOp, $target, $value, $e);
        if (($type->isClass() || $vt->isClass()) && !$type->isUnknown()) {
            $combined = $this->converted($combined, $type, $e);
        }

        return Emitted::value($target->code . ' = ' . $this->wrap($combined, Prec::ASSIGN), $type, Prec::ASSIGN);
    }

    /**
     * An expression used as an assignment target (variable, property, indexer).
     *
     * @param bool $reference passed as ref or out (CS1657, CS1510) rather than assigned
     */
    /**
     * The object at the start of an assigned member or element chain when PHP cannot write through it, as in
     * new Holder().Inner.V = 3: a new object, array or collection, a ?: or ?? b, an assignment (x = y) or a switch
     * expression, also under a cast. Null otherwise: a variable, a call and the like are written through as they are.
     */
    private static function temporaryReceiverOf(Expr $e): ?Expr
    {
        if (!$e instanceof MemberAccessExpr && !$e instanceof ElementAccessExpr) {
            return null;
        }
        $root = $e->target;
        while ($root instanceof MemberAccessExpr || $root instanceof ElementAccessExpr) {
            $root = $root->target;
        }

        return self::isTemporary($root) ? $root : null;
    }

    /** An expression whose value PHP holds nowhere: "new Box()", "$a ?? $b", "match (...) { ... }", ... */
    private static function isTemporary(Expr $e): bool
    {
        return match (true) {
            $e instanceof NewExpr, $e instanceof AnonymousObjectExpr, $e instanceof ArrayCreationExpr, $e instanceof CollectionExpr,
            $e instanceof ConditionalExpr, $e instanceof AssignExpr, $e instanceof SwitchExpr => true,
            $e instanceof BinaryExpr => $e->operator === '??',
            $e instanceof CastExpr, $e instanceof AsExpr => self::isTemporary($e->expr),
            default => false,
        };
    }

    private function place(Expr $e, bool $reference = false): Emitted
    {
        // A constant, a foreach variable and a using variable cannot be changed.
        $name = $e instanceof NameExpr ? $e->name : '';
        $kind = $name !== '' && $this->scope->lookup($name) !== null ? $this->scope->kindOf($name) : null;
        $what = match ($kind) {
            'foreach' => 'foreach iteration variable',
            'using' => 'using variable',
            default => null,
        };
        if ($kind === 'const') {
            throw $reference
                ? $this->error('SP1510', 'A ref or out value must be an assignable variable', $e)
                : $this->error('SP0131', 'The left-hand side of an assignment must be a variable, property or indexer', $e);
        }
        if ($what !== null) {
            throw $reference
                ? $this->error('SP1657', "Cannot use '$name' as a ref or out value because it is a '$what'", $e)
                : $this->error('SP1656', "Cannot assign to '$name' because it is a '$what'", $e);
        }
        $tuple = $e instanceof MemberAccessExpr && !$e->nullConditional ? $this->tuplePlace($e) : null;
        if ($tuple !== null) {
            return $tuple;
        }
        $outer = $this->temporaryReceiver;
        $this->temporaryReceiver = self::temporaryReceiverOf($e);
        try {
            $result = match (true) {
                $e instanceof NameExpr => $this->valueOf($this->name($e, 'assign'), $e),
                $e instanceof MemberAccessExpr => $this->valueOf($this->memberAccess($e, 'assign'), $e),
                $e instanceof ElementAccessExpr => $this->elementAccess($e, true),
                default => null,
            };
        } finally {
            $this->temporaryReceiver = $outer;
        }
        if ($e instanceof MemberAccessExpr && $this->memberReceiver !== null) {
            $this->requireStructVariable($e, $this->memberReceiver);
        }
        if ($result?->member?->extensionProperty !== null) {
            // (C# names it by its extension block: "E.extension(string).Size".)
            $receiver = $result->member->staticExtensionOf ?? ($result->member->params[0]->type ?? null);
            $block = $receiver !== null ? 'extension(' . $receiver->display() . ').' : '';
            throw $this->startError('SP0200', "Property or indexer '{$result->member->owner->displayName()}.$block{$result->member->extensionProperty}' cannot be assigned to -- it is read only", $e);
        }
        if ($result?->setter !== null) {
            if ($result->member?->isStaticAccessor) {
                $this->requireWritable($result->member, $e);
            }

            return $result;
        }
        if ($result === null || preg_match('/^\$[\w\x80-\xff]+$|->[\w\x80-\xff]+$|::\$[\w\x80-\xff]+$|\]$/', $result->code) !== 1) {
            throw $this->error('SP0131', 'The left-hand side of an assignment must be a variable, property or indexer', $e);
        }
        if ($result->member !== null) {
            $this->requireWritable($result->member, $e, receiver: $e instanceof MemberAccessExpr ? $this->memberReceiver?->type : null);
        }

        return $result;
    }

    /**
     * Assignment to a static property with accessors: Type::set_X(value). Used as a value,
     * the assignment yields the assigned value: (Type::set_X($t = value) ?? $t).
     */
    private function callStaticSetter(Emitted $target, Emitted $value, Expr $at): Emitted
    {
        if ($this->discarded === $at) {
            return Emitted::value("{$target->setter}{$value->code})", Type::void());
        }
        $temp = $this->temp($at);

        return Emitted::value("({$target->setter}$temp = {$value->code}) ?? $temp)", $target->type);
    }

    /**
     * dict[key] += value, list[i]++: compiled to Op::update() for collection objects, whose elements
     * PHP cannot modify in place. Null for any other target (arrays and strings work natively).
     *
     * @param ?Expr $value the right operand, or null for ++/-- (an operand of 1)
     */
    private function collectionElementUpdate(Expr $target, string $operator, ?Expr $value, Expr $at, bool $returnOld = false): ?Emitted
    {
        if (!$target instanceof ElementAccessExpr || $target->nullConditional || count($target->indexes) !== 1) {
            return null;
        }
        $receiver = $this->expr($target->target);
        $symbol = $this->symbolForType($receiver->type);
        $offsetGet = $symbol !== null ? $this->findMethod($symbol, 'offsetGet') : null;
        if ($symbol === null || $offsetGet === null || $this->indexersOf($symbol) !== []) {
            return null;
        }
        $subst = $symbol->substitutionFor($receiver->type);
        $keyType = isset($offsetGet->params[0]) ? $offsetGet->params[0]->type->substitute($subst) : Type::mixed();
        $elementType = $offsetGet->type->substitute($subst);
        $key = $this->convert($target->indexes[0], $keyType);

        $oldName = $this->temp($at);
        $old = Emitted::value($oldName, $elementType);
        $new = $this->binaryOperation($operator, $old, $value !== null ? $this->expr($value) : Emitted::value('1', Type::int()), $at);
        $narrow = $elementType->isInt() ? $elementType->withNullable(false)->integralName() : null;
        if ($narrow !== null && in_array($narrow, self::NARROW_INTEGRALS, true) && $new->type->isInt()) {
            $new = $this->narrowed($new, $elementType->withNullable(false)); // bytes[0] += 250 wraps, as in C#
        }
        if ($elementType->isChar() && !$new->type->isString()) {
            $new = $this->intToChar($new);
        }
        $code = $this->runtime('Op') . "::update({$this->wrap($receiver, Prec::ATOM)}, {$key->code}, fn ($oldName) => {$new->code}"
            . ($returnOld ? ', returnOld: true' : '') . ')';

        return Emitted::value($code, $elementType);
    }

    /**
     * What gives a value that is not a variable, as C# names it in CS1612: "P.Pos" of a property, "List<P>.this[int]"
     * of an indexer, "F()" of a method.
     */
    private function returnedBy(Expr $target, Emitted $value): string
    {
        if ($value->member !== null) {
            return $value->member->displayName();
        }
        if ($target instanceof ElementAccessExpr && $this->elementIndexer !== null) {
            return $this->elementIndexer;
        }
        if ($target instanceof InvocationExpr && $this->lastCalled !== null) {
            return $this->lastCalled->displayName();
        }

        return $value->type->display();
    }

    /**
     * C#'s CS1612 and CS1654: a member of a struct is assigned through a variable; what a property, an indexer or a
     * method returns is a copy, and a foreach variable is read-only.
     */
    private function requireStructVariable(MemberAccessExpr $e, Emitted $receiver): void
    {
        $symbol = $receiver->kind === 'value' && $receiver->type->kind === 'class' ? $this->symbolForType($receiver->type) : null;
        if ($symbol === null || !$symbol->isStruct || $symbol->external) {
            return;
        }
        $kind = $receiver->local !== null ? $this->scope->kindOf($receiver->local) : null;
        if ($kind === 'foreach' || $kind === 'using') {
            throw $this->startError('SP1654', "Cannot modify members of '{$receiver->local}' because it is a '" . ($kind === 'foreach' ? 'foreach iteration variable' : 'using variable') . "'", $e);
        }
        if (!$this->isStructVariable($e->target, $receiver)) {
            throw $this->startError('SP1612', "Cannot modify the return value of '{$this->returnedBy($e->target, $receiver)}' because it is not a variable", $e->target);
        }
    }

    /**
     * An array element that is being written, $a->items[Op::index($a->items, $i)], as it is read: $a->items[$i] (the
     * write checks the index). The value itself when it is something else.
     */
    private function readAgain(Emitted $target): Emitted
    {
        if (preg_match('/^(\$\w+(?:->\w+)*)->items\[[\w\\\\]+::index\(\1->items, (\$\w+|\d+)\)\]$/', $target->code, $m) !== 1) {
            return $target;
        }

        return new Emitted("{$m[1]}->items[{$m[2]}]", $target->type, $target->prec, intValue: $target->intValue);
    }
}
