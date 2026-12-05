<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

/**
 * Which of C#'s collection interfaces (IList, IReadOnlyCollection, ...) a class of the runtime library implements: its
 * "@sharp-collection" tag says so, as they are no PHP interfaces.
 *
 * @internal
 */
final class CollectionTypes
{
    /** @var array<class-string, list<string>> */
    private static array $known = [];

    /** @var array<class-string, list<string>> */
    private static array $nonGeneric = [];

    /** @return list<string> */
    public static function of(object $value): array
    {
        return self::ofClass($value::class);
    }

    /** @return list<string> System.Collections' ICollection and IList, when it implements them ("@sharp-nongeneric") */
    public static function nonGeneric(object $value): array
    {
        return self::nonGenericOfClass($value::class);
    }

    /**
     * @param class-string $class
     * @return list<string>
     */
    public static function ofClass(string $class): array
    {
        return self::$known[$class] ??= array_values(array_unique(self::read($class, 'collection')));
    }

    /**
     * @param class-string $class
     * @return list<string>
     */
    public static function nonGenericOfClass(string $class): array
    {
        return self::$nonGeneric[$class] ??= array_values(array_unique(self::read($class, 'nongeneric')));
    }

    /**
     * @param class-string $class
     * @return list<string>
     */
    private static function read(string $class, string $tag): array
    {
        $found = [];
        foreach ([$class, ...array_values(class_parents($class) ?: []), ...array_values(class_implements($class) ?: [])] as $type) {
            $doc = str_starts_with($type, __NAMESPACE__) ? (string) (new \ReflectionClass($type))->getDocComment() : '';
            if (preg_match('/@sharp-' . $tag . '\s+([^\r\n*]+)/', $doc, $m) === 1) {
                array_push($found, ...array_map(trim(...), explode(',', $m[1])));
            }
        }

        return $found;
    }
}
