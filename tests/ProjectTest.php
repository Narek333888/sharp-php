<?php

declare(strict_types=1);

namespace SharpPhp\Tests;

use SharpPhp\Compiler\CompilationFailed;
use SharpPhp\Paths;
use SharpPhp\Project;

final class ProjectTest extends TestCase
{
    public function testBuildIsCachedUntilASourceChanges(): void
    {
        $dir = $this->tempDir();
        mkdir("$dir/src");
        file_put_contents("$dir/src/Program.sphp", 'class Program { static void Main() { System.Console.WriteLine(1); } }');
        $project = Project::fromDirectory($dir);

        $first = $project->build();
        $this->assertSame('Program', $first['entry']);
        $this->assertFileExists("$dir/var/sharp/classes/Program.php");
        $manifestTime = filemtime("$dir/var/sharp/manifest.php");

        clearstatcache();
        sleep(1);
        $project->build();
        clearstatcache();
        $this->assertSame($manifestTime, filemtime("$dir/var/sharp/manifest.php"), 'Unchanged sources must not be recompiled');

        file_put_contents("$dir/src/Program.sphp", 'class Program { static void Main() { System.Console.WriteLine(2); } }');
        $project->build();
        clearstatcache();
        $this->assertGreaterThan($manifestTime, filemtime("$dir/var/sharp/manifest.php"));
    }

    public function testConfigurationFromComposerJson(): void
    {
        $dir = $this->tempDir();
        file_put_contents("$dir/composer.json", json_encode(['extra' => ['sharp' => ['source' => 'app', 'output' => 'build/php']]]));
        $project = Project::fromDirectory($dir);

        $root = Paths::normalize((string) realpath($dir));
        $this->assertSame($root . '/app', $project->sourceDir);
        $this->assertSame($root . '/build/php', $project->buildDir);
    }

    /**
     * "source" may list directories; .cs files are sources too (a C# library a .NET project builds as well), without
     * what .NET leaves in the directory of a project: bin/, obj/ and hidden directories.
     */
    public function testSeveralSourceDirectoriesAndCSharpFiles(): void
    {
        $dir = $this->tempDir() . '/Shop [Lib]'; // brackets, which a glob pattern would misread
        mkdir("$dir/app/src", 0777, true);
        mkdir("$dir/Lib/obj/Debug", 0777, true);
        mkdir("$dir/Lib/bin");
        mkdir("$dir/Lib/.vs");
        mkdir("$dir/Lib/Rules");
        file_put_contents("$dir/app/composer.json", json_encode(['extra' => ['sharp' => ['source' => ['src', '../Lib']]]]));
        file_put_contents("$dir/app/src/Program.sphp", "Console.WriteLine(Shop.Rules.Tax.Of(100m));");
        file_put_contents("$dir/Lib/Lib.csproj", '<Project Sdk="Microsoft.NET.Sdk" />');
        file_put_contents("$dir/Lib/Rules/Tax.cs", "namespace Shop.Rules;\npublic static class Tax { public static decimal Of(decimal net) => net * 0.2m; }\n");
        foreach (['obj/Debug/GlobalUsings.g.cs', 'bin/Old.cs', '.vs/Temp.cs'] as $junk) {
            file_put_contents("$dir/Lib/$junk", 'not C#');
        }

        $project = Project::fromDirectory("$dir/app");
        $root = Paths::normalize((string) realpath($dir));
        $this->assertSame([$root . '/app/src', $root . '/Lib'], $project->sourceDirs);
        $this->assertEqualsCanonicalizing(['Program.sphp', 'Tax.cs'], array_map(static fn($f): string => basename($f->path), $project->sources()));

        $run = $this->runCli(['run', "--project=$dir/app"], "$dir/app");
        $this->assertSame("20.0\n", self::lf($run['stdout']), $run['stderr']);
        $this->assertSame("No errors in 2 file(s).\n", self::lf($this->runCli(['check', "--project=$dir/app"], "$dir/app")['stdout']));

        // A change of the shared library rebuilds the project.
        file_put_contents("$dir/Lib/Rules/Tax.cs", "namespace Shop.Rules;\npublic static class Tax { public static decimal Of(decimal net) => net * 0.25m; }\n");
        $this->assertSame("25.00\n", self::lf($this->runCli(['run', "--project=$dir/app"], "$dir/app")['stdout']));
    }

    public function testFailedBuildReportsDiagnostics(): void
    {
        $dir = $this->tempDir();
        mkdir("$dir/src");
        file_put_contents("$dir/src/Program.sphp", 'class Program { static void Main() { nope(); } }');

        $this->expectException(CompilationFailed::class);
        Project::fromDirectory($dir)->build();
    }

    public function testCliRunPassesArgumentsAndExitCode(): void
    {
        $result = $this->runProject(['Program.sphp' => "using System;\nConsole.WriteLine(string.Join(\"+\", args));\nreturn args.Length;"], ['a', 'b', 'c']);

        $this->assertSame("a+b+c\n", $result['stdout']);
        $this->assertSame(3, $result['exit']);
    }

    public function testCliReportsCompileErrors(): void
    {
        $result = $this->runProject(['Program.sphp' => "class P {\n    static void Main() { int x = \"a\" }\n}"]);

        $this->assertSame(1, $result['exit']);
        $this->assertStringContainsString("src/Program.sphp(2,38): error SP1002: ';' expected", $result['stderr']);
        $this->assertStringContainsString('Build FAILED. 1 error(s).', $result['stderr']);
    }
}
