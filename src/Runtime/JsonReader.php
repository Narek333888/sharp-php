<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\Dictionary;
use SharpPhp\Runtime\System\Collections\Generic\HashSet;
use SharpPhp\Runtime\System\Collections\Generic\List_;
use SharpPhp\Runtime\System\Collections\Generic\Queue;
use SharpPhp\Runtime\System\Collections\Generic\Stack;
use SharpPhp\Runtime\System\DateOnly;
use SharpPhp\Runtime\System\DateTime;
use SharpPhp\Runtime\System\DateTimeOffset;
use SharpPhp\Runtime\System\FormatException;
use SharpPhp\Runtime\System\Guid;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\System\Text\Json\JsonException;
use SharpPhp\Runtime\System\Text\Json\JsonNamingPolicy;
use SharpPhp\Runtime\System\Text\Json\JsonSerializerOptions;
use SharpPhp\Runtime\System\TimeOnly;
use SharpPhp\Runtime\System\TimeSpan;
use SharpPhp\Runtime\System\Version;

/**
 * JSON as C# values. A type is written as the compiler passes it: "int", "?double", "App\Person",
 * "SharpPhp\...\List_<App\Person>", "string[]". Classes of the program list the types of their members in SHARP_TYPES.
 *
 * @internal
 */
final class JsonReader
{
    public function __construct(private readonly JsonSerializerOptions $options) {}

    public function read(mixed $value, string $type, string $path): mixed
    {
        if (str_starts_with($type, '?')) {
            return $value === null ? null : $this->read($value, substr($type, 1), $path);
        }
        // A number with decimals, kept as its text (see exactNumbers()): a decimal gets every digit of it.
        if (is_string($value) && str_starts_with($value, self::NUMBER)) {
            if ($type === 'decimal' || ltrim($type, '\\') === System\Decimal::class) {
                try {
                    return System\Decimal::ofJson(substr($value, 2));
                } catch (System\OverflowException) {
                    throw $this->error($type, $path);
                }
            }
            $value = (float) substr($value, 2);
        }
        if (str_ends_with($type, '[]')) {
            $of = substr($type, 0, -2);

            return $value === null ? null : new Array_($this->items($value, $of, $type, $path), ltrim($of, '?'));
        }
        [$name, $arguments] = self::split($type);

        return match ($name) {
            'mixed', 'object' => $this->untyped($value),
            'int', 'long', 'short', 'byte', 'sbyte', 'uint', 'ulong', 'ushort' => $this->integer($value, $name, $path),
            'double', 'float' => is_int($value) || is_float($value) ? (float) $value : throw $this->error($type, $path),
            // (PHP reads a JSON number as a double: its 15 digits.)
            'decimal', \SharpPhp\Runtime\System\Decimal::class => is_int($value) || is_float($value) ? new \SharpPhp\Runtime\System\Decimal($value) : throw $this->error($type, $path),
            'bool' => is_bool($value) ? $value : throw $this->error($type, $path),
            'string' => $value === null || is_string($value) ? $value : throw $this->error($type, $path),
            'char' => is_string($value) && mb_strlen($value) === 1 ? $value : throw $this->error($type, $path),
            'sequence', List_::class => $value === null ? null : new List_($this->items($value, $arguments[0] ?? 'mixed', $type, $path)),
            HashSet::class => $value === null ? null : new HashSet($this->items($value, $arguments[0] ?? 'mixed', $type, $path)),
            Queue::class => $value === null ? null : new Queue($this->items($value, $arguments[0] ?? 'mixed', $type, $path)),
            Stack::class => $value === null ? null : new Stack($this->items($value, $arguments[0] ?? 'mixed', $type, $path)),
            Dictionary::class => $value === null ? null : $this->dictionary($value, $arguments, $type, $path),
            DateTime::class => $this->parsed($value, DateTime::parse(...), $type, $path),
            DateTimeOffset::class => $this->parsed($value, DateTimeOffset::parse(...), $type, $path),
            DateOnly::class => $this->parsed($value, DateOnly::parse(...), $type, $path),
            TimeOnly::class => $this->parsed($value, TimeOnly::parse(...), $type, $path),
            Version::class => $this->parsed($value, Version::parse(...), $type, $path),
            Guid::class => $this->parsed($value, Guid::parse(...), $type, $path),
            TimeSpan::class => $this->parsed($value, TimeSpan::parse(...), $type, $path),
            System\ValueTuple::class => $this->tuple($value, $arguments, $type, $path),
            default => $this->object($value, $name, $arguments, $type, $path),
        };
    }

    /** @return list<mixed> */
    private function items(mixed $value, string $of, string $type, string $path): array
    {
        if (!is_array($value)) {
            throw $this->error($type, $path);
        }
        $items = [];
        foreach ($value as $i => $item) {
            $items[] = $this->read($item, $of, "{$path}[$i]");
        }

        return $items;
    }

    /**
     * @param list<string> $arguments
     * @return Dictionary<mixed, mixed>
     */
    private function dictionary(mixed $value, array $arguments, string $type, string $path): Dictionary
    {
        if (!$value instanceof \stdClass) {
            throw $this->error($type, $path);
        }
        $result = new Dictionary();
        foreach (get_object_vars($value) as $key => $item) {
            $key = match ($arguments[0] ?? 'string') {
                'int', 'long', 'short', 'byte' => is_numeric($key) ? (int) $key : throw $this->error($type, $path),
                default => (string) $key,
            };
            $result->add($key, $this->read($item, $arguments[1] ?? 'mixed', "$path.$key"));
        }

        return $result;
    }

    private function integer(mixed $value, string $type, string $path): int
    {
        // 3.0 is not an integer to System.Text.Json either.
        if (!is_int($value)) {
            throw $this->error($type, $path);
        }
        try {
            return Op::checked($value, $type);
        } catch (System\OverflowException) {
            throw $this->error($type, $path);
        }
    }

    private function parsed(mixed $value, \Closure $parse, string $type, string $path): mixed
    {
        try {
            return is_string($value) ? $parse($value) : throw $this->error($type, $path);
        } catch (FormatException) {
            throw $this->error($type, $path);
        }
    }

    /** What marks a JSON number that is kept as text. */
    private const string NUMBER = "\0#";

    /**
     * The JSON text with its numbers that have decimals or an exponent written as marked strings, so that a decimal
     * is read with every digit (PHP itself reads them as doubles). Not for a type that is plainly not a decimal's.
     *
     * @internal
     */
    public static function exactNumbers(string $json, string $type): string
    {
        if (in_array(ltrim($type, '?'), ['int', 'long', 'string', 'bool', 'double', 'float'], true) || !preg_match('/\d[.eE]/', $json)) {
            return $json;
        }
        $marked = preg_replace_callback(
            '/"(?:[^"\\\\]++|\\\\.)*+"|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/s',
            static fn(array $m): string => $m[0][0] === '"' || strpbrk($m[0], '.eE') === false ? $m[0] : '"\u0000#' . $m[0] . '"',
            $json,
        );

        return $marked ?? $json;
    }

    private function untyped(mixed $value): mixed
    {
        if (is_array($value)) {
            return new List_(array_map($this->untyped(...), $value));
        }
        if ($value instanceof \stdClass) {
            $result = new Dictionary();
            foreach (get_object_vars($value) as $key => $item) {
                $result->add((string) $key, $this->untyped($item));
            }

            return $result;
        }

        return is_string($value) && str_starts_with($value, self::NUMBER) ? (float) substr($value, 2) : $value;
    }

    /** @param list<string> $typeArguments */
    private function object(mixed $value, string $class, array $typeArguments, string $type, string $path): mixed
    {
        // (A number that no member has: of an enum of the program, which holds it.)
        if (is_subclass_of($class, \BackedEnum::class)) {
            return (is_int($value) ? $class::tryFrom($value) ?? (EnumNumber::holds($class) ? EnumNumber::of($class, $value) : null) : null) ?? throw $this->error($type, $path);
        }
        if (is_subclass_of($class, EnumValue::class)) {
            return is_int($value) ? $class::from($value) : throw $this->error($type, $path);
        }
        if ($value === null) {
            return is_subclass_of($class, ValueType::class) ? throw $this->error($type, $path) : null;
        }
        if (!$value instanceof \stdClass) {
            throw $this->error($type, $path);
        }
        // IDictionary<K, V>, ISet<T>, ...: the collection that implements them.
        $short = substr((string) strrchr('\\' . $class, '\\'), 1);
        if (interface_exists($class) && in_array($short, ['IDictionary', 'IReadOnlyDictionary'], true)) {
            return $this->dictionary($value, $typeArguments, $type, $path);
        }
        if (interface_exists($class) && in_array($short, ['ISet', 'IReadOnlySet'], true)) {
            return new HashSet($this->items($value, $typeArguments[0] ?? 'mixed', $type, $path));
        }
        if (!class_exists($class) || (new \ReflectionClass($class))->isAbstract()) {
            throw new NotSupportedException("Deserialization of interface or abstract types is not supported. Type '" . TypeName::ofClass($class) . "'.");
        }
        /** @var array<string, string> $types */
        $types = defined("$class::SHARP_TYPES") ? constant("$class::SHARP_TYPES") : [];
        /** @var list<string> $typeParams */
        $typeParams = defined("$class::SHARP_TYPE_PARAMS") ? constant("$class::SHARP_TYPE_PARAMS") : [];
        $bound = array_combine($typeParams, array_pad(array_slice($typeArguments, 0, count($typeParams)), count($typeParams), 'mixed'));
        $fixed = [];
        // (Public fields with JsonSerializerOptions.IncludeFields only.)
        if (!$this->options->IncludeFields && defined("$class::SHARP_JSON_PUBLIC_FIELDS")) {
            /** @var list<string> $publicFields */
            $publicFields = constant("$class::SHARP_JSON_PUBLIC_FIELDS");
            $types = array_diff_key($types, array_flip($publicFields));
        }
        foreach ($types as $member => $spec) {
            $fixed[$member] = str_starts_with($spec, '-');
            $types[$member] = (string) preg_replace_callback('/!(\w+)/', static fn(array $m): string => $bound[$m[1]] ?? 'mixed', ltrim($spec, '-'));
        }
        $taken = [];
        foreach ($this->parameters($class) as $parameter) {
            $taken[strtolower($parameter->getName())] = true;
        }
        /** @var array<string, string> $names */
        $names = defined("$class::SHARP_JSON_NAMES") ? constant("$class::SHARP_JSON_NAMES") : [];
        $read = [];
        foreach (get_object_vars($value) as $key => $item) {
            $member = $this->member((string) $key, $types, $names);
            if ($member !== null && (!$fixed[$member] || isset($taken[strtolower($member)]))) {
                $read[$member] = $this->read($item, $types[$member], "$path.$key");
            }
        }
        /** @var list<string> $required */
        $required = defined("$class::SHARP_JSON_REQUIRED") ? constant("$class::SHARP_JSON_REQUIRED") : [];
        $missing = array_diff($required, array_keys($read));
        if ($missing !== []) {
            throw new JsonException("JSON deserialization for type '" . TypeName::ofClass($class) . "' was missing required properties including: '" . implode("', '", array_map(fn(string $m): string => $names[$m] ?? JsonNamingPolicy::apply($this->options->PropertyNamingPolicy, $m), $missing)) . "'.");
        }
        $reflection = new \ReflectionClass($class);
        $arguments = [];
        foreach ($this->parameters($class) as $parameter) {
            $found = null;
            $reified = str_starts_with($parameter->getName(), 'type') ? $bound[substr($parameter->getName(), 4)] ?? null : null;
            if ($reified !== null) {
                $arguments[$parameter->getName()] = $reified;
                continue;
            }
            foreach (array_keys($types) as $member) {
                $found = strcasecmp($member, $parameter->getName()) === 0 ? $member : $found;
            }
            if ($found !== null && array_key_exists($found, $read)) {
                $arguments[$parameter->getName()] = $read[$found];
                unset($read[$found]);
            } elseif (!$parameter->isOptional()) {
                $arguments[$parameter->getName()] = $found !== null ? self::default($types[$found]) : null;
            }
        }
        $object = $arguments === [] && is_subclass_of($class, ValueType::class) ? Op::defaultStruct($class) : new $class(...$arguments);
        foreach ($read as $member => $item) {
            $property = $reflection->getProperty($member);
            if (!$property->isReadOnly() || !$property->isInitialized($object)) {
                $property->setValue($object, $item);
            }
        }

        return $object;
    }

    /**
     * A tuple, whose elements are fields: Item1 to Item7 and Rest (a tuple of the others), read with
     * JsonSerializerOptions.IncludeFields; without, the tuple of the elements' defaults, as .NET reads it.
     *
     * @param list<string> $elements the elements' types
     */
    private function tuple(mixed $value, array $elements, string $type, string $path): System\ValueTuple
    {
        if (!$value instanceof \stdClass) {
            throw $this->error($type, $path);
        }
        $items = [];
        foreach (array_chunk($elements, 7) as $chunk) {
            $fields = $this->options->IncludeFields && $value instanceof \stdClass ? get_object_vars($value) : [];
            $types = [];
            foreach ($chunk as $i => $element) {
                $types['Item' . ($i + 1)] = $element;
            }
            $read = [];
            $rest = null;
            foreach ($fields as $key => $item) {
                $member = $this->member((string) $key, $types, []);
                if ($member !== null) {
                    $read[$member] = $this->read($item, $types[$member], "$path.$key");
                } elseif ($this->member((string) $key, ['Rest' => ''], []) !== null) {
                    $rest = $item;
                }
            }
            foreach ($types as $member => $element) {
                $items[] = array_key_exists($member, $read) ? $read[$member] : self::default($element);
            }
            $path .= '.Rest';
            $value = $rest;
        }

        return new System\ValueTuple($items);
    }

    /** @return list<\ReflectionParameter> the constructor's, unless there are several constructors */
    private function parameters(string $class): array
    {
        $parameters = class_exists($class) ? (new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [] : [];

        return array_values(array_filter($parameters, static fn(\ReflectionParameter $p): bool => !$p->isVariadic()));
    }

    /**
     * @param array<string, string> $types
     * @param array<string, string> $names
     */
    private function member(string $key, array $types, array $names): ?string
    {
        foreach (array_keys($types) as $member) {
            $name = $names[$member] ?? JsonNamingPolicy::apply($this->options->PropertyNamingPolicy, $member);
            if ($name === $key || ($this->options->PropertyNameCaseInsensitive && mb_strtolower($name) === mb_strtolower($key))) {
                return $member;
            }
        }

        return null;
    }

    private static function default(string $type): mixed
    {
        return match (true) {
            str_starts_with($type, '?'), str_ends_with($type, '[]'), $type === 'string', $type === 'mixed', str_contains($type, '<') => null,
            class_exists($type) && !is_subclass_of($type, ValueType::class) && !is_subclass_of($type, EnumValue::class) && !enum_exists($type) => null,
            default => Op::create($type),
        };
    }

    private function error(string $type, string $path): JsonException
    {
        return new JsonException('The JSON value could not be converted to ' . self::describe($type) . ". Path: $path");
    }

    private static function describe(string $type): string
    {
        [$name, $arguments] = self::split($type);

        return TypeName::ofSpec($name) . ($arguments !== [] ? '[' . implode(',', array_map(self::describe(...), $arguments)) . ']' : '');
    }

    /** @return array{0: string, 1: list<string>} "List<int>" => "List", ["int"] */
    private static function split(string $type): array
    {
        $open = strpos($type, '<');
        if ($open === false) {
            return [$type, []];
        }
        $arguments = [''];
        $depth = 0;
        foreach (str_split(substr($type, $open + 1, -1)) as $c) {
            $depth += ($c === '<' ? 1 : 0) - ($c === '>' ? 1 : 0);
            if ($c === ',' && $depth === 0) {
                $arguments[] = '';
            } else {
                $arguments[count($arguments) - 1] .= $c;
            }
        }

        return [substr($type, 0, $open), $arguments];
    }
}
