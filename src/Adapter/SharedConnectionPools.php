<?php

declare(strict_types=1);

namespace Semitexa\Orm\Adapter;

use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Orm\OrmManager;

/**
 * One pool for the managers of a worker that connect alike.
 *
 * A store built outside the container makes a manager of its own, and every manager made a pool of its own. So a worker
 * held several times DB_POOL_SIZE connections, and three applications used up the 500 of their MySQL server. A pool lives
 * as long as a manager holds it: nothing here keeps one.
 *
 * @internal
 */
final class SharedConnectionPools
{
    /** @var array<string, array{pool: \WeakReference<ConnectionPool>, managers: \WeakMap<OrmManager, true>}> by what a pool connects to */
    #[WorkerState('the pools of this worker and who uses them, held weakly')]
    private static array $pools = [];

    /** @param \Closure(): ConnectionPool $make for the first manager, and for one that comes after the last has gone */
    public static function join(OrmManager $manager, string $connectsTo, \Closure $make): ConnectionPool
    {
        $pool = (self::$pools[$connectsTo]['pool'] ?? null)?->get();
        if ($pool === null) {
            $pool = $make();
            self::$pools = array_filter(self::$pools, static fn (array $shared): bool => $shared['pool']->get() !== null);
            /** @var \WeakMap<OrmManager, true> $managers */
            $managers = new \WeakMap();
            self::$pools[$connectsTo] = ['pool' => \WeakReference::create($pool), 'managers' => $managers];
        }
        self::$pools[$connectsTo]['managers'][$manager] = true;

        return $pool;
    }

    /** Whether nobody else uses the pool of a manager that lets it go: then it may close it. */
    public static function leave(OrmManager $manager, ConnectionPoolInterface $pool): bool
    {
        foreach (self::$pools as $connectsTo => $shared) {
            if ($shared['pool']->get() !== $pool) {
                continue;
            }
            unset($shared['managers'][$manager]);
            if (count($shared['managers']) > 0) {
                return false;
            }
            // The next manager gets a new one: something of this one may hold the closed pool still.
            unset(self::$pools[$connectsTo]);
        }

        return true;
    }
}
