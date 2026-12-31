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
use Swoole\Coroutine;

final class SharedPoolOnMySqlTest extends TestCase
{
    use RequiresDatabase;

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
        $failure = null;
        try {
            Coroutine\run(static function () use (&$seen, &$failure): void {
                try {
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
                } catch (\Throwable $e) {
                    $failure = $e;
                }
            });
        } finally {
            $setUp->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }

        self::assertSame(['in the transaction' => [1, 0], 'after it' => [1, 1], 'waited' => false, 'one pool' => true, 'kept' => 1], $seen);
    }

    #[Test]
    public function a_connection_has_the_time_the_config_gives_a_query(): void
    {
        self::mysqlOrm('SQLite sets no such limit');
        $orm = new OrmManager(config: new ConnectionConfig(...['queryTimeout' => 1.5] + get_object_vars(ConnectionConfig::fromEnvironment())));

        self::assertEquals([['ms' => 1500]], $orm->getAdapter()->execute('SELECT @@SESSION.max_execution_time AS ms')->rows);
    }
}
