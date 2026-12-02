<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Specialized;

/**
 * System.Collections.Specialized.INotifyCollectionChanged: a collection that tells when it changes.
 */
interface INotifyCollectionChanged
{
    /**
     * Raised when the collection changed.
     *
     * @sharp-event
     * @var \Closure(mixed, NotifyCollectionChangedEventArgs): void|null
     */
    public ?\Closure $CollectionChanged { get; set; }
}
