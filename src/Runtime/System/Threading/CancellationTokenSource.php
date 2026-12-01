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

    public function __construct(int $millisecondsDelay = -1)
    {
        if ($millisecondsDelay >= 0) {
            $this->cancelAfter($millisecondsDelay);
        }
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

    /** A source canceled when any of the tokens is. */
    public static function createLinkedTokenSource(CancellationToken ...$tokens): self
    {
        $linked = new self();
        foreach ($tokens as $token) {
            $token->register(static fn () => $linked->cancel());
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
