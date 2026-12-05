<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading;

use SharpPhp\Runtime\EventLoop;
use SharpPhp\Runtime\System\IDisposable;
use SharpPhp\Runtime\System\ObjectDisposedException;

/**
 * System.Threading.CancellationTokenSource: cancels the operations that got its Token.
 *
 *   using var cts = new CancellationTokenSource();
 *   cts.CancelAfter(500);
 *   await Task.Delay(10_000, cts.Token);   // TaskCanceledException after 500 ms
 */
class CancellationTokenSource implements IDisposable
{
    private bool $canceled = false;
    private bool $disposed = false;

    /** @var list<\Closure(): void> */
    private array $callbacks = [];

    /**
     * @sharp-overload fn()
     * @sharp-overload fn(int $millisecondsDelay)
     * @sharp-overload fn(\SharpPhp\Runtime\System\TimeSpan $delay)
     */
    public function __construct(int|\SharpPhp\Runtime\System\TimeSpan $millisecondsDelay = -1)
    {
        $milliseconds = $millisecondsDelay instanceof \SharpPhp\Runtime\System\TimeSpan ? (int) $millisecondsDelay->TotalMilliseconds : $millisecondsDelay;
        if ($milliseconds >= 0) {
            $this->cancelAfter($milliseconds);
        }
    }

    /**
     * Cancels, as a task.
     *
     * @return \SharpPhp\Runtime\System\Threading\Tasks\Task<mixed>
     */
    public function cancelAsync(): \SharpPhp\Runtime\System\Threading\Tasks\Task
    {
        $this->cancel();

        return \SharpPhp\Runtime\System\Threading\Tasks\Task::$CompletedTask;
    }

    /** Makes a source that was not canceled reusable: its registrations are forgotten. Whether it could. */
    public function tryReset(): bool
    {
        $this->requireNotDisposed();
        if ($this->canceled) {
            return false;
        }
        $this->callbacks = [];

        return true;
    }

    public bool $IsCancellationRequested {
        get => $this->canceled;
    }

    public CancellationToken $Token {
        get {
            $this->requireNotDisposed();

            return CancellationToken::of($this);
        }
    }

    /** Cancels: the token's callbacks run (most recently registered first), awaiting operations stop. */
    public function cancel(): void
    {
        $this->requireNotDisposed();
        if ($this->canceled) {
            return;
        }
        $this->canceled = true;
        $callbacks = array_reverse($this->callbacks);
        $this->callbacks = [];
        foreach ($callbacks as $callback) {
            $callback();
        }
    }

    /** Cancels after $milliseconds (on the event loop: while the program awaits or waits). */
    public function cancelAfter(int $milliseconds): void
    {
        $this->requireNotDisposed();
        EventLoop::delay($milliseconds / 1000, function (): void {
            if (!$this->disposed) {
                $this->cancel();
            }
        });
    }

    /**
     * A source canceled when any of the tokens is.
     *
     * @sharp-null-params tokens
     */
    public static function createLinkedTokenSource(CancellationToken ...$tokens): self
    {
        $linked = new self();
        foreach ($tokens as $token) {
            $token->register(static fn() => $linked->cancel());
        }

        return $linked;
    }

    /**
     * cts.Dispose() (a using block): forgets the callbacks registered on its tokens; Cancel, CancelAfter and Token
     * throw ObjectDisposedException afterwards, and a pending CancelAfter cancels nothing.
     */
    public function dispose(): void
    {
        $this->callbacks = [];
        $this->disposed = true;
    }

    private function requireNotDisposed(): void
    {
        if ($this->disposed) {
            throw new ObjectDisposedException(null, 'The CancellationTokenSource has been disposed.');
        }
    }

    /**
     * @internal CancellationToken.Register()
     * @param \Closure(): void $callback
     */
    public function register(\Closure $callback): void
    {
        if ($this->canceled) {
            $callback();

            return;
        }
        $this->callbacks[] = $callback;
    }
}
