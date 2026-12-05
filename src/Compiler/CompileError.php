<?php

declare(strict_types=1);

namespace SharpPhp\Compiler;

use RuntimeException;

/**
 * Thrown by the lexer, parser and emitter; carries a single diagnostic.
 */
final class CompileError extends RuntimeException
{
    public function __construct(public readonly Diagnostic $diagnostic)
    {
        parent::__construct($diagnostic->format());
    }

    /** @param int $length how many characters it marks: the whole of "IEnumerable<int>"; 0 for the word at the column */
    public static function at(string $code, string $message, ?SourceFile $file, int $line, int $column, int $length = 0): self
    {
        return new self(new Diagnostic($code, $message, $file, $line, $column, $length));
    }
}
