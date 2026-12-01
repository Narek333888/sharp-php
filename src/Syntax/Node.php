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

        return $this;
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
