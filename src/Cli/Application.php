<?php

declare(strict_types=1);

namespace SharpPhp\Cli;

use SharpPhp\CodeGen\Emitter;
use SharpPhp\Compiler\CompilationFailed;
use SharpPhp\Compiler\Compiler;
use SharpPhp\Compiler\SourceFile;
use SharpPhp\Paths;
use SharpPhp\Project;
use Throwable;

/**
 * The "sharp" command line tool.
 */
final class Application
{
    private const USAGE = <<<'TXT'
SharpPHP %s - a C#-like language for PHP

Usage:
  sharp run [--project=DIR] [-- args...]   Build (if needed) and run the program's Main method
  sharp serve [--project=DIR] [--port=N] [--host=NAME]
                                           Serve a web app (WebApp) at http://localhost:8000
  sharp lsp                                Language server for editors (stdin/stdout)
  sharp vscode [--package=FILE]            Install the VS Code extension (or only write the .vsix)
  sharp build [--project=DIR] [--force]    Compile all .sphp files to PHP
  sharp check [--project=DIR]              Compile without writing anything (for CI)
  sharp compile <file.sphp>                Print the PHP generated for a single file
  sharp clean [--project=DIR]              Delete the build directory
  sharp --version                          Show the version

The project directory defaults to the current directory. Sources and output can be
configured in composer.json: "extra": { "sharp": { "source": "src", "output": "var/sharp" } }

TXT;

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        $args = array_slice($argv, 1);
        $command = $args[0] ?? 'help';
        $rest = array_slice($args, 1);

        try {
            return match ($command) {
                'run' => $this->runCommand($rest),
                'serve' => $this->serveCommand($rest),
                'lsp' => (new \SharpPhp\Lsp\Server(STDIN, STDOUT))->run(),
                'vscode' => $this->vscodeCommand($rest),
                'build' => $this->buildCommand($rest),
                'check' => $this->checkCommand($rest),
                'compile' => $this->compileCommand($rest),
                'clean' => $this->cleanCommand($rest),
                '--version', '-V', 'version' => $this->out('SharpPHP ' . Emitter::VERSION),
                'help', '--help', '-h' => $this->out(sprintf(self::USAGE, Emitter::VERSION)),
                default => $this->fail("Unknown command '$command'. Run 'sharp help' for usage."),
            };
        } catch (CompilationFailed $e) {
            fwrite(STDERR, $e->render(getcwd() ?: null) . PHP_EOL);

            return 1;
        } catch (Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /** @param list<string> $args */
    private function runCommand(array $args): int
    {
        $separator = array_search('--', $args, true);
        $programArgs = $separator === false ? [] : array_slice($args, $separator + 1);
        $options = $separator === false ? $args : array_slice($args, 0, $separator);

        return $this->project($options)->run($programArgs);
    }

    /** @param list<string> $args */
    private function serveCommand(array $args): int
    {
        $project = $this->project($args);
        $host = 'localhost';
        $port = '8000';
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--port=')) {
                $port = substr($arg, 7);
            } elseif (str_starts_with($arg, '--host=')) {
                $host = substr($arg, 7);
            }
        }
        if (!ctype_digit($port)) {
            return $this->fail("Invalid port '$port'");
        }
        try {
            $project->build();
        } catch (CompilationFailed $e) {
            // Keep serving: the page shows the errors too, and the next request rebuilds.
            fwrite(STDERR, $e->render(getcwd() ?: null) . PHP_EOL . PHP_EOL);
        }

        $host = str_contains($host, ':') ? "[$host]" : $host; // IPv6

        return DevServer::serve($project->root, "http://$host:$port");
    }

    /** @param list<string> $args */
    private function vscodeCommand(array $args): int
    {
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--package=')) {
                return $this->out('Wrote ' . VsCodeExtension::package(substr($arg, 10)));
            }
        }
        $vsix = VsCodeExtension::package(sys_get_temp_dir() . '/sharpphp-' . Emitter::VERSION . '.vsix');
        // On Windows "code" is code.cmd, which only cmd.exe finds (proc_open() with a list runs no shell).
        $command = ['code', '--install-extension', $vsix, '--force'];
        $process = @proc_open(PHP_OS_FAMILY === 'Windows' ? ['cmd.exe', '/c', ...$command] : $command, [1 => STDOUT, 2 => STDERR], $pipes);
        $exit = is_resource($process) ? proc_close($process) : 127;
        if ($exit !== 0) {
            return $this->fail("VS Code's 'code' command was not found or failed. Install it (VS Code: Command Palette → \"Shell Command: Install 'code' command in PATH\"), or install $vsix with Extensions → ... → Install from VSIX.");
        }

        return $this->out('SharpPHP is installed in VS Code. Reload VS Code (Command Palette → "Developer: Reload Window") and open a .sphp file.');
    }

    /** @param list<string> $args */
    private function buildCommand(array $args): int
    {
        $project = $this->project($args);
        $started = microtime(true);
        $manifest = $project->build(in_array('--force', $args, true));
        $files = count(array_unique(array_column($manifest['sourcemap'], 'source')));
        $elapsed = number_format(microtime(true) - $started, 2);

        return $this->out("Build succeeded: $files file(s) -> " . $this->relative($project->buildDir) . " ({$elapsed}s)");
    }

    /** @param list<string> $args */
    private function checkCommand(array $args): int
    {
        $project = $this->project($args);
        $result = (new Compiler())->compileDirectory($project->sourceDir);

        return $this->out('No errors in ' . count(array_unique(array_map(static fn (\SharpPhp\Compiler\GeneratedFile $f): string => $f->sourcePath, $result->files))) . ' file(s).');
    }

    /** @param list<string> $args */
    private function compileCommand(array $args): int
    {
        $path = $args[0] ?? null;
        if ($path === null) {
            return $this->fail('Usage: sharp compile <file.sphp>');
        }
        $result = (new Compiler())->compile([SourceFile::fromPath($path)]);
        foreach ($result->files as $i => $file) {
            fwrite(STDOUT, ($i > 0 ? PHP_EOL : '') . $file->code);
        }

        return 0;
    }

    /** @param list<string> $args */
    private function cleanCommand(array $args): int
    {
        $project = $this->project($args);
        $project->clean();

        return $this->out('Removed ' . $this->relative($project->buildDir));
    }

    /** @param list<string> $args */
    private function project(array $args): Project
    {
        $dir = getcwd() ?: '.';
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--project=')) {
                $dir = substr($arg, 10);
            }
        }

        return Project::fromDirectory($dir);
    }

    /** $path relative to the current directory when it is inside it. */
    private function relative(string $path): string
    {
        return Paths::relative($path, getcwd() ?: '') ?? $path;
    }

    private function out(string $text): int
    {
        fwrite(STDOUT, rtrim($text) . PHP_EOL);

        return 0;
    }

    private function fail(string $message): int
    {
        fwrite(STDERR, "error: $message" . PHP_EOL);

        return 1;
    }
}
