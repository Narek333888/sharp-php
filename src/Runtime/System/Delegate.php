<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Delegate: delegates are PHP closures; combining them makes a closure that calls each in turn
 * (and returns the last result), as C#'s multicast delegates do.
 *
 *   Action log = () => Console.Write("a");
 *   log += () => Console.Write("b");          // Delegate.Combine
 *   log();                                    // ab
 *   log -= first;                             // Delegate.Remove (the last occurrence)
 *   clicked?.Invoke();                        // null when every handler was removed
 */
final class Delegate
{
    /** @var \WeakMap<\Closure, list<\Closure>>|null the parts of each combined delegate */
    private static ?\WeakMap $lists = null;

    /** a + b: null when both are null. */
    public static function combine(?\Closure $a, ?\Closure $b): ?\Closure
    {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }

        return self::of([...self::getInvocationList($a), ...self::getInvocationList($b)]);
    }

    /** a - b: a without the last occurrence of b's list of delegates; null when nothing is left. */
    public static function remove(?\Closure $source, ?\Closure $value): ?\Closure
    {
        if ($source === null || $value === null) {
            return $source;
        }
        $list = self::getInvocationList($source);
        $remove = self::getInvocationList($value);
        $count = count($remove);
        for ($start = count($list) - $count; $start >= 0; $start--) {
            $matches = true;
            for ($i = 0; $i < $count && $matches; $i++) {
                $matches = self::same($list[$start + $i], $remove[$i]);
            }
            if ($matches) {
                array_splice($list, $start, $count);

                return self::of($list);
            }
        }

        return $source;
    }

    /**
     * The delegates a (combined) delegate calls, in order.
     *
     * @return list<\Closure>
     */
    public static function getInvocationList(\Closure $delegate): array
    {
        return self::$lists[$delegate] ?? [$delegate];
    }

    /**
     * handler.DynamicInvoke(args): calls it with the arguments of an object[]; TargetParameterCountException when
     * their number does not fit.
     *
     * @internal the compiler emits it
     * @param Array_<mixed>|list<mixed>|null $args
     */
    public static function dynamicInvoke(\Closure $delegate, Array_|array|null $args): mixed
    {
        $values = $args instanceof Array_ ? $args->items : ($args ?? []);
        $required = (new \ReflectionFunction($delegate))->getNumberOfRequiredParameters();
        $max = (new \ReflectionFunction($delegate))->isVariadic() ? PHP_INT_MAX : (new \ReflectionFunction($delegate))->getNumberOfParameters();
        if (count($values) < $required || count($values) > $max) {
            throw new Reflection\TargetParameterCountException('Parameter count mismatch.');
        }

        return $delegate(...array_values($values));
    }

    /**
     * handler.Method: the method it calls (of a combined delegate, the last one's).
     *
     * @internal the compiler emits it
     */
    public static function method(\Closure $delegate): Reflection\MethodInfo
    {
        $last = self::getInvocationList($delegate);
        $function = new \ReflectionFunction(end($last) ?: $delegate);
        $class = $function->getClosureScopeClass()?->getName();
        $name = $function->getName();
        $lambda = str_contains($name, '{closure');
        $owner = $class !== null ? Type::ofClass($class) : Type::named('Program');
        $static = $function->getClosureThis() === null;
        $csharp = $lambda ? '<' . ($function->getClosureCalledClass()?->getShortName() ?? 'Main') . '>b__0_0' : ucfirst($name);

        return new Reflection\MethodInfo($csharp, $owner, $lambda ? '' : $name, $static);
    }

    /**
     * handler.Target: the object an instance method is called on; null for a static method or lambda that uses no
     * instance.
     *
     * @internal the compiler emits it
     */
    public static function target(\Closure $delegate): ?object
    {
        $last = self::getInvocationList($delegate);

        return (new \ReflectionFunction(end($last) ?: $delegate))->getClosureThis();
    }

    /**
     * Whether it calls one method (not a combination).
     *
     * @internal the compiler emits it
     */
    public static function hasSingleTarget(\Closure $delegate): bool
    {
        return count(self::getInvocationList($delegate)) === 1;
    }

    /**
     * Delegate.RemoveAll(source, value): source without every occurrence of value.
     */
    public static function removeAll(?\Closure $source, ?\Closure $value): ?\Closure
    {
        if ($source === null || $value === null) {
            return $source;
        }

        return self::of(array_values(array_filter(self::getInvocationList($source), static fn (\Closure $d): bool => $d !== $value && !self::same($d, $value))));
    }

    /** @param list<\Closure> $list */
    private static function of(array $list): ?\Closure
    {
        if ($list === []) {
            return null;
        }
        if (count($list) === 1) {
            return $list[0];
        }
        $combined = static function (mixed ...$args) use ($list): mixed {
            $result = null;
            foreach ($list as $delegate) {
                $result = $delegate(...$args);
            }

            return $result;
        };
        self::$lists ??= new \WeakMap();
        self::$lists[$combined] = $list;

        return $combined;
    }

    /**
     * Two delegates are equal when they are the same closure or call the same method on the same
     * object: button.Clicked -= OnClick removes what button.Clicked += OnClick added, although each
     * mention of OnClick makes a new closure.
     */
    private static function same(\Closure $a, \Closure $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $fa = new \ReflectionFunction($a);
        $fb = new \ReflectionFunction($b);
        if ($fa->isClosure() && str_contains($fa->getName(), '{closure')) {
            return false; // a lambda: only the same one is equal
        }

        return $fa->getName() === $fb->getName()
            && $fa->getClosureThis() === $fb->getClosureThis()
            && $fa->getClosureScopeClass()?->getName() === $fb->getClosureScopeClass()?->getName();
    }
}
