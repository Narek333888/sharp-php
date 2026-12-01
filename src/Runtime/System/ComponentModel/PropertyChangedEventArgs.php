<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\ComponentModel;

/**
 * System.ComponentModel.PropertyChangedEventArgs: which property changed.
 */
class PropertyChangedEventArgs
{
    /** The name of the property; null or empty when all may have changed. */
    public readonly ?string $PropertyName;

    public function __construct(?string $propertyName)
    {
        $this->PropertyName = $propertyName;
    }
}
