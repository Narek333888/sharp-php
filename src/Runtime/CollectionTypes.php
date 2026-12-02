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

    /** @return list<string> */
    public static function of(object $value): array
    {
        return self::$known[$value::class] ??= self::read($value::class);
    }

    /**
     * @param class-string $class
     * @return list<string>
     */
    private static function read(string $class): array
    {
        $found = [];
        foreach ([$class, ...array_values(class_parents($class) ?: []), ...array_values(class_implements($class) ?: [])] as $type) {
            $doc = str_starts_with($type, __NAMESPACE__) ? (string) (new \ReflectionClass($type))->getDocComment() : '';
            if (preg_match('/@sharp-collection\s+([^\r\n*]+)/', $doc, $m) === 1) {
                array_push($found, ...array_map(trim(...), explode(',', $m[1])));
            }
        }

        return $found;
    }
}
