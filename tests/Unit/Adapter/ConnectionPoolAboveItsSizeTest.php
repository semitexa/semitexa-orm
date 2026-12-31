<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Adapter;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\ConnectionPool;
use Swoole\Coroutine;

/**
 * Code that holds a connection may need a second one: a transaction with a statement that goes past it, by getAdapter().
 * With every place taken by such callers each of them would wait for the others until the time is up.
 */
final class ConnectionPoolAboveItsSizeTest extends TestCase
{
    #[Test]
    public function who_holds_a_connection_waits_for_no_second_one(): void
    {
        $this->inACoroutine(function (): void {
            $pool = new ConnectionPool(1, static fn (): \PDO => new \PDO('sqlite::memory:'));
            $first = $pool->pop();

            $began = microtime(true);
            $second = $pool->pop(5.0);
            $third = $pool->pop(5.0);
            self::assertLessThan(1.0, microtime(true) - $began);
            self::assertCount(3, array_unique(array_map(spl_object_id(...), [$first, $second, $third])));
            self::assertSame(['created' => 1, 'available' => 0, 'above_size' => 2], $this->counted($pool));

            // Only the one with a place is kept, whatever comes back first.
            $dropped = \WeakReference::create($second);
            $pool->push($second);
            unset($second);
            self::assertNull($dropped->get(), 'closed: nothing holds it');
            $pool->push($first);
            $pool->push($third);
            self::assertSame(['created' => 1, 'available' => 1, 'above_size' => 2], $this->counted($pool));
            self::assertSame($first, $pool->pop());
        });
    }

    #[Test]
    public function a_free_connection_goes_before_one_above_the_size(): void
    {
        $this->inACoroutine(function (): void {
            $pool = new ConnectionPool(2, static fn (): \PDO => new \PDO('sqlite::memory:'));
            [$first, $second] = [$pool->pop(), $pool->pop()];
            $pool->push($second);

            self::assertSame($second, $pool->pop());
            self::assertNotSame($first, $second);
            self::assertSame(['created' => 2, 'available' => 0, 'above_size' => 0], $this->counted($pool));
        });
    }

    #[Test]
    public function one_above_the_size_left_by_a_coroutine_that_ended_takes_no_place(): void
    {
        $this->inACoroutine(function (): void {
            $pool = new ConnectionPool(1, static fn (): \PDO => new \PDO('sqlite::memory:'));
            $left = Coroutine::create(static function () use ($pool): void {
                $pool->pop();
                $pool->pop();
            });
            self::assertTrue(Coroutine::join([(int) $left], 2.0));

            self::assertSame(['created' => 1, 'available' => 1, 'above_size' => 1], $this->counted($pool));
            self::assertSame(2, $pool->getStats()['reclaimed_from_dead_coroutines']);
        });
    }

    /** @return array<string, int> */
    private function counted(ConnectionPool $pool): array
    {
        return array_intersect_key($pool->getStats(), ['created' => 0, 'available' => 0, 'above_size' => 0]);
    }

    /** What fails in there fails the test, not the process. */
    private function inACoroutine(\Closure $does): void
    {
        $failure = null;
        Coroutine\run(static function () use ($does, &$failure): void {
            try {
                $does();
            } catch (\Throwable $e) {
                $failure = $e;
            }
        });
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }
}
