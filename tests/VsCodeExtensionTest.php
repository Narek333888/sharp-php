<?php

declare(strict_types=1);

namespace SharpPhp\Tests;

use SharpPhp\Cli\VsCodeExtension;

/**
 * "sharp vscode": the VS Code extension packaged as a .vsix that "code --install-extension" accepts.
 */
final class VsCodeExtensionTest extends TestCase
{
    public function testPackage(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('Reading the package needs ext-zip');
        }
        $vsix = $this->tempDir() . '/sharpphp.vsix';
        VsCodeExtension::package($vsix);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($vsix));
        foreach (['[Content_Types].xml', 'extension.vsixmanifest', 'extension/package.json', 'extension/extension.js', 'extension/syntaxes/sharpphp.tmLanguage.json'] as $name) {
            $this->assertNotFalse($zip->locateName($name), "$name is in the package");
        }
        $package = json_decode((string) $zip->getFromName('extension/package.json'), true);
        $manifest = (string) $zip->getFromName('extension.vsixmanifest');
        $zip->close();

        $this->assertIsArray($package);
        $this->assertStringContainsString('Id="sharpphp" Version="' . $package['version'] . '" Publisher="armdevstack"', $manifest);
        $this->assertSame('./extension.js', $package['main']);
        $this->assertNotFalse(simplexml_load_string($manifest), 'the manifest is valid XML');
    }

    /** The archive is written by PHP alone (Windows' PHP has no zip extension by default, nor a zip command). */
    public function testZipWrittenWithoutTheZipExtension(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('Reading the archive needs ext-zip');
        }
        $files = [
            'random.bin' => random_bytes(300), // does not compress: stored
            'dir/text.txt' => str_repeat("line ✓\n", 200), // deflated
            'empty.txt' => '',
        ];
        $target = $this->tempDir() . '/test.zip';
        (new \ReflectionMethod(VsCodeExtension::class, 'writeZip'))->invoke(null, $files, $target);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($target, \ZipArchive::CHECKCONS));
        $this->assertSame(3, $zip->numFiles);
        foreach ($files as $name => $contents) {
            $this->assertSame($contents, $zip->getFromName($name), $name);
        }
        $this->assertSame(\ZipArchive::CM_STORE, $zip->statName('random.bin')['comp_method'] ?? null);
        $this->assertSame(\ZipArchive::CM_DEFLATE, $zip->statName('dir/text.txt')['comp_method'] ?? null);
        $zip->close();
    }
}
