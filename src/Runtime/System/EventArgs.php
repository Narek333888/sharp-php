<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.EventArgs: the base class of what events pass.
 */
class EventArgs
{
    /**
     * An EventArgs with nothing in it.
     *
     * @sharp-property
     */
    public static function getEmpty(): self
    {
        return self::$empty ??= new self();
    }

    private static ?self $empty = null;
}
