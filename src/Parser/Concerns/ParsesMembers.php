<?php

declare(strict_types=1);

namespace SharpPhp\Parser\Concerns;

use SharpPhp\Lexer\Token;
use SharpPhp\Syntax\Accessor;
use SharpPhp\Syntax\AttributeNode;
use SharpPhp\Syntax\Block;
use SharpPhp\Syntax\EventDecl;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\ExtensionBlock;
use SharpPhp\Syntax\FieldDecl;
use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\Parameter;
use SharpPhp\Syntax\PropertyDecl;
use SharpPhp\Syntax\TypeRef;
use SharpPhp\Syntax\VarDeclarator;

/**
 * The members of a type or extension block: constructors, finalizers, methods, properties with their accessors,
 * fields, events, indexers, operators, nested types and C# 14 extension blocks, with their parameter lists and bodies.
 * Indexers, event accessors, operators and extension members become here the methods they stand for.
 *
 * @internal part of {@see \SharpPhp\Parser\Parser}
 */
trait ParsesMembers
{
    /** Operators by their number of operands and token => the method C# compiles them to. */
    private const OPERATOR_METHODS = [
        1 => ['+' => 'op_UnaryPlus', '-' => 'op_UnaryNegation', '!' => 'op_LogicalNot', '~' => 'op_OnesComplement', '++' => 'op_Increment', '--' => 'op_Decrement', 'true' => 'op_True', 'false' => 'op_False'],
        2 => [
            '+' => 'op_Addition', '-' => 'op_Subtraction', '*' => 'op_Multiply', '/' => 'op_Division', '%' => 'op_Modulus',
            '&' => 'op_BitwiseAnd', '|' => 'op_BitwiseOr', '^' => 'op_ExclusiveOr', '<<' => 'op_LeftShift', '>>' => 'op_RightShift', '>>>' => 'op_UnsignedRightShift',
            '==' => 'op_Equality', '!=' => 'op_Inequality', '<' => 'op_LessThan', '>' => 'op_GreaterThan', '<=' => 'op_LessThanOrEqual', '>=' => 'op_GreaterThanOrEqual',
        ],
    ];

    /**
     * One member of a type or extension block (see parseMemberDeclaration()), with its attributes and doc comment. A
     * member that stands for several (an indexer's accessors, an event with accessors, an extension block) is an
     * ExtensionBlock of them, and so is an empty one that stands for a nested type or for a delegate type, which is
     * hoisted to the namespace.
     */
    private function parseMember(string $typeName, string $typeKind): Node
    {
        $doc = $this->current()->doc;
        $hoisted = count($this->hoistedTypes);
        $first = $this->pos;
        $attributes = $this->parseAttributes();
        $this->pos = $first;
        $member = $this->parseMemberDeclaration($typeName, $typeKind);
        if ($attributes !== [] && $member instanceof ExtensionBlock) {
            foreach ($member->members as $lowered) {
                $lowered->attributes = $attributes;
            }
        } elseif ($attributes !== []) {
            $member->attributes = $attributes;
        }
        if ($doc !== null) {
            $member->doc ??= $doc;
            if ($member instanceof ExtensionBlock) {
                foreach ($member->members as $lowered) {
                    $lowered->doc ??= $doc;
                }
                if (count($this->hoistedTypes) > $hoisted) {
                    $this->hoistedTypes[count($this->hoistedTypes) - 1]->doc ??= $doc;
                }
            }
        }

        return $member;
    }

    /**
     * One member after its attributes, by what follows its modifiers: a nested type, a finalizer (~), an extension
     * block, a delegate type, an event, a conversion operator, a constructor, or else a member that starts with its
     * type (see parseTypedMember()).
     */
    private function parseMemberDeclaration(string $typeName, string $typeKind): Node
    {
        $memberStart = $this->pos;
        $this->skipAttributes();
        $start = $this->current();
        $modifiers = $this->parseModifiers();
        $token = $this->current();
        // Members of an extension block become static methods, and so do their local functions.
        $this->inStaticMember = in_array('static', $modifiers, true) || $typeKind === 'extension';

        if ($token->is('class') || $token->is('struct') || $token->is('interface') || $token->is('enum') || $token->isIdentifier('record') && $this->peek(1)->isIdentifier()) {
            return $this->parseNestedType($memberStart, $start);
        }
        if ($token->is('~')) {
            return $this->parseFinalizer($start, $modifiers, $typeName, $typeKind);
        }
        if ($token->isIdentifier('extension') && ($this->peek(1)->is('(') || $this->peek(1)->is('<'))) {
            if ($typeKind === 'extension') {
                throw $this->error('An extension block cannot be declared inside another one', $token, 'SP9282');
            }
            if ($modifiers !== []) {
                throw $this->error("The modifier '{$modifiers[0]}' is not valid for this item", $token, 'SP0106');
            }

            return $this->parseExtensionBlock($typeName);
        }
        if ($token->is('delegate')) {
            // A delegate type declared in a class: C# nests it; here it is a type of the namespace.
            $this->hoistedTypes[] = $this->parseDelegate($start, $modifiers);

            return (new ExtensionBlock([]))->at($start);
        }
        if ($token->is('event')) {
            return $this->parseEvent($start, $modifiers, $typeName);
        }
        if ($token->is('implicit') || $token->is('explicit')) {
            $this->advance();
            $this->expect('operator');
            $type = $this->parseType();

            return $this->parseOperator($start, $modifiers, $token->text() === 'implicit' ? 'op_Implicit' : 'op_Explicit', $type, $typeName, $typeKind);
        }
        if ($token->isIdentifier($typeName) && $this->peek(1)->is('(')) {
            return $this->parseConstructor($start, $modifiers, $typeName);
        }

        return $this->parseTypedMember($start, $modifiers, $typeName, $typeKind);
    }

    /**
     * A type declared in the type being parsed, from its attributes on ($memberStart): kept in $nestedTypes, while an
     * empty ExtensionBlock stands in for it among the members. The local functions of its members are its own.
     */
    private function parseNestedType(int $memberStart, Token $start): ExtensionBlock
    {
        $this->pos = $memberStart;
        $outerFunctions = $this->localFunctions;
        $this->localFunctions = [];
        $this->nestedTypes[] = $this->parseTypeDecl();
        $this->localFunctions = $outerFunctions;

        return (new ExtensionBlock([]))->at($start);
    }

    /**
     * public event Action<string>? Changed;  a field holding the delegate, which code outside the class can only add
     * to and remove from (+= and -=). With { add ... remove ... }, the accessors instead (see parseEventAccessors()).
     *
     * @param list<string> $modifiers
     */
    private function parseEvent(Token $start, array $modifiers, string $typeName): ExtensionBlock|FieldDecl
    {
        $this->advance();
        $eventType = $this->parseType();
        $nameToken = $this->expectIdentifier('event name');
        if ($this->check('{')) {
            return $this->parseEventAccessors($start, $modifiers, $eventType, $nameToken, $typeName);
        }
        $declarators = $this->parseFieldDeclarators($nameToken, 'event name');
        $this->expect(';');

        return (new FieldDecl([...$modifiers, 'event'], $eventType, $declarators, false))->at($start);
    }

    /**
     * Name(parameters), an optional ": base(...)" or ": this(...)" initializer, then the body; a static constructor
     * when the modifiers say static.
     *
     * @param list<string> $modifiers
     */
    private function parseConstructor(Token $start, array $modifiers, string $typeName): MethodDecl
    {
        $nameToken = $this->advance();
        $params = $this->parseParameterList();
        $initializer = null;
        $initializerArgs = [];
        $colon = $this->current();
        $keyword = null;
        if ($this->accept(':')) {
            $kind = $keyword = $this->current();
            if (!$kind->is('base') && !$kind->is('this')) {
                throw $this->error("'base' or 'this' expected", $kind);
            }
            $this->advance();
            $initializer = $kind->text();
            $initializerArgs = $this->parseArgumentList();
        }
        [$body, $exprBody] = $this->parseMethodBody();
        $kind = in_array('static', $modifiers, true) ? 'static_constructor' : 'constructor';

        $constructor = (new MethodDecl($modifiers, null, $typeName, [], $params, $body, $exprBody, $kind, $initializer, $initializerArgs, []))->at($start)->named($nameToken);
        if ($initializer !== null) {
            $constructor->initializerColon = $colon;
            $constructor->initializerKeyword = $keyword;
        }

        return $constructor;
    }

    /**
     * A member that starts with its type (void, or a type after an optional "ref" or "ref readonly"): an operator, an
     * indexer, a method, a property or field(s). An indexer, method or property may name the interface it implements
     * explicitly (IShape.Area, IList<T>.this[int i]).
     *
     * @param list<string> $modifiers
     */
    private function parseTypedMember(Token $start, array $modifiers, string $typeName, string $typeKind): Node
    {
        $token = $this->current();
        $returnsRef = $this->accept('ref') !== null;
        if ($returnsRef) {
            $this->accept('readonly');
        }
        if ($token->is('void')) {
            $this->advance();
            $type = (new TypeRef('void', [], false))->at($token);
        } else {
            $type = $this->parseType();
        }

        if ($this->check('operator')) {
            $this->advance();

            return $this->parseOperator($start, $modifiers, null, $type, $typeName, $typeKind);
        }
        if ($this->check('this')) {
            return $this->parseIndexer($start, $modifiers, $type, $typeKind);
        }

        $explicit = $this->parseExplicitInterface();
        if ($explicit !== null && $this->check('this')) {
            $indexer = $this->parseIndexer($start, $modifiers, $type, $typeKind);
            foreach ($indexer->members as $accessor) {
                if ($accessor instanceof MethodDecl) {
                    $accessor->explicitInterface = $explicit;
                }
            }

            return $indexer;
        }
        $nameToken = $this->expectIdentifier('member name');

        if ($this->check('(') || $this->check('<')) {
            return $this->parseMethod($start, $modifiers, $type, $nameToken, $explicit, $returnsRef);
        }
        if ($this->check('{') || $this->check('=>')) {
            return $this->parseProperty($start, $modifiers, $type, $nameToken, $explicit);
        }

        return $this->parseFields($start, $modifiers, $type, $nameToken, $typeKind);
    }

    /**
     * A method after its name: type parameters, parameters, where constraints and the body, which is async code when
     * the method is async. The local functions in the body get the method's type parameters.
     *
     * @param list<string> $modifiers
     */
    private function parseMethod(Token $start, array $modifiers, TypeRef $type, Token $nameToken, ?TypeRef $explicit, bool $returnsRef): MethodDecl
    {
        $typeParams = $this->check('<') ? $this->parseTypeParameterList() : [];
        $params = $this->parseParameterList();
        $constraints = $this->parseConstraints();
        $this->enclosingTypeParams = $typeParams;
        try {
            [$body, $exprBody] = $this->inAsyncContext(in_array('async', $modifiers, true), fn(): array => $this->parseMethodBody());
        } finally {
            $this->enclosingTypeParams = [];
        }

        $method = (new MethodDecl($modifiers, $type, $nameToken->text(), $typeParams, $params, $body, $exprBody, 'method', null, [], $constraints))->at($start)->named($nameToken)->implementing($explicit);
        $method->returnsRef = $returnsRef;

        return $method;
    }

    /**
     * A property after its name: an expression body (=> value;), or accessors ({ get; set; }) with an optional
     * initializer (= value;).
     *
     * @param list<string> $modifiers
     */
    private function parseProperty(Token $start, array $modifiers, TypeRef $type, Token $nameToken, ?TypeRef $explicit): PropertyDecl
    {
        if ($this->accept('=>')) {
            $expr = $this->parseExpression();
            $this->expect(';');

            return (new PropertyDecl($modifiers, $type, $nameToken->text(), [], $expr, null))->at($start)->named($nameToken)->implementing($explicit);
        }
        $accessors = $this->parseAccessors();
        $init = null;
        if ($this->accept('=')) {
            $init = $this->parseVariableInitializer();
            $this->expect(';');
        }

        return (new PropertyDecl($modifiers, $type, $nameToken->text(), $accessors, null, $init))->at($start)->named($nameToken)->implementing($explicit);
    }

    /**
     * Field(s) after the first name: "int a = 1, b;" (a constant with const). An interface cannot have fields.
     *
     * @param list<string> $modifiers
     */
    private function parseFields(Token $start, array $modifiers, TypeRef $type, Token $nameToken, string $typeKind): FieldDecl
    {
        $declarators = $this->parseFieldDeclarators($nameToken, 'field name');
        $this->expect(';');

        if ($typeKind === 'interface') {
            throw $this->error('Interfaces cannot contain fields', $nameToken);
        }

        return (new FieldDecl($modifiers, $type, $declarators, in_array('const', $modifiers, true)))->at($start);
    }

    /**
     * The declarators of a field or field-like event from its first name on: each name with an optional initializer,
     * separated by commas. $what is what a further name is called in the error when one is missing.
     *
     * @return list<VarDeclarator>
     */
    private function parseFieldDeclarators(Token $first, string $what): array
    {
        $declarators = [];
        $declToken = $first;
        while (true) {
            $init = $this->accept('=') ? $this->parseVariableInitializer() : null;
            $declarators[] = (new VarDeclarator($declToken->text(), $init))->at($declToken);
            if (!$this->accept(',')) {
                break;
            }
            $declToken = $this->expectIdentifier($what);
        }

        return $declarators;
    }

    /**
     * ~Name() { ... }: runs when the object is freed (compiled to PHP's __destruct).
     *
     * @param list<string> $modifiers
     */
    private function parseFinalizer(Token $start, array $modifiers, string $typeName, string $typeKind): MethodDecl
    {
        $tilde = $this->advance();
        $name = $this->expectIdentifier('type name');
        // (C# reports a finalizer at its name, after the "~".)
        if ($modifiers !== []) {
            throw $this->error("The modifier '{$modifiers[0]}' is not valid for this item", $name, 'SP0106');
        }
        if ($name->text() !== $typeName) {
            throw $this->error('Name of destructor must match name of type', $name, 'SP0574');
        }
        if ($typeKind === 'struct' || $typeKind === 'interface') {
            throw $this->error('Only class types can contain destructors', $name, 'SP0575');
        }
        $this->expect('(');
        if (!$this->check(')')) {
            throw $this->error("')' expected (a finalizer has no parameters)", $this->current(), 'SP1026');
        }
        $this->expect(')');
        [$body, $exprBody] = $this->parseMethodBody();

        return (new MethodDecl([], null, '~' . $typeName, [], [], $body, $exprBody, 'finalizer', null, [], []))->at($tilde)->named($name);
    }

    /** "IShape." or "IEnumerable<int>." before the name of a member: the interface it implements explicitly. */
    private function parseExplicitInterface(): ?TypeRef
    {
        $at = $this->current();
        $name = '';
        $args = [];
        while ($this->current()->isIdentifier()) {
            $start = $this->pos;
            $segment = $this->advance()->text();
            $segmentArgs = $this->check('<') ? $this->tryParseTypeArgumentList() ?? [] : [];
            if (!$this->accept('.')) {
                $this->pos = $start;
                break;
            }
            $name .= ($name === '' ? '' : '.') . $segment;
            $args = $segmentArgs;
        }

        return $name === '' ? null : (new TypeRef($name, $args, false))->at($at);
    }

    /**
     * T this[int i] { get { ... } set { ... } }: the methods it stands for, get_Item(int i) and set_Item(int i, T value).
     *
     * @param list<string> $modifiers
     */
    private function parseIndexer(Token $start, array $modifiers, TypeRef $type, string $typeKind): ExtensionBlock
    {
        $keyword = $this->expect('this');
        $params = $this->parseParameterList('[', ']');
        if ($params === []) {
            throw $this->error('Indexers must have at least one parameter', $start, 'SP1551');
        }
        if (in_array('static', $modifiers, true)) {
            throw $this->error("The modifier 'static' is not valid for this item", $keyword, 'SP0106');
        }
        if ($this->accept('=>')) {
            $expression = $this->parseExpression();
            $this->expect(';');

            return (new ExtensionBlock([$this->indexerGetter($modifiers, $type, $params, null, $expression, $start)]))->at($start);
        }
        $methods = [];
        foreach ($this->parseAccessors() as $accessor) {
            // A modifier of the accessor (private set) replaces the indexer's.
            $own = $accessor->modifiers === [] ? $modifiers : [...array_diff($modifiers, ['public', 'private', 'protected', 'internal']), ...$accessor->modifiers];
            if ($accessor->body === null && $accessor->exprBody === null && $typeKind !== 'interface' && !in_array('abstract', $modifiers, true)) {
                throw $this->error("'this[].{$accessor->kind}' must declare a body because it is not marked abstract, extern, or partial", $start, 'SP0501');
            }
            $methods[] = $accessor->kind === 'get'
                ? $this->indexerGetter($own, $type, $params, $accessor->body, $accessor->exprBody, $accessor)
                : (new MethodDecl($own, (new TypeRef('void', [], false))->at($accessor), 'set_Item', [], [...$params, (new Parameter('value', $type, null, null))->at($accessor)], $accessor->body, $accessor->exprBody, 'method', null, [], []))->at($accessor);
        }

        return (new ExtensionBlock($methods))->at($start);
    }

    /**
     * @param list<string> $modifiers
     * @param list<Parameter> $params
     */
    private function indexerGetter(array $modifiers, TypeRef $type, array $params, ?Block $body, ?Expr $expression, Token|Node $at): MethodDecl
    {
        return (new MethodDecl($modifiers, $type, 'get_Item', [], $params, $body, $expression, 'method', null, [], []))->at($at);
    }

    /** @param list<string> $modifiers */
    private function parseEventAccessors(Token $start, array $modifiers, TypeRef $type, Token $name, string $typeName): ExtensionBlock
    {
        $this->expect('{');
        $members = [(new EventDecl($modifiers, $type, $name->text()))->at($name)->named($name)];
        while (!$this->check('}')) {
            $this->skipAttributes();
            $kind = $this->expectIdentifier('add or remove');
            if (!in_array($kind->text(), ['add', 'remove'], true)) {
                throw $this->error('An add or remove accessor expected', $kind, 'SP1055');
            }
            [$body, $exprBody] = $this->parseMethodBody();
            $value = (new Parameter('value', $type, null, null))->at($kind);
            $members[] = (new MethodDecl($modifiers, (new TypeRef('void', [], false))->at($kind), $kind->text() . '_' . $name->text(), [], [$value], $body, $exprBody, 'method', null, [], []))->at($kind);
        }
        $this->expect('}');
        if (count($members) < 3) {
            throw $this->error("'$typeName.{$name->text()}': event property must have both add and remove accessors", $name, 'SP0065');
        }

        return (new ExtensionBlock($members))->at($start);
    }

    /**
     * static T operator +(T a, T b) and static implicit operator int(T a): the static method it stands for.
     *
     * @param list<string> $modifiers
     */
    private function parseOperator(Token $start, array $modifiers, ?string $conversion, TypeRef $type, string $typeName, string $typeKind): MethodDecl
    {
        $token = $this->current();
        // (Where C# reports an error of the operator: at its token, a conversion's at its type.)
        $at = $conversion === null ? $token : $type;
        $symbol = '';
        if ($conversion === null) {
            $symbol = $this->advance()->text();
            while (in_array($symbol, ['>', '>>'], true) && $this->check('>') && $token->touches($this->current())) {
                $token = $this->advance();
                $symbol .= '>';
            }
        }
        $params = $this->parseParameterList();
        $name = $conversion ?? self::OPERATOR_METHODS[count($params)][$symbol] ?? null;
        if ($name === null) {
            throw isset(self::OPERATOR_METHODS[1][$symbol]) || isset(self::OPERATOR_METHODS[2][$symbol])
                ? $this->error("Overloaded operator '$symbol' takes one or two parameters", $token, isset(self::OPERATOR_METHODS[2][$symbol]) ? 'SP1534' : 'SP1535')
                : $this->error('Overloadable operator expected', $token, 'SP1020');
        }
        $shown = $conversion === null ? $symbol : 'conversion';
        if (!in_array('static', $modifiers, true) || (!in_array('public', $modifiers, true) && $typeKind !== 'interface')) {
            $signature = $conversion === null ? '(' . implode(', ', array_map(static fn(Parameter $p): string => $p->type?->text() ?? '', $params)) . ')' : '';
            throw $this->error("User-defined operator '$typeName.operator $shown$signature' must be declared static and public", $at, 'SP0558');
        }
        foreach ($params as $param) {
            if ($param->modifier !== null && $param->modifier !== 'in') {
                throw $this->errorAt('ref and out are not valid in this context', $param, 'SP0631');
            }
        }
        $own = static fn(?TypeRef $t): bool => $t !== null && ($t->name === $typeName || str_ends_with($t->name, '.' . $typeName));
        $mentions = $typeKind === 'interface' || array_filter($params, static fn(Parameter $p): bool => $own($p->type)) !== [];
        if (!$mentions && !($conversion !== null && $own($type))) {
            throw $conversion !== null
                ? $this->error('User-defined conversion must convert to or from the enclosing type', $at, 'SP0556')
                : $this->error(count($params) === 1 ? 'The parameter of a unary operator must be the containing type' : 'One of the parameters of a binary operator must be the containing type', $at, count($params) === 1 ? 'SP0562' : 'SP0563');
        }
        [$body, $exprBody] = $this->parseMethodBody();

        $method = (new MethodDecl($modifiers, $type, $name, [], $params, $body, $exprBody, 'method', null, [], []))->at($start);
        [$method->nameLine, $method->nameColumn] = [$at->line, $at->column];

        return $method;
    }

    /**
     * extension(string s) { ... } / extension<T>(IEnumerable<T> items) { ... } / extension(string) { ... }:
     * C# 14 extension members, lowered to static methods of the enclosing class (see ExtensionBlock).
     */
    private function parseExtensionBlock(string $typeName): ExtensionBlock
    {
        $keyword = $this->advance();
        $typeParams = $this->check('<') ? $this->parseTypeParameterList() : [];
        $this->expect('(');
        $receiverType = $this->parseType();
        $receiverName = $this->current()->isIdentifier() ? $this->advance()->text() : null;
        $this->expect(')');
        $constraints = $this->parseConstraints();
        $this->expect('{');
        $members = [];
        while (!$this->check('}') && !$this->atEnd()) {
            $member = $this->parseMember($typeName, 'extension');
            $lowered = $this->lowerExtensionMember($member, $receiverType, $receiverName, $typeParams, $constraints);
            [$lowered->nameLine, $lowered->nameColumn] = [$member->nameLine, $member->nameColumn];
            $lowered->extensionKeyword = $keyword;
            $members[] = $lowered;
        }
        $this->expect('}');

        return (new ExtensionBlock($members))->at($keyword);
    }

    /**
     * @param list<string> $typeParams the extension block's type parameters
     * @param array<string, list<TypeRef>> $constraints
     */
    private function lowerExtensionMember(Node $member, TypeRef $receiverType, ?string $receiverName, array $typeParams, array $constraints): MethodDecl
    {
        if ($member instanceof MethodDecl && $member->kind === 'method') {
            $static = in_array('static', $member->modifiers, true);
            $allTypeParams = [...$typeParams, ...$member->typeParams];
            $allConstraints = [...$constraints, ...$member->constraints];
            if ($static) {
                return (new MethodDecl($member->modifiers, $member->returnType, $member->name, $allTypeParams, $member->params, $member->body, $member->exprBody, 'method', null, [], $allConstraints, $receiverType))->at($member);
            }
            $receiver = $this->extensionReceiver($receiverType, $receiverName, $member);

            return (new MethodDecl([...$member->modifiers, 'static'], $member->returnType, $member->name, $allTypeParams, [$receiver, ...$member->params], $member->body, $member->exprBody, 'method', null, [], $allConstraints))->at($member);
        }
        if ($member instanceof PropertyDecl) {
            if ($member->init !== null) {
                throw $this->errorAt('An extension property cannot have an initializer: it has no storage', $member, 'SP9282');
            }
            [$body, $exprBody] = [null, $member->exprBody];
            foreach ($member->accessors as $accessor) {
                if ($accessor->kind !== 'get') {
                    throw $this->errorAt("Extension properties with a '{$accessor->kind}' accessor are not supported; declare a method instead", $accessor, 'SP1010');
                }
                if ($accessor->body === null && $accessor->exprBody === null) {
                    // (An auto-property, which would need storage.)
                    throw $this->error('This member is not allowed in an extension block', $this->nameOf($member), 'SP9282');
                }
                [$body, $exprBody] = [$accessor->body, $accessor->exprBody];
            }
            if ($body === null && $exprBody === null) {
                throw $this->errorAt('An extension property must have a get accessor with a body', $member, 'SP9282');
            }
            $static = in_array('static', $member->modifiers, true);
            $params = $static ? [] : [$this->extensionReceiver($receiverType, $receiverName, $member)];
            $modifiers = $static ? $member->modifiers : [...$member->modifiers, 'static'];

            return (new MethodDecl($modifiers, $member->type, 'get_' . $member->name, $typeParams, $params, $body, $exprBody, 'method', null, [], $constraints, $static ? $receiverType : null, $member->name))->at($member);
        }

        throw $this->error('This member is not allowed in an extension block', $this->nameOf($member), 'SP9282');
    }

    private function extensionReceiver(TypeRef $type, ?string $name, Node $member): Parameter
    {
        if ($name === null) {
            $shown = $member instanceof MethodDecl || $member instanceof PropertyDecl ? $member->name : '';
            throw $this->error("'$shown': cannot declare instance members in an extension block with an unnamed receiver parameter", $this->nameOf($member), 'SP9303');
        }

        return (new Parameter($name, $type, null, 'this'))->at($type);
    }

    /** @return array{0: ?Block, 1: ?Expr} */
    private function parseMethodBody(): array
    {
        if ($this->accept(';')) {
            return [null, null];
        }
        if ($this->accept('=>')) {
            $expr = $this->parseExpression();
            $this->expect(';');

            return [null, $expr];
        }

        return [$this->parseBlock(), null];
    }

    /** @return list<Accessor> */
    private function parseAccessors(): array
    {
        $this->expect('{');
        $accessors = [];
        while (!$this->check('}')) {
            $this->skipAttributes();
            $start = $this->current();
            $modifiers = $this->parseModifiers();
            $kind = $this->current();
            if (!$kind->isIdentifier('get') && !$kind->isIdentifier('set') && !$kind->isIdentifier('init')) {
                throw $this->error("A get, set or init accessor expected", $kind);
            }
            $this->advance();
            $body = null;
            $exprBody = null;
            if ($this->accept('=>')) {
                $exprBody = $this->parseExpression();
                $this->expect(';');
            } elseif ($this->check('{')) {
                $body = $this->parseBlock();
            } else {
                $this->expect(';');
            }
            $accessors[] = (new Accessor($kind->text(), $modifiers, $body, $exprBody))->at($start);
        }
        $this->expect('}');

        return $accessors;
    }

    /** @return list<Parameter> */
    private function parseParameterList(string $open = '(', string $close = ')'): array
    {
        $this->expect($open);
        $params = [];
        while (!$this->check($close)) {
            $attributes = $this->parseAttributes();
            $callerInfo = $this->callerInfoAttribute($attributes);
            $start = $this->current();
            $modifier = null;
            // "this" marks the receiver of an extension method; the Declarator checks where it may be.
            if ($this->check('ref') || $this->check('out') || $this->check('in') || $this->check('params') || $this->check('this')) {
                $modifier = $this->advance()->text();
            }
            $type = $this->parseType();
            $name = $this->expectIdentifier('parameter name');
            $default = $this->accept('=') ? $this->parseExpression() : null;
            $param = (new Parameter($name->text(), $type, $default, $modifier, $callerInfo))->at($start)->named($name);
            $param->attributes = $attributes;
            $params[] = $param;
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect($close);

        return $params;
    }

    /**
     * [CallerMemberName] and the other caller-info attributes of a parameter: see Parameter::$callerInfo.
     *
     * @param list<AttributeNode> $attributes
     * @return array{0: string, 1: ?string}|null
     */
    private function callerInfoAttribute(array $attributes): ?array
    {
        foreach ($attributes as $attribute) {
            foreach (['MemberName', 'LineNumber', 'FilePath', 'ArgumentExpression'] as $kind) {
                if ($attribute->is("Caller$kind")) {
                    return [$kind, $attribute->text()];
                }
            }
        }

        return null;
    }
}
