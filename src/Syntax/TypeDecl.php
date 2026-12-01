<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * class / struct / interface / record / enum.
 */
final class TypeDecl extends Node
{
    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        /** @var list<string> */
        public readonly array $modifiers,
        /** @var list<string> */
        public readonly array $typeParams,
        /** @var list<TypeRef> */
        public readonly array $baseTypes,
        /** @var list<Node> */
        public readonly array $members,
        /** @var list<Parameter> */
        public readonly array $recordParams,
        /** @var list<EnumMember> */
        public readonly array $enumMembers,
        /** @var array<string, list<TypeRef>> */
        public readonly array $constraints,
        /** @var array<string, 'in'|'out'> variant type parameters of an interface: IEnumerable<out T> */
        public readonly array $variance = [],
        /** @var list<Argument>|null record B(int X, int Y) : A(X): the arguments of the base record */
        public readonly ?array $baseArgs = null,
    ) {
    }

    /** @var list<TypeDecl> the types declared in it, which TypeLowering lifts to a namespace */
    public array $nested = [];

    /** A [Flags] enum. */
    public bool $isFlags = false;

    /** record struct */
    public bool $isRecordStruct = false;

    /** The type it was declared in, dotted ("App.Order"), for a lifted nested type. */
    public ?string $container = null;

    /** How many of its type parameters are those of the types around it. */
    public int $outerTypeParams = 0;
}
