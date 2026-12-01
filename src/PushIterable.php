<?php

declare(strict_types=1);

namespace WyriHaximus\React\TransportNeutralPushToAwaitableIteratorFoundation;

use Closure;
use Generator;
use IteratorAggregate;
use LogicException;
use React\Promise\Deferred;
use SplQueue;
use Throwable;
use Traversable;

use function React\Async\await;

/**
 * @template TValue
 * @implements IteratorAggregate<int, TValue>
 * @api
 */
final class PushIterable implements IteratorAggregate
{
    /** @var SplQueue<TValue> */
    private readonly SplQueue $queue;

    /** @var Closure(): void|null */
    private Closure|null $onDispose;

    /** @var Deferred<bool>|null */
    private Deferred|null $waiter = null;

    private bool $iteratorCreated = false;
    private bool $terminal        = false;
    private bool $disposed        = false;
    private bool $cleanupInvoked  = false;

    private Throwable|null $failure = null;

    /** @param callable(): void $onDispose */
    public function __construct(callable $onDispose)
    {
        $this->queue     = new SplQueue();
        $this->onDispose = Closure::fromCallable($onDispose);
    }

    /** @return self<mixed> */
    public static function withoutCleanup(): self
    {
        return new self(static function (): void {
        });
    }

    public function __destruct()
    {
        $this->dispose();
    }

    /**
     * Queue a value for the consumer. Values pushed after a terminal signal are ignored.
     *
     * @param TValue $value
     */
    public function push(mixed $value): void
    {
        if ($this->terminal) {
            return;
        }

        $this->queue->enqueue($value);
        $this->wakeWaiter(true);
    }

    /** Mark normal completion. Buffered values are yielded before iteration ends. */
    public function complete(): void
    {
        $this->terminate();
    }

    /**
     * Fail the source. Buffered values are yielded before the failure is thrown to the consumer.
     */
    public function fail(Throwable $failure): void
    {
        if ($this->terminal) {
            return;
        }

        $this->failure = $failure;
        $this->terminate();
    }

    /**
     * End iteration, discard buffered values, and release the source.
     *
     * This is idempotent. Use it when deterministic cleanup is needed while this object is retained.
     */
    public function dispose(): void
    {
        if ($this->disposed) {
            return;
        }

        $this->disposed = true;
        $this->terminal = true;
        $this->failure  = null;

        while (! $this->queue->isEmpty()) {
            $this->queue->dequeue();
        }

        $this->invokeCleanup();
        $this->wakeWaiter(false);
    }

    /** @return Traversable<int, TValue> */
    public function getIterator(): Traversable
    {
        if ($this->iteratorCreated) {
            throw new LogicException('A PushIterable can only be iterated once.');
        }

        $this->iteratorCreated = true;

        return $this->iterate();
    }

    /** @return Generator<int, TValue, mixed, void> */
    private function iterate(): Generator
    {
        $key = 0;

        while (true) {
            if (! $this->queue->isEmpty()) {
                yield $key++ => $this->queue->dequeue();

                continue;
            }

            if ($this->terminal) {
                if ($this->failure instanceof Throwable) {
                    throw $this->failure;
                }

                return;
            }

            $waiter       = new Deferred();
            $this->waiter = $waiter;

            try {
                await($waiter->promise());
            } finally {
                if ($this->waiter === $waiter) {
                    $this->waiter = null;
                }
            }
        }
    }

    private function terminate(): void
    {
        if ($this->terminal) {
            return;
        }

        $this->terminal = true;

        $this->invokeCleanup();
        $this->wakeWaiter(false);
    }

    private function invokeCleanup(): void
    {
        if ($this->cleanupInvoked) {
            return;
        }

        $this->cleanupInvoked = true;
        $onDispose            = $this->onDispose;
        $this->onDispose      = null;

        try {
            $onDispose?->__invoke();
        } catch (Throwable) {
        }
    }

    private function wakeWaiter(bool $hasValue): void
    {
        $waiter       = $this->waiter;
        $this->waiter = null;
        $waiter?->resolve($hasValue);
    }
}
