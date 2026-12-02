<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\ComponentModel;

/**
 * System.ComponentModel.INotifyPropertyChanged: an object that tells when one of its properties changes.
 */
interface INotifyPropertyChanged
{
    /**
     * Raised when a property changed.
     *
     * @sharp-event
     * @var \Closure(mixed, PropertyChangedEventArgs): void|null
     */
    public ?\Closure $PropertyChanged { get; set; }
}
