<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Application\Service\Transaction\SingleConnectionAdapter;
use Semitexa\Orm\Domain\Model\SchemaDiff;

/**
 * ORM dialect step 2 (quoting): SyncEngine takes its identifier quote and its
 * SQLite-or-not answer from the connection's dialect. As `instanceof
 * SqliteAdapter` it planned MySQL DDL for a SQLite connection held by a
 * SingleConnectionAdapter.
 */
final class SyncEngineAsksTheDialectTest extends TestCase
{
    #[Test]
    public function a_held_sqlite_connection_gets_sqlite_ddl(): void
    {
        $diff = new SchemaDiff();
        $diff->addDropIndex('items', 'idx_items_title');

        $plan = (new SyncEngine(new SingleConnectionAdapter(new \PDO('sqlite::memory:'), '3.40')))->buildPlan($diff);

        self::assertSame(['DROP INDEX "idx_items_title"'], array_map(static fn ($op): string => $op->sql, $plan->getOperations()));
    }

    #[Test]
    public function the_sqlite_adapter_plans_the_same_ddl_as_before(): void
    {
        $diff = new SchemaDiff();
        $diff->addDropIndex('items', 'idx_items_title');

        $plan = (new SyncEngine(new SqliteAdapter(':memory:')))->buildPlan($diff);

        self::assertSame(['DROP INDEX "idx_items_title"'], array_map(static fn ($op): string => $op->sql, $plan->getOperations()));
    }
}
