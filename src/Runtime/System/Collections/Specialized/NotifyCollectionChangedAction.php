<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Specialized;

/**
 * System.Collections.Specialized.NotifyCollectionChangedAction: what changed in a collection.
 */
enum NotifyCollectionChangedAction: int
{
    case Add = 0;
    case Remove = 1;
    case Replace = 2;
    case Move = 3;
    case Reset = 4;
}
