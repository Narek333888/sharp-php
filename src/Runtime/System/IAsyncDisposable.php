<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\System\Threading\Tasks\Task;

/**
 * System.IAsyncDisposable: types that release resources asynchronously (await using).
 */
interface IAsyncDisposable
{
    /**
     * Releases what the object holds. "await using" awaits it when its scope is left, also by an exception.
     *
     * @return Task<mixed>
     */
    public function disposeAsync(): Task;
}
