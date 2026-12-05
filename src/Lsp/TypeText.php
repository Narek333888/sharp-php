<?php

declare(strict_types=1);

namespace SharpPhp\Lsp;

use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\SymbolTable;
use SharpPhp\Semantics\Type;

/**
 * Types as C# source writes them in a given file: keywords for the built-in types (int, decimal, object), short
 * names for the types of namespaces in scope, and the namespaces of the others, for the using directives that
 * code generated there needs.
 */
final class TypeText
{
    /** @var array<string, true> namespaces that the generated code needs a using directive for */
    public array $needed = [];

    /** @var array<string, true> */
    private readonly array $inScope;

    /** @param list<string> $inScope namespaces whose types need no qualifier */
    public function __construct(private readonly ?SymbolTable $symbols, array $inScope)
    {
        $this->inScope = array_fill_keys($inScope, true);
    }

    public function of(Type $type): string
    {
        $text = match ($type->kind) {
            'int' => $type->integralName() === Type::UNSIZED ? 'int' : $type->integralName(),
            'float' => $type->floatingName() === Type::UNSIZED ? 'double' : $type->floatingName(),
            'string', 'char', 'bool', 'void' => $type->kind,
            'mixed', 'null' => 'object',
            'typeparam' => (string) $type->param,
            'array' => $type->isPhpArray() ? 'array' : $this->array($type),
            'iterable' => $type->isNonGeneric() ? $this->nonGeneric($type->collectionInterface()) : $type->collectionInterface() . '<' . $this->of($type->element()) . '>',
            'closure' => $this->delegate($type),
            'class' => $type->isTuple() ? $this->tuple($type) : $this->class($type),
            default => $type->describe(),
        };

        // object? (C#'s object, made nullable), not the type of an untyped PHP value.
        return $type->nullable && ($type->kind !== 'mixed' || $type->isObject()) && $type->kind !== 'null' ? $text . '?' : $text;
    }

    /** IEnumerable, ICollection, IList of System.Collections (imported with a using, as for a class). */
    private function nonGeneric(string $name): string
    {
        if (!isset($this->inScope['System.Collections'])) {
            $this->needed['System.Collections'] = true;
        }

        return $name;
    }

    private function array(Type $type): string
    {
        $suffix = '';
        do {
            $suffix .= '[' . str_repeat(',', $type->rank() - 1) . ']';
            $type = $type->element();
        } while ($type->isArray() && !$type->nullable);

        return $this->of($type) . $suffix;
    }

    private function delegate(Type $type): string
    {
        if ($type->args === []) {
            return 'Delegate';
        }
        $return = $type->closureReturn();
        $args = array_slice($type->args, 0, -1);
        if ($return->kind !== 'void') {
            $args[] = $return;
        }
        $base = $return->kind === 'void' ? 'Action' : 'Func';

        return $args === [] ? $base : $base . '<' . implode(', ', array_map($this->of(...), $args)) . '>';
    }

    private function tuple(Type $type): string
    {
        $names = $type->tupleNames();

        return '(' . implode(', ', array_map(fn(Type $t, ?string $n): string => $this->of($t) . ($n !== null ? " $n" : ''), $type->args, $names)) . ')';
    }

    private function class(Type $type): string
    {
        $fqn = ltrim((string) $type->class, '\\');
        $keyword = match (Names::csharpName($fqn)) {
            'System.Decimal' => 'decimal',
            'System.Object' => 'object',
            'System.String' => 'string',
            default => null,
        };
        if ($keyword !== null) {
            return $keyword;
        }
        // A nested type is named by the types around it: Order.Line.
        $symbol = $this->symbols?->find($fqn);
        $name = $symbol?->shortName() ?? substr((string) strrchr('.' . Names::csharpName($fqn), '.'), 1);
        $namespace = $symbol?->csharpNamespace() ?? (string) substr(Names::csharpName($fqn), 0, max(0, strlen(Names::csharpName($fqn)) - strlen($name) - 1));
        for ($container = $symbol?->container; $container !== null;) {
            $outer = $this->symbols->find(str_replace('.', '\\', $container)); // a container: $symbol was found
            if ($outer === null) {
                break;
            }
            $name = $outer->shortName() . '.' . $name;
            $namespace = $outer->csharpNamespace();
            $container = $outer->container;
        }
        // (A generic class's own name has no arity in C#.)
        $name = (string) preg_replace('/`\d+$/', '', $name);
        if ($namespace !== '' && !isset($this->inScope[$namespace])) {
            $this->needed[$namespace] = true;
        }

        return $name . ($type->args !== [] ? '<' . implode(', ', array_map($this->of(...), $type->args)) . '>' : '');
    }
}
