<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

/**
 * Implemented by the classes and interfaces of a program that implement System.Collections' ICollection, so that
 * "x is ICollection" tells them from an ICollection<T> when the program runs.
 *
 * @internal
 */
interface NonGenericCollection {}
