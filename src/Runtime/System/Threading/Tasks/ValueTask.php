<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Tasks;

/**
 * System.Threading.Tasks.ValueTask: a Task, as SharpPHP has no reason to tell them apart.
 *
 * @template TResult
 * @extends Task<TResult>
 */
final class ValueTask extends Task
{
    /** @param TResult $result */
    public function __construct(mixed $result = null)
    {
        $this->succeed($result);
    }
}
