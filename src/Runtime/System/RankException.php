<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.RankException: an array of the wrong number of dimensions (Array.Sort of an int[,]).
 */
class RankException extends SystemException
{
    protected const ?string DEFAULT_MESSAGE = 'Attempted to operate on an array with the incorrect number of dimensions.';
}
