<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.DBNull: the value of a database field that holds no value, DBNull.Value (also Convert.DBNull). It is no
 * null: its ToString() is "", and Convert.IsDBNull(value) tells it.
 */
final class DBNull
{
    private static ?self $value = null;

    private function __construct() {}

    /**
     * The one DBNull.
     *
     * @sharp-property
     */
    public static function getValue(): self
    {
        return self::$value ??= new self();
    }

    /** "", as in .NET. */
    public function toString(): string
    {
        return '';
    }

    /** "", as ToString(). */
    public function __toString(): string
    {
        return '';
    }
}
