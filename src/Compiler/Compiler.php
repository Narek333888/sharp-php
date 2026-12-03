<?php

declare(strict_types=1);

namespace SharpPhp\Compiler;

use SharpPhp\CodeGen\Emitter;
use SharpPhp\Parser\Parser;
use SharpPhp\Paths;
use SharpPhp\Semantics\SymbolTable;
use SharpPhp\Semantics\TypeResolver;
use SharpPhp\Syntax\CompilationUnit;

/**
 * Compiles a set of SharpPHP files as one project.
 *
 * Phases: parse every file -> register all type names -> resolve members -> verify -> emit PHP.
 * Errors are collected per file so one broken file does not hide problems in others.
 */
final class Compiler
{
    public const EXTENSION = 'sphp';

    /** The sources: SharpPHP's .sphp files and C#'s .cs files (a library shared with a .NET project). */
    public const EXTENSIONS = ['sphp', 'cs'];

    /** @param string|list<string> $directory one directory or several */
    public function compileDirectory(string|array $directory): CompilationResult
    {
        return $this->compile(self::findSources($directory));
    }

    public function compileString(string $code, string $path = 'Program.sphp'): CompilationResult
    {
        return $this->compile([new SourceFile($path, $code)]);
    }

    /**
     * @param list<SourceFile> $files
     * @throws CompilationFailed
     */
    public function compile(array $files): CompilationResult
    {
        $symbols = new SymbolTable();
        $resolver = new TypeResolver($symbols);
        $lowering = new TypeLowering();
        $declarator = new Declarator($symbols, $resolver, $lowering);
        $diagnostics = [];

        /** @var list<CompilationUnit> $units */
        $units = [];
        foreach ($files as $file) {
            try {
                $units[] = Parser::parseFile($file);
            } catch (CompileError $e) {
                $diagnostics[] = $e->diagnostic;
            }
        }

        try {
            $units = $lowering->lower($units);
        } catch (CompileError $e) {
            $diagnostics[] = $e->diagnostic;
            $units = [];
        }
        $declarator->useGlobalUsings($units);
        $units = $this->each($units, $diagnostics, $declarator->register(...));
        $units = $this->each($units, $diagnostics, $declarator->define(...));
        $declarator->resolvePhpNames();
        $verifier = new ImplementationVerifier($symbols, $declarator);
        $units = $this->each($units, $diagnostics, $verifier->verify(...));

        $entryPoints = $declarator->entryPoints();
        if (count($entryPoints) > 1) {
            $names = implode(', ', array_map(static fn(array $e): string => $e['type']->csharpName() . '.Main()', $entryPoints));
            foreach ($entryPoints as $entry) {
                $diagnostics[] = new Diagnostic('SP0017', "Program has more than one entry point defined: $names", $entry['file'], $entry['node']->line, $entry['node']->column);
            }
        }

        $generated = [];
        foreach ($units as $unit) {
            try {
                array_push($generated, ...(new Emitter($symbols, $resolver, $declarator))->emit($unit));
            } catch (CompileError $e) {
                $diagnostics[] = $e->diagnostic;
            }
        }

        if ($diagnostics !== []) {
            throw new CompilationFailed($diagnostics);
        }

        return new CompilationResult($generated, $entryPoints !== [] ? $entryPoints[0]['type']->fqn : null);
    }

    /**
     * Analysis for editors: compiles like compile() without producing code, records what names mean
     * in $model, and goes on after errors (inside a file too) instead of stopping.
     *
     * @param list<SourceFile> $files
     * @return array{symbols: SymbolTable, diagnostics: list<Diagnostic>}
     */
    public function analyze(array $files, SemanticModel $model): array
    {
        $symbols = new SymbolTable();
        $resolver = new TypeResolver($symbols);
        $lowering = new TypeLowering();
        $declarator = new Declarator($symbols, $resolver, $lowering);
        $diagnostics = [];

        $units = [];
        foreach ($files as $file) {
            try {
                $units[] = Parser::parseFile($file);
            } catch (CompileError $e) {
                $diagnostics[] = $e->diagnostic;
            }
        }
        try {
            $units = $lowering->lower($units);
        } catch (CompileError $e) {
            $diagnostics[] = $e->diagnostic;
        }
        $declarator->useGlobalUsings($units);
        $units = $this->each($units, $diagnostics, $declarator->register(...));
        $units = $this->each($units, $diagnostics, $declarator->define(...));
        $declarator->resolvePhpNames();
        // The types of each file and what they leave out of their interfaces and abstract base classes.
        $verifier = new ImplementationVerifier($symbols, $declarator);
        foreach ($units as $unit) {
            $model->units[$unit->file->path] = $unit;
            foreach ($unit->namespaces as $ns) {
                foreach ($ns->types as $decl) {
                    try {
                        $symbol = $declarator->symbolOf($decl);
                        $model->types[$unit->file->path][] = ['decl' => $decl, 'symbol' => $symbol, 'missing' => $verifier->missingMembers($decl, $symbol, $unit->file)];
                    } catch (\Throwable) {
                        // (a type the declarator did not take)
                    }
                }
            }
        }
        $model->symbols = $symbols;
        foreach ($units as $unit) {
            try {
                (new Emitter($symbols, $resolver, $declarator, $model))->emit($unit);
            } catch (CompileError $e) {
                $diagnostics[] = $e->diagnostic;
            }
        }

        return ['symbols' => $symbols, 'diagnostics' => [...$diagnostics, ...$model->errors]];
    }

    /**
     * Runs $phase on every unit; units that fail are dropped from later phases.
     *
     * @param list<CompilationUnit> $units
     * @param list<Diagnostic> $diagnostics
     * @return list<CompilationUnit>
     */
    private function each(array $units, array &$diagnostics, callable $phase): array
    {
        $ok = [];
        foreach ($units as $unit) {
            try {
                $phase($unit);
                $ok[] = $unit;
            } catch (CompileError $e) {
                $diagnostics[] = $e->diagnostic;
            }
        }

        return $ok;
    }

    /**
     * The .sphp and .cs files of the directories and their subdirectories, each once, sorted. In the directory of a
     * .NET project (one with a *.csproj file), its build output (bin/, obj/) and hidden directories are left out, as
     * .NET leaves them out; directories that are symbolic links are not entered.
     *
     * @param string|list<string> $directories
     * @return list<SourceFile>
     */
    public static function findSources(string|array $directories): array
    {
        $paths = [];
        foreach ((array) $directories as $directory) {
            foreach (self::sourcePaths($directory) as $path) {
                $paths[$path] = true;
            }
        }
        $paths = array_keys($paths);
        sort($paths, SORT_STRING);

        return array_map(static fn(string $p): SourceFile => SourceFile::fromPath($p), $paths);
    }

    /** @return list<string> */
    private static function sourcePaths(string $directory): array
    {
        $entries = is_dir($directory) ? scandir($directory) : false;
        if ($entries === false) {
            return [];
        }
        $directory = rtrim($directory, '/\\');
        $dotNetProject = false;
        foreach ($entries as $entry) {
            $dotNetProject = $dotNetProject || (str_ends_with(strtolower($entry), '.csproj') && is_file("$directory/$entry"));
        }
        $paths = [];
        foreach ($entries as $entry) {
            $path = $directory . '/' . $entry;
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_dir($path)) {
                $skipped = $dotNetProject && (in_array(strtolower($entry), ['bin', 'obj'], true) || str_starts_with($entry, '.'));
                if (!$skipped && !is_link($path)) {
                    array_push($paths, ...self::sourcePaths($path));
                }
            } elseif (in_array(strtolower(pathinfo($entry, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
                $paths[] = Paths::normalize($path);
            }
        }

        return $paths;
    }
}
