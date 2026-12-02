<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

/**
 * Console.Out and Console.Error until SetOut or SetError: the standard output (or error).
 *
 * @internal
 */
final class ConsoleWriter extends TextWriter
{
    public function __construct(public readonly bool $toError)
    {
    }

    protected function append(string $text): void
    {
        if (!$this->toError) {
            echo $text;

            return;
        }
        if (defined('STDERR')) {
            fwrite(STDERR, $text);
        } else {
            file_put_contents('php://stderr', $text);
        }
    }
}
