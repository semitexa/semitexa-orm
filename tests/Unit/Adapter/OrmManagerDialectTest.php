<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Adapter;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\ConnectionPool;
use Semitexa\Orm\Adapter\SingleConnectionPool;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;

/**
 * tk-orm-dialect-layer, step 5: OrmManager decides pooling by the dialect of
 * its driver, not by comparing the driver name; the outcome is the same.
 */
final class OrmManagerDialectTest extends TestCase
{
    #[Test]
    public function a_dialect_without_a_pool_refuses_get_pool(): void
    {
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('getPool() is not applicable for SQLite adapter');
        $orm->getPool();
    }

    #[Test]
    public function a_pooled_dialect_gives_a_pool_without_connecting(): void
    {
        $pool = (new OrmManager(config: new ConnectionConfig(driver: 'mysql')))->getPool();

        self::assertContains($pool::class, [ConnectionPool::class, SingleConnectionPool::class]);
    }
}
