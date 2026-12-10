<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen;

use SharpPhp\Compiler\GeneratedFile;
use SharpPhp\Semantics\SymbolTable;

/**
 * The PHP declarations of the types of a program's enums, which C# lets hold numbers that no member has: `Color`, or
 * `Color|EnumNumber` where the program gives the enum such values ((Color)7, Color.Blue + 1, Enum.Parse<Color>("7")),
 * which only its whole code tells. The emitter marks each declaration of an enum's type, and the compiler writes them
 * when it has emitted every file.
 */
final class EnumNumbers
{
    private const string START = "\x01";
    private const string NAME = "\x02";
    private const string END = "\x03";
    private const string TEST = "\x04";
    private const string OR = "\x05";
    private const string TEST_END = "\x06";

    /** A declaration of an enum's type: the enum (its FQN) and its name in the file. */
    public static function mark(string $fqn, string $name): string
    {
        return self::START . $fqn . self::NAME . $name . self::END;
    }

    /**
     * A test that a value is of an enum: $plain (`$x instanceof Color`), or $numbers where the enum holds numbers
     * (`TypeCheck::matches($x, Color::class)`).
     */
    public static function markTest(string $fqn, string $plain, string $numbers): string
    {
        return self::TEST . $fqn . self::OR . $plain . self::OR . $numbers . self::TEST_END;
    }

    /**
     * The files with their declarations of enums' types written.
     *
     * @param list<GeneratedFile> $files
     * @return list<GeneratedFile>
     */
    public static function declare(array $files, SymbolTable $symbols): array
    {
        $number = '\\SharpPhp\\Runtime\\EnumNumber';
        $holds = static fn(string $fqn): bool => $symbols->find($fqn)?->holdsNumbers === true;
        $write = static function (string $code) use ($holds, $number): string {
            // The tests, the innermost first (a test's value may hold another).
            $test = '/' . self::TEST . '([^' . self::TEST . self::OR . ']*)' . self::OR . '([^' . self::TEST . self::OR . ']*)' . self::OR . '([^' . self::TEST . self::OR . self::TEST_END . ']*)' . self::TEST_END . '/';
            while (str_contains($code, self::TEST)) {
                $code = (string) preg_replace_callback($test, static fn(array $m): string => $holds($m[1]) ? $m[3] : $m[2], $code);
            }

            return (string) preg_replace_callback(
                '/(\?)?' . self::START . '([^' . self::NAME . ']*)' . self::NAME . '([^' . self::END . ']*)' . self::END . '/',
                static fn(array $m): string => $holds($m[2]) ? $m[3] . '|' . $number . ($m[1] === '?' ? '|null' : '') : $m[1] . $m[3],
                $code,
            );
        };

        return array_map(static fn(GeneratedFile $file): GeneratedFile => !str_contains($file->code, self::START) && !str_contains($file->code, self::TEST) ? $file : new GeneratedFile(
            $file->sourcePath,
            $write($file->code),
            $file->lineMap,
            $file->classes,
            $file->names,
            $file->otherSources,
        ), $files);
    }
}
