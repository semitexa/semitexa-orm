<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Transaction;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\ConnectionPool;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Support\RequiresDatabase;
use Semitexa\Orm\Tests\Support\RunsAsAWorker;

final class SharedPoolOnMySqlTest extends TestCase
{
    use RequiresDatabase;
    use RunsAsAWorker;

    private const TABLE = 'one_pool_probe';

    /**
     * Two stores that made their own managers, in a worker whose pool has one place: one is in a transaction, and the
     * other asks past it, by getAdapter(). They share the pool, not the session, and nobody waits for a place it holds
     * itself.
     */
    #[Test]
    public function a_statement_past_the_transaction_is_answered_while_the_pool_is_used_up(): void
    {
        $setUp = self::mysqlOrm('SQLite has no pool')->getAdapter();
        $setUp->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        $setUp->execute('CREATE TABLE ' . self::TABLE . ' (id INT PRIMARY KEY)');
        $seen = [];
        try {
            $this->inAWorker(static function () use (&$seen): void {
                $config = new ConnectionConfig(...['poolSize' => 1] + get_object_vars(ConnectionConfig::fromEnvironment()));
                [$orders, $settings] = [new OrmManager(config: $config), new OrmManager(config: $config)];
                $count = static fn (DatabaseAdapterInterface $by): mixed => $by->execute('SELECT COUNT(*) AS n FROM ' . self::TABLE)->rows[0]['n'] ?? null;
                $began = microtime(true);
                $orders->getTransactionManager()->run(static function () use ($orders, $settings, $count, &$seen): void {
                    $orders->getQueryAdapter()->execute('INSERT INTO ' . self::TABLE . ' (id) VALUES (1)');
                    $seen['in the transaction'] = [$count($orders->getQueryAdapter()), $count($settings->getAdapter())];
                });
                $seen['after it'] = [$count($orders->getQueryAdapter()), $count($settings->getAdapter())];
                $seen['waited'] = microtime(true) - $began > 5.0;
                $pool = $orders->getPool();
                $seen['one pool'] = $pool === $settings->getPool();
                $seen['kept'] = $pool instanceof ConnectionPool ? $pool->getStats()['created'] : null;
            });
        } finally {
            $setUp->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        }

        self::assertSame(['in the transaction' => [1, 0], 'after it' => [1, 1], 'waited' => false, 'one pool' => true, 'kept' => 1], $seen);
    }

    #[Test]
    public function a_connection_has_the_time_the_config_gives_a_query(): void
    {
        self::mysqlOrm('SQLite sets no such limit');
        $orm = new OrmManager(config: new ConnectionConfig(...['queryTimeout' => 1.5] + get_object_vars(ConnectionConfig::fromEnvironment())));

        $answers = static fn (string $sql): mixed => $orm->getAdapter()->execute($sql)->rows[0]['it'] ?? null;
        $version = $answers('SELECT VERSION() AS it');
        self::assertIsString($version);

        // verify:accept-test-change MariaDB has a variable of its own for it, in seconds; what MySQL is asked is the same
        if (stripos($version, 'mariadb') !== false) {
            self::assertEquals(1.5, $answers('SELECT @@SESSION.max_statement_time AS it'));
        } else {
            self::assertEquals(1500, $answers('SELECT @@SESSION.max_execution_time AS it'));
        }
    }
}
