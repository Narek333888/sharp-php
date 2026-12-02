<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

use SharpPhp\Runtime\System\Console;

/**
 * Console.In until SetIn: the standard input.
 *
 * @internal
 */
final class ConsoleReader extends TextReader
{
    private ?int $peeked = null;

    public function peek(): int
    {
        return $this->peeked ??= Console::read();
    }

    public function read(): int
    {
        if ($this->peeked !== null) {
            [$char, $this->peeked] = [$this->peeked, null];

            return $char;
        }

        return Console::read();
    }

    public function readLine(): ?string
    {
        if ($this->peeked === null) {
            return Console::readLine();
        }
        $first = $this->peeked === -1 ? '' : mb_chr($this->peeked);
        $this->peeked = null;
        if ($first === "\n") {
            return '';
        }
        $rest = Console::readLine();

        return $first === '' && $rest === null ? null : $first . ($rest ?? '');
    }
}
