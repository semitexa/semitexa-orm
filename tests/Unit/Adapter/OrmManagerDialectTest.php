<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Adapter;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\ConnectionPool;
use Semitexa\Orm\Adapter\NullConnectionPool;
use Semitexa\Orm\Adapter\SingleConnectionPool;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;

/**
 * tk-orm-dialect-layer, step 5: OrmManager decides pooling by the dialect of
 * its driver, not by comparing the driver name; the outcome is the same.
 */
final class OrmManagerDialectTest extends TestCase
{
    /** The container binds getPool() for every app, so a throw here stopped an app on SQLite before its first request. */
    #[Test]
    public function a_dialect_without_a_pool_gives_one_that_holds_no_connection(): void
    {
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));

        $pool = $orm->getPool();
        self::assertInstanceOf(NullConnectionPool::class, $pool);
        self::assertFalse($pool->supportsTenantSwitch(), 'a tenant with a site of its own is served, not switched to');
        self::assertEquals(1, $orm->getAdapter()->query('SELECT 1 AS one')->fetchColumn(), 'the adapter works beside it');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('does not need pooling');
        $pool->pop();
    }

    #[Test]
    public function a_pooled_dialect_gives_a_pool_without_connecting(): void
    {
        $pool = (new OrmManager(config: new ConnectionConfig(driver: 'mysql')))->getPool();

        self::assertContains($pool::class, [ConnectionPool::class, SingleConnectionPool::class]);
    }
}
