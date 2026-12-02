<?php

declare(strict_types=1);

namespace SharpPhp\Parser\Concerns;

use SharpPhp\Lexer\Token;
use SharpPhp\Lexer\TokenType;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\AssignExpr;
use SharpPhp\Syntax\AttributeNode;
use SharpPhp\Syntax\Block;
use SharpPhp\Syntax\EnumMember;
use SharpPhp\Syntax\ExprStmt;
use SharpPhp\Syntax\ExtensionBlock;
use SharpPhp\Syntax\FieldDecl;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\NodeFinder;
use SharpPhp\Syntax\Parameter;
use SharpPhp\Syntax\PropertyDecl;
use SharpPhp\Syntax\ThisExpr;
use SharpPhp\Syntax\TypeDecl;
use SharpPhp\Syntax\TypeRef;
use SharpPhp\Syntax\UsingDirective;
use SharpPhp\Syntax\VarDeclarator;

/**
 * Declarations outside the members of a type: using directives, attributes, modifiers, and type declarations
 * (class, struct, interface, enum, record and delegate) with their type parameters, where constraints, base list,
 * enum body and primary constructor.
 *
 * @internal part of {@see \SharpPhp\Parser\Parser}
 */
trait ParsesDeclarations
{
    private const MODIFIERS = [
        'public', 'private', 'protected', 'internal', 'static', 'abstract', 'sealed', 'readonly', 'override',
        'virtual', 'const', 'extern', 'unsafe', 'volatile', 'new',
    ];

    private const CONTEXTUAL_MODIFIERS = ['partial', 'async', 'required', 'file'];

    /** @return list<UsingDirective> */
    private function parseUsings(): array
    {
        $usings = [];
        while (($this->check('using') && !$this->peek(1)->is('(') && !$this->peek(1)->isIdentifier('var')) || ($this->current()->isIdentifier('global') && $this->peek(1)->is('using'))) {
            $global = $this->current()->isIdentifier('global');
            if ($global) {
                $this->advance();
            }
            $token = $this->advance();
            $static = $this->accept('static') !== null;
            $alias = null;
            if ($this->current()->isIdentifier() && $this->peek(1)->is('=')) {
                $alias = $this->advance()->text();
                $this->advance();
            }
            $type = null;
            if ($alias !== null) {
                $type = $this->parseType();
                $name = $type->name;
                $type = $type->args !== [] || $type->nullable ? $type : null;
            } else {
                $name = $this->parseQualifiedName();
            }
            $this->expect(';');
            $usings[] = (new UsingDirective($name, $alias, $static, $global, $type))->at($token);
        }

        return $usings;
    }

    private function parseQualifiedName(): string
    {
        $name = $this->expectIdentifier()->text();
        while ($this->check('.') && $this->peek(1)->isIdentifier()) {
            $this->advance();
            $name .= '.' . $this->advance()->text();
        }

        return $name;
    }

    /**
     * "using var r = ...;", "using (...)" and "using Stream s = ...;" are statements (also in top-level
     * code after other statements); "using System;" and "using A = B;" are directives.
     */
    private function isUsingStatement(): bool
    {
        if ($this->peek(1)->is('(') || ($this->peek(1)->isIdentifier('var') && $this->peek(2)->isIdentifier())) {
            return true;
        }
        $start = $this->pos;
        $this->advance();
        try {
            return $this->tryParseType() !== null && $this->current()->isIdentifier();
        } finally {
            $this->pos = $start;
        }
    }

    private function isTypeDeclarationStart(): bool
    {
        $i = 0;
        while ($this->peek($i)->is('[')) {
            $i = $this->skipBalancedFrom($i);
        }
        while ($this->isModifierAt($i)) {
            $i++;
        }
        $token = $this->peek($i);

        return $token->is('class') || $token->is('struct') || $token->is('interface') || $token->is('enum')
            || ($token->isIdentifier('record') && ($this->peek($i + 1)->isIdentifier() || $this->peek($i + 1)->is('class') || $this->peek($i + 1)->is('struct')))
            // delegate int Transform(int x); (not an anonymous method: delegate (int x) { ... })
            || ($token->is('delegate') && !$this->peek($i + 1)->is('(') && !$this->peek($i + 1)->is('{'));
    }

    private function isModifierAt(int $i): bool
    {
        $token = $this->peek($i);
        if ($token->type === TokenType::Keyword && in_array($token->value, self::MODIFIERS, true)) {
            return true;
        }

        return $token->type === TokenType::Identifier
            && in_array($token->value, self::CONTEXTUAL_MODIFIERS, true)
            && ($this->peek($i + 1)->type === TokenType::Keyword || $this->peek($i + 1)->isIdentifier());
    }

    /** @return list<string> */
    private function parseModifiers(): array
    {
        $modifiers = [];
        while ($this->isModifierAt(0)) {
            $token = $this->advance();
            if (in_array($token->value, ['extern', 'unsafe', 'volatile'], true)) {
                throw $this->error("The '{$token->value}' modifier is not supported", $token, 'SP1010');
            }
            $modifiers[] = $token->text();
        }

        return $modifiers;
    }

    /**
     * [Obsolete("text"), Table(Name = "users")] [property: JsonIgnore]
     *
     * @return list<AttributeNode>
     */
    private function parseAttributes(): array
    {
        $attributes = [];
        while ($this->check('[')) {
            $this->advance();
            $target = null;
            if ($this->peek(1)->is(':')) {
                $target = $this->advance()->text();
                $this->advance();
            }
            while (!$this->check(']')) {
                $token = $this->current();
                $name = $this->parseType();
                $args = [];
                $properties = [];
                foreach ($this->check('(') ? $this->parseArgumentList() : [] as $argument) {
                    if ($argument->value instanceof AssignExpr && $argument->value->operator === '=' && $argument->value->target instanceof NameExpr) {
                        $properties[$argument->value->target->name] = $argument->value->value;
                    } else {
                        $args[] = $argument;
                    }
                }
                $attributes[] = (new AttributeNode($name, $args, $properties, $target))->at($token);
                if (!$this->accept(',')) {
                    break;
                }
            }
            $this->expect(']');
        }

        return $attributes;
    }

    /**
     * One type declaration: its attributes and modifiers, then a class, struct, interface, enum, record (record class,
     * record struct) or delegate, with type parameters (in/out only on interfaces), a record's positional parameters or
     * the primary constructor of a class or struct, the base list (with arguments to the base of a record or of a class
     * with a primary constructor), where constraints and the body.
     */
    private function parseTypeDecl(): TypeDecl
    {
        $doc = $this->current()->doc;
        $attributes = $this->parseAttributes();
        $start = $this->current();
        $start->doc ??= $doc;
        $modifiers = $this->parseModifiers();
        $kindToken = $this->current();

        if ($kindToken->is('delegate')) {
            return $this->parseDelegate($start, $modifiers);
        }
        $isRecordStruct = false;
        if ($kindToken->isIdentifier('record')) {
            $this->advance();
            $kind = 'record';
            if ($this->accept('struct')) {
                $kind = 'struct';
                $isRecordStruct = true;
            }
            $this->accept('class');
        } elseif ($kindToken->is('class') || $kindToken->is('struct') || $kindToken->is('interface') || $kindToken->is('enum')) {
            $this->advance();
            $kind = $kindToken->text();
        } else {
            throw $this->error('Type declaration expected (class, interface, enum, struct or record)', $kindToken);
        }

        $nameToken = $this->expectIdentifier('type name');
        $name = $nameToken->text();
        $variance = [];
        $typeParams = $this->check('<') ? $this->parseTypeParameterList($kind === 'interface', $variance) : [];
        $recordParams = ($kind === 'record' || $isRecordStruct) && $this->check('(') ? $this->parseParameterList() : [];
        // class Service(IRepo repo): a primary constructor.
        $primary = in_array($kind, ['class', 'struct'], true) && $this->check('(') ? $this->parseParameterList() : null;
        $baseArgs = null;

        $baseTypes = [];
        if ($this->accept(':')) {
            do {
                $baseTypes[] = $this->parseType();
                if ($this->check('(') && count($baseTypes) === 1 && ($kind === 'record' || $primary !== null)) {
                    $baseArgs = $this->parseArgumentList(); // record B(int X) : A(X), class B(int x) : A(x)
                }
            } while ($this->accept(','));
        }
        $constraints = $this->parseConstraints();

        $members = [];
        $enumMembers = [];
        $nested = [];
        if ($kind === 'enum') {
            $enumMembers = $this->parseEnumBody();
        } elseif (($kind === 'record' || $isRecordStruct || $primary !== null) && $this->accept(';')) {
            // positional record, or a class with a primary constructor, without body
        } else {
            [$members, $nested] = $this->parseTypeBody($name, $kind);
        }

        if ($primary !== null) {
            $members = [...$this->primaryConstructor($name, $primary, $baseArgs, $members, $start), ...$members];
        }

        $type = (new TypeDecl($kind, $name, $modifiers, $typeParams, $baseTypes, $members, $recordParams, $enumMembers, $constraints, $variance, $kind === 'record' ? $baseArgs : null))->at($start)->named($nameToken);
        $type->doc = $start->doc;
        $type->attributes = $attributes;
        $type->nested = $nested;
        $type->isFlags = $type->attribute('Flags') !== null && $kind === 'enum';
        $type->isRecordStruct = $isRecordStruct;

        return $type;
    }

    /**
     * The { ... } of a class, struct, interface or record: its members, where the members of its extension blocks and
     * its local functions become members of the type, and the types nested in it.
     *
     * @return array{0: list<Node>, 1: list<TypeDecl>}
     */
    private function parseTypeBody(string $name, string $kind): array
    {
        $this->expect('{');
        $outerNested = $this->nestedTypes;
        $this->nestedTypes = [];
        $members = [];
        while (!$this->check('}') && !$this->atEnd()) {
            $member = $this->parseMember($name, $kind);
            if ($member instanceof ExtensionBlock) {
                array_push($members, ...$member->members);
            } else {
                $members[] = $member;
            }
            array_push($members, ...$this->takeLocalFunctions([$member]));
        }
        $members = $this->closuresOfClashes($members);
        $this->expect('}');
        $this->accept(';');
        $nested = $this->nestedTypes;
        $this->nestedTypes = $outerNested;

        return [$members, $nested];
    }

    /**
     * <T, in TIn, out TOut>. Variance (in/out) is allowed only where $variant (interfaces), as in C#.
     *
     * @param array<string, 'in'|'out'> $variance the variant parameters, by name
     * @return list<string>
     */
    private function parseTypeParameterList(bool $variant = false, array &$variance = []): array
    {
        $this->expect('<');
        $names = [];
        do {
            $this->skipAttributes();
            $modifier = null;
            if ($this->check('in') || $this->check('out')) {
                $token = $this->advance();
                if (!$variant) {
                    throw $this->error('Invalid variance modifier. Only interface and delegate type parameters can be specified as variant.', $token, 'SP1960');
                }
                $modifier = $token->text() === 'in' ? 'in' : 'out';
            }
            $name = $this->expectIdentifier('type parameter')->text();
            $names[] = $name;
            if ($modifier !== null) {
                $variance[$name] = $modifier;
            }
        } while ($this->accept(','));
        $this->expect('>');

        return $names;
    }

    /**
     * where T : class, IComparable<T>, new()
     *
     * @return array<string, list<TypeRef>> constraints per type parameter; class, struct, new(), notnull
     *     and unmanaged as TypeRefs of those names (see Declarator::SPECIAL_CONSTRAINTS)
     */
    private function parseConstraints(): array
    {
        $constraints = [];
        while ($this->current()->isIdentifier('where')) {
            $this->advance();
            $param = $this->expectIdentifier('type parameter')->text();
            $this->expect(':');
            $constraints[$param] = [];
            do {
                $at = $this->current();
                if ($this->check('class') || $this->check('struct')) {
                    $keyword = $this->advance()->text();
                    $this->accept('?');
                    $constraints[$param][] = (new TypeRef($keyword, [], false))->at($at);
                } elseif ($this->check('new')) {
                    $this->advance();
                    $this->expect('(');
                    $this->expect(')');
                    $constraints[$param][] = (new TypeRef('new()', [], false))->at($at);
                } elseif ($this->current()->isIdentifier('notnull') || $this->current()->isIdentifier('unmanaged')) {
                    $constraints[$param][] = (new TypeRef($this->advance()->text(), [], false))->at($at);
                } else {
                    $constraints[$param][] = $this->parseType();
                }
            } while ($this->accept(','));
        }

        return $constraints;
    }

    /** @return list<EnumMember> */
    private function parseEnumBody(): array
    {
        $this->expect('{');
        $members = [];
        while (!$this->check('}')) {
            $memberDoc = $this->current()->doc;
            $attributes = $this->parseAttributes();
            $token = $this->expectIdentifier('enum member name');
            $value = $this->accept('=') ? $this->parseExpression() : null;
            $member = (new EnumMember($token->text(), $value))->at($token);
            $member->doc = $memberDoc;
            $member->attributes = $attributes;
            $members[] = $member;
            if (!$this->accept(',')) {
                break;
            }
        }
        $this->expect('}');
        $this->accept(';');

        return $members;
    }

    /**
     * delegate TResult Transform<in T, out TResult>(T value);  a type that is a function of that signature,
     * the same as Func<T, TResult> to the compiler (see TypeResolver). Its one member is Invoke.
     *
     * @param list<string> $modifiers
     */
    private function parseDelegate(Token $start, array $modifiers): TypeDecl
    {
        $this->expect('delegate');
        if ($this->check('void')) {
            $voidToken = $this->advance();
            $returnType = (new TypeRef('void', [], false))->at($voidToken);
        } else {
            $returnType = $this->parseType();
        }
        $name = $this->expectIdentifier('delegate name');
        $variance = [];
        $typeParams = $this->check('<') ? $this->parseTypeParameterList(true, $variance) : [];
        $params = $this->parseParameterList();
        $constraints = $this->parseConstraints();
        $this->expect(';');
        $invoke = (new MethodDecl(['public'], $returnType, 'Invoke', [], $params, null, null, 'method', null, [], []))->at($name);

        $type = (new TypeDecl('delegate', $name->text(), $modifiers, $typeParams, [], [$invoke], [], [], $constraints, $variance))->at($start)->named($name);
        $type->doc = $start->doc;

        return $type;
    }

    /**
     * A primary constructor as what it stands for: a constructor, and a private field for each parameter that the
     * members use (field and property initializers see the parameter itself).
     *
     * @param list<Parameter> $params
     * @param list<Argument>|null $baseArgs
     * @param list<Node> $members
     * @return list<Node>
     */
    private function primaryConstructor(string $type, array $params, ?array $baseArgs, array $members, Token $at): array
    {
        $declared = [];
        $bodies = [];
        foreach ($members as $member) {
            if ($member instanceof MethodDecl && $member->kind === 'constructor' && $member->initializer !== 'this') {
                throw $this->error("A constructor declared in a type with parameter list must have 'this' constructor initializer.", $at, 'SP8862');
            }
            foreach ($member instanceof FieldDecl ? $member->declarators : [$member] as $declaration) {
                $declared[] = $declaration->name ?? '';
            }
            // Everything but the initializers.
            if ($member instanceof MethodDecl) {
                $bodies[] = $member;
            } elseif ($member instanceof PropertyDecl) {
                $bodies[] = $member->exprBody;
                array_push($bodies, ...$member->accessors);
            }
        }
        $fields = [];
        $assignments = [];
        foreach ($params as $param) {
            $used = array_filter($bodies, static fn (?Node $body): bool => $body !== null && NodeFinder::contains($body, static fn (Node $n): bool => $n instanceof NameExpr && $n->name === $param->name, true)
                && !($body instanceof MethodDecl && in_array($param->name, array_map(static fn (Parameter $p): string => $p->name, $body->params), true)));
            if ($used === [] || in_array($param->name, $declared, true)) {
                continue;
            }
            $fieldType = $param->type ?? throw new \LogicException('Parameters are typed');
            $fields[] = (new FieldDecl(['private'], $fieldType, [(new VarDeclarator($param->name, null))->at($param)], false))->at($param);
            $target = (new MemberAccessExpr((new ThisExpr())->at($param), $param->name, false, []))->at($param);
            $assignments[] = (new ExprStmt((new AssignExpr('=', $target, (new NameExpr($param->name, []))->at($param)))->at($param)))->at($param);
        }
        $constructor = new MethodDecl(['public'], null, $type, [], $params, (new Block($assignments))->at($at), null, 'constructor', $baseArgs !== null ? 'base' : null, $baseArgs ?? [], []);

        return [...$fields, $constructor->at($at)];
    }

    /** @return list<TypeDecl> */
    private function takeHoistedTypes(): array
    {
        $types = $this->hoistedTypes;
        $this->hoistedTypes = [];

        return $types;
    }
}
