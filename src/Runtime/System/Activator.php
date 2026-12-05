<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Activator: objects of a type known at run time.
 */
final class Activator
{
    /**
     * A new object of the type, made with the arguments; Activator.CreateInstance<T>() for a type parameter.
     *
     * @sharp-template T
     * @sharp-reified T $class
     * @sharp-null-params []
     */
    public static function createInstance(Type|null $type = null, mixed ...$args): mixed
    {
        $class = $type?->phpClass() ?? (is_string($args['class'] ?? null) ? $args['class'] : null);
        unset($args['class']);
        if ($class === null || !class_exists($class)) {
            throw new MissingMethodException('Cannot dynamically create an instance of type \'' . ($type->FullName ?? 'T') . '\'.');
        }
        $arguments = count($args) === 1 && ($args[0] ?? null) instanceof Array_ ? $args[0]->items : array_values($args);

        return $arguments === [] ? \SharpPhp\Runtime\Op::create($class) : new $class(...$arguments);
    }
}
