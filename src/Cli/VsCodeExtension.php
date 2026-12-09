<?php

declare(strict_types=1);

namespace SharpPhp\Cli;

/**
 * Packages editors/sharpphp (highlighting + language server client) as a .vsix file and installs it
 * with VS Code's command line: "sharp vscode".
 */
final class VsCodeExtension
{
    public static function sourceDir(): string
    {
        return dirname(__DIR__, 2) . '/editors/sharpphp';
    }

    /** Writes the .vsix to $target and returns its path. */
    public static function package(string $target): string
    {
        $source = self::sourceDir();
        $manifest = json_decode((string) file_get_contents("$source/package.json"), true);
        if (!is_array($manifest)) {
            throw new \RuntimeException("Cannot read $source/package.json");
        }
        $text = static fn(string $key): string => htmlspecialchars(is_string($manifest[$key] ?? null) ? $manifest[$key] : '', ENT_XML1);
        $engine = is_array($manifest['engines'] ?? null) && is_string($manifest['engines']['vscode'] ?? null) ? $manifest['engines']['vscode'] : '^1.80.0';

        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="utf-8"?>' . "\n"
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension=".json" ContentType="application/json" /><Default Extension=".js" ContentType="application/javascript" />'
                . '<Default Extension=".md" ContentType="text/markdown" /><Default Extension=".vsixmanifest" ContentType="text/xml" /></Types>' . "\n",
            'extension.vsixmanifest' => <<<XML
                <?xml version="1.0" encoding="utf-8"?>
                <PackageManifest Version="2.0.0" xmlns="http://schemas.microsoft.com/developer/vsx-schema/2011" xmlns:d="http://schemas.microsoft.com/developer/vsx-schema-design/2011">
                  <Metadata>
                    <Identity Language="en-US" Id="{$text('name')}" Version="{$text('version')}" Publisher="{$text('publisher')}" />
                    <DisplayName>{$text('displayName')}</DisplayName>
                    <Description xml:space="preserve">{$text('description')}</Description>
                    <Categories>Programming Languages</Categories>
                    <Properties>
                      <Property Id="Microsoft.VisualStudio.Code.Engine" Value="{$engine}" />
                    </Properties>
                  </Metadata>
                  <Installation>
                    <InstallationTarget Id="Microsoft.VisualStudio.Code" />
                  </Installation>
                  <Dependencies />
                  <Assets>
                    <Asset Type="Microsoft.VisualStudio.Code.Manifest" Path="extension/package.json" Addressable="true" />
                  </Assets>
                </PackageManifest>

                XML,
        ];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files['extension/' . str_replace('\\', '/', substr($file->getPathname(), strlen($source) + 1))] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        self::writeZip($files, $target);

        return $target;
    }

    /**
     * Writes a ZIP archive (a .vsix is one) with PHP alone: neither the zip extension, which PHP on Windows leaves
     * off, nor a zip command, which Windows does not have, is needed. Entries are deflated with zlib when PHP has it
     * and stored otherwise; their date is fixed, so the same files give the same archive.
     *
     * @param array<string, string> $files the entries' contents by their names inside the archive
     */
    private static function writeZip(array $files, string $target): void
    {
        $date = (0 << 9) | (1 << 5) | 1; // 1980-01-01, the earliest date a ZIP entry has; the time is 00:00
        $utf8Names = 0x0800;
        $archive = '';
        $directory = '';
        foreach ($files as $name => $contents) {
            $crc = crc32($contents);
            $compressed = function_exists('gzdeflate') ? gzdeflate($contents, 9) : false;
            [$method, $data] = $compressed !== false && strlen($compressed) < strlen($contents) ? [8, $compressed] : [0, $contents];
            $fields = pack('vvvvvVVVv', 20, $utf8Names, $method, 0, $date, $crc, strlen($data), strlen($contents), strlen($name));
            $directory .= pack('V', 0x02014b50) . pack('v', 20) . $fields . pack('vvvvVV', 0, 0, 0, 0, 0, strlen($archive)) . $name;
            $archive .= pack('V', 0x04034b50) . $fields . pack('v', 0) . $name . $data;
        }
        $archive .= $directory . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($directory), strlen($archive), 0);
        if (@file_put_contents($target, $archive) !== strlen($archive)) {
            throw new \RuntimeException("Cannot write $target");
        }
    }
}
