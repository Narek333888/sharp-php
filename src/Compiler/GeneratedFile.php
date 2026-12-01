<?php

declare(strict_types=1);

namespace SharpPhp\Compiler;

/**
 * PHP output for one class of a source file.
 */
final class GeneratedFile
{
    /**
     * @param array<int, int> $lineMap generated line => source line
     * @param list<string> $classes FQNs declared by this file
     * @param array<string, string> $names "class::method" => C# name, for stack traces, where it is not the method's
     *                                     name with a capital
     */
    public function __construct(
        public readonly string $sourcePath,
        public readonly string $code,
        public readonly array $lineMap,
        public readonly array $classes,
        public readonly array $names = [],
    ) {
    }

    /** Where PSR-4 looks for the class: "App/Shop/Order.php". */
    public function path(): string
    {
        return str_replace('\\', '/', $this->classes[0] ?? 'Empty') . '.php';
    }
}
