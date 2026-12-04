<?php

// Runs /app/src/Program.cs in the browser's PHP (WebAssembly): builds it into /app/var/sharp, then runs Main,
// as "sharp run" does. The worker reads the generated PHP from /app/var/sharp/classes afterwards.

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'SharpPhp\\')) {
        $file = '/sharp/src/' . str_replace('\\', '/', substr($class, strlen('SharpPhp\\'))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

// The browser's PHP is not the command line's SAPI; the program still writes as a console program.
SharpPhp\Runtime\Host::useConsole();

exit(SharpPhp\Project::fromDirectory('/app')->run([]));
