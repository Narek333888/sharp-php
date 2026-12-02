<?php

declare(strict_types=1);

namespace SharpPhp\Semantics;

/**
 * .NET's descriptions of the types and members that the runtime library implements, as Visual Studio shows them
 * (resources/dotnet-docs.json: from the .NET 10 SDK's IntelliSense files, which come from the .NET API documentation,
 * © Microsoft, CC BY 4.0, shortened). Editors show them for the runtime library's members; the compiler does not
 * read them.
 */
final class DotnetDocs
{
    /** Whether symbols get the descriptions: in the language server only. */
    public static bool $enabled = false;

    /** @var array<string, array{s: string, p?: array<string, string>}>|null */
    private static ?array $docs = null;

    /** @var array<string, string>|null "Type.Name" => the first key "Type.Name/N" of a method */
    private static ?array $methods = null;

    /** The description of a type, as an XML documentation comment; null when .NET has none. */
    public static function type(string $csharpName): ?string
    {
        return self::xml(self::docs()[$csharpName] ?? null);
    }

    /**
     * The description of a member of the type with $count parameters (methods and indexers), as an XML documentation
     * comment: of the overload with as many parameters, else of another one; null when .NET has none.
     */
    public static function member(string $csharpType, string $name, string $kind, int $count): ?string
    {
        $docs = self::docs();
        if ($name === 'get_Item' || $name === 'set_Item' || $name === 'offsetGet') {
            $name = 'Item';
        }
        $key = "$csharpType.$name";
        $doc = $kind === 'method' || $name === 'Item'
            ? $docs["$key/$count"] ?? $docs[self::methods()[$key] ?? ''] ?? null
            : $docs[$key] ?? null;
        // LINQ's methods, which the collections have as their own: Enumerable.Where(source, predicate).
        if ($doc === null && $kind === 'method') {
            $doc = $docs['System.Linq.Enumerable.' . $name . '/' . ($count + 1)] ?? $docs[self::methods()['System.Linq.Enumerable.' . $name] ?? ''] ?? null;
        }

        return self::xml($doc);
    }

    /** @param array{s: string, p?: array<string, string>}|null $doc */
    private static function xml(?array $doc): ?string
    {
        if ($doc === null) {
            return null;
        }
        $xml = '<summary>' . htmlspecialchars($doc['s'], ENT_NOQUOTES) . '</summary>';
        foreach ($doc['p'] ?? [] as $param => $text) {
            $xml .= '<param name="' . htmlspecialchars($param) . '">' . htmlspecialchars($text, ENT_NOQUOTES) . '</param>';
        }

        return $xml;
    }

    /** @return array<string, array{s: string, p?: array<string, string>}> */
    private static function docs(): array
    {
        if (self::$docs === null) {
            $json = @file_get_contents(dirname(__DIR__, 2) . '/resources/dotnet-docs.json');
            $docs = $json !== false ? json_decode($json, true) : null;
            /** @var array<string, array{s: string, p?: array<string, string>}> $valid */
            $valid = is_array($docs) ? $docs : [];
            self::$docs = $valid;
        }

        return self::$docs;
    }

    /** @return array<string, string> */
    private static function methods(): array
    {
        if (self::$methods === null) {
            self::$methods = [];
            foreach (self::docs() as $key => $_) {
                $slash = strrpos($key, '/');
                if ($slash !== false) {
                    self::$methods[substr($key, 0, $slash)] ??= $key;
                }
            }
        }

        return self::$methods;
    }
}
