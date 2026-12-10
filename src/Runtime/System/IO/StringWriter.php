<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

use SharpPhp\Runtime\System\IFormatProvider;
use SharpPhp\Runtime\System\ObjectDisposedException;

/**
 * System.IO.StringWriter: a TextWriter that collects the text (writer.ToString()).
 */
class StringWriter extends TextWriter
{
    private string $text = '';
    private bool $closed = false;

    /** new StringWriter(), new StringWriter(culture): a writer whose numbers are written in that culture. */
    public function __construct(?IFormatProvider $formatProvider = null)
    {
        $this->formatProvider = $formatProvider;
    }

    protected function append(string $text): void
    {
        if ($this->closed) {
            throw new ObjectDisposedException(null, 'Cannot write to a closed TextWriter.');
        }
        $this->text .= $text;
    }

    /** writer.ToString(): all the text written so far. */
    public function toString(): string
    {
        return $this->text;
    }

    /** PHP's (string) writer (echo, string functions): the text written so far, as ToString(). */
    public function __toString(): string
    {
        return $this->text;
    }

    /** writer.Dispose() (a using block): a later Write throws ObjectDisposedException; ToString() still has the text. */
    public function dispose(): void
    {
        $this->closed = true;
    }
}
