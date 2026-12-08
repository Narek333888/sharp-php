<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * Base class of all syntax nodes. Every node knows where it came from.
 */
abstract class Node
{
    public int $line = 0;
    public int $column = 0;

    /** The documentation comment (/// <summary>) of a declaration. */
    public ?string $doc = null;

    /** @var list<AttributeNode> the attributes of a declaration: [Obsolete] */
    public array $attributes = [];

    /** Whether a declaration has the attribute. */
    public function attribute(string $name, ?string $target = null): ?AttributeNode
    {
        foreach ($this->attributes as $attribute) {
            if ($attribute->is($name) && ($attribute->target === null || $attribute->target === $target)) {
                return $attribute;
            }
        }

        return null;
    }

    /** Where a declaration's name is, when the declaration starts before it (its modifiers, its type). */
    public int $nameLine = 0;
    public int $nameColumn = 0;

    public function named(\SharpPhp\Lexer\Token $name): static
    {
        $this->nameLine = $name->line;
        $this->nameColumn = $name->column;

        return $this;
    }

    public function copyNameOf(Node $node): static
    {
        $this->nameLine = $node->nameLine;
        $this->nameColumn = $node->nameColumn;
        $this->doc = $node->doc;
        $this->attributes = $node->attributes;

        return $this;
    }

    /**
     * Where the node starts in the source, where C# reports an error about all of it: the left operand of a + b, the
     * target of x = y, the receiver of list.Count.
     *
     * @return array{int, int} line and column
     */
    public function start(): array
    {
        return [$this->line, $this->column];
    }

    /**
     * Copies the source position from a token or another node.
     */
    public function at(\SharpPhp\Lexer\Token|Node $origin): static
    {
        $this->line = $origin->line;
        $this->column = $origin->column;

        return $this;
    }
}
