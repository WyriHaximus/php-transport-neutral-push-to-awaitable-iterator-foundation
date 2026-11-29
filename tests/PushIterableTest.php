<?php

declare(strict_types=1);

namespace WyriHaximus\React\TransportNeutralPushToAwaitableIteratorFoundation\Tests;

use LogicException;
use PHPUnit\Framework\Attributes\Test;
use React\EventLoop\Loop;
use RuntimeException;
use WeakReference;
use WyriHaximus\AsyncTestUtilities\AsyncTestCase;
use WyriHaximus\React\TransportNeutralPushToAwaitableIteratorFoundation\PushIterable;

use function gc_collect_cycles;
use function iterator_to_array;
use function React\Async\async;
use function React\Async\await;

final class PushIterableTest extends AsyncTestCase
{
    #[Test]
    public function iterableCanOnlyBeConsumedOnce(): void
    {
        $items = PushIterable::withoutCleanup();
        $items->getIterator();

        self::expectException(LogicException::class);
        $items->getIterator();
    }

    #[Test]
    public function queuedValuesAreYieldedInFifoOrderWithSequentialKeys(): void
    {
        $items = PushIterable::withoutCleanup();
        $items->push('first');
        $items->push('second');
        $items->complete();

        $actual = [];
        foreach ($items as $key => $value) {
            $actual[$key] = $value;
        }

        self::assertSame([0 => 'first', 1 => 'second'], $actual);
    }

    #[Test]
    public function completionWithNoQueuedValuesEndsIteration(): void
    {
        $items = PushIterable::withoutCleanup();
        $items->complete();

        self::assertSame([], iterator_to_array($items, true));
    }

    #[Test]
    public function valuesPushedWhileWaitingWakeTheIteratorInOrder(): void
    {
        $items    = PushIterable::withoutCleanup();
        $consumer = async(static function () use ($items): array {
            $values = [];
            foreach ($items as $key => $value) {
                $values[$key] = $value;
            }

            return $values;
        })();

        Loop::futureTick(static function () use ($items): void {
            $items->push('first');
            $items->push('second');
            $items->complete();
        });

        self::assertSame([0 => 'first', 1 => 'second'], await($consumer));
    }

    #[Test]
    public function failureDrainsQueuedValuesBeforeThrowing(): void
    {
        $failure = new RuntimeException('source failed');
        $items   = PushIterable::withoutCleanup();
        $items->push('buffered');
        $items->fail($failure);

        $values = [];
        try {
            foreach ($items as $value) {
                $values[] = $value;
            }

            self::fail('Expected the source failure to be thrown.');
        } catch (RuntimeException $actual) {
            self::assertSame($failure, $actual);
        }

        self::assertSame(['buffered'], $values);
    }

    #[Test]
    public function failureWhileWaitingPropagatesToTheConsumer(): void
    {
        $failure  = new RuntimeException('source failed while waiting');
        $items    = PushIterable::withoutCleanup();
        $consumer = async(static function () use ($items): array {
            $values = [];
            foreach ($items as $value) {
                $values[] = $value;
            }

            return $values;
        })();

        Loop::futureTick(static function () use ($items, $failure): void {
            $items->fail($failure);
        });

        try {
            await($consumer);
            self::fail('Expected the source failure to be thrown.');
        } catch (RuntimeException $actual) {
            self::assertSame($failure, $actual);
        }
    }

    #[Test]
    public function earlyBreakAndReleaseOfFinalReferenceRunsCleanupOnce(): void
    {
        $cleanupCalls = 0;
        $items        = new PushIterable(static function () use (&$cleanupCalls): void {
            $cleanupCalls++;
        });

        /** @var WeakReference<PushIterable<int>> $weakItems */
        $weakItems = WeakReference::create($items);
        $callback  = static function (int $value) use ($weakItems): void {
            $items = $weakItems->get();
            if (! ($items instanceof PushIterable)) {
                return;
            }

            $items->push($value);
        };

        $items->push(1);
        foreach ($items as $value) {
            self::assertSame(1, $value);
            break;
        }

        unset($items);
        gc_collect_cycles();

        self::assertNull($weakItems->get());

        $callback(2);
        self::assertSame(1, $cleanupCalls);
    }

    #[Test]
    public function disposeWakesWaiterDiscardsValuesAndIgnoresLaterSignals(): void
    {
        $cleanupCalls = 0;
        $items        = new PushIterable(static function () use (&$cleanupCalls): void {
            $cleanupCalls++;
        });
        $consumer     = async(static function () use ($items): array {
            $values = [];
            foreach ($items as $value) {
                $values[] = $value;
            }

            return $values;
        })();

        Loop::futureTick(static function () use ($items): void {
            $items->dispose();
            $items->push('late');
            $items->complete();
            $items->fail(new RuntimeException('late failure'));
            $items->dispose();
        });

        self::assertSame([], await($consumer));
        self::assertSame(1, $cleanupCalls);
    }

    #[Test]
    public function disposeDiscardsValuesAlreadyBuffered(): void
    {
        $items = PushIterable::withoutCleanup();
        $items->push('discarded');
        $items->dispose();

        self::assertSame([], iterator_to_array($items, true));
    }

    #[Test]
    public function cleanupExceptionDoesNotBreakTerminalStateOrRepeatCleanup(): void
    {
        $cleanupCalls = 0;
        $items        = new PushIterable(static function () use (&$cleanupCalls): never {
            $cleanupCalls++;

            throw new RuntimeException('cleanup failed');
        });

        $items->push('buffered');
        $items->complete();
        $items->complete();
        $items->fail(new RuntimeException('ignored failure'));

        self::assertSame(['buffered'], iterator_to_array($items, true));
        $items->dispose();
        self::assertSame(1, $cleanupCalls);
    }

    #[Test]
    public function sourceCallbackCannotRetainIterableAndLatePushAfterDisposeIsIgnored(): void
    {
        $cleanupCalls = 0;
        $items        = new PushIterable(static function () use (&$cleanupCalls): void {
            $cleanupCalls++;
        });

        /** @var WeakReference<PushIterable<int>> $weakItems */
        $weakItems = WeakReference::create($items);
        $callback  = static function (int $value) use ($weakItems): void {
            $items = $weakItems->get();
            if (! ($items instanceof PushIterable)) {
                return;
            }

            $items->push($value);
        };

        $items->dispose();
        $callback(1);

        self::assertSame([], iterator_to_array($items, true));

        unset($items);
        gc_collect_cycles();

        self::assertNull($weakItems->get());
        $callback(2);
        self::assertSame(1, $cleanupCalls);
    }
}
