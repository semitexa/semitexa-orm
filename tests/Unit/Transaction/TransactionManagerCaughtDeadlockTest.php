<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Transaction;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\ConnectionPoolInterface;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\QueryResult;
use Semitexa\Orm\Adapter\ServerCapability;
use Semitexa\Orm\Application\Service\Transaction\SharedTestTransaction;
use Semitexa\Orm\Application\Service\Transaction\TransactionManager;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Exception\DeadlockException;
use Semitexa\Orm\Exception\LockWaitTimeoutException;
use Semitexa\Orm\Exception\TransactionAbortedException;
use Semitexa\Orm\OrmManager;

/**
 * A callback that catches a deadlock and carries on: nothing more runs in the
 * transaction the server has ended, and run() throws the deadlock, which
 * runWithRetry() replays. A caught lock wait timeout leaves the transaction
 * to commit. tests/Integration/Transaction/CaughtDeadlockTest proves the same
 * on MySQL; here a statement class stands in for the server's answer.
 */
final class TransactionManagerCaughtDeadlockTest extends TestCase
{
    /** @var array<string, list<int>> the registry as this case found it */
    private array $failuresFound = [];

    protected function setUp(): void
    {
        $this->failuresFound = ScriptedStatement::$failures;
        ScriptedStatement::$failures = [];
    }

    protected function tearDown(): void
    {
        // A static registry: put back as found, nothing a case scripted left behind.
        ScriptedStatement::$failures = $this->failuresFound;
    }

    #[Test]
    public function a_caught_deadlock_refuses_what_follows_and_run_with_retry_replays_the_work(): void
    {
        $pool = new ScriptedPool();
        $manager = new TransactionManager($pool, new ScriptedAdapter());
        ScriptedStatement::$failures = ['UPDATE t SET v = 1' => [1213]];
        $refusals = [];
        $runs = 0;

        $result = $manager->runWithRetry(function (DatabaseAdapterInterface $db) use (&$refusals, &$runs): string {
            $runs++;
            $db->execute('INSERT INTO t VALUES (1)');
            try {
                $db->execute('UPDATE t SET v = 1');
            } catch (DeadlockException) {
            }
            try {
                $db->execute('INSERT INTO t VALUES (2)');
            } catch (TransactionAbortedException $e) {
                $refusals[] = $e->getPrevious();
            }

            return "run {$runs}";
        });

        self::assertSame('run 2', $result, 'the deadlock reached runWithRetry(), which ran the work again');
        self::assertCount(1, $refusals, 'the statement after the caught deadlock was refused');
        self::assertInstanceOf(DeadlockException::class, $refusals[0], 'and the refusal names the deadlock');
        self::assertSame(['INSERT INTO t VALUES (1)', 'UPDATE t SET v = 1', 'INSERT INTO t VALUES (1)', 'UPDATE t SET v = 1', 'INSERT INTO t VALUES (2)'], $pool->executed, 'the refused insert never reached the connection');
        self::assertFalse($manager->isActive());
    }

    #[Test]
    public function a_deadlock_on_the_re_prepared_retry_is_recorded_too(): void
    {
        $pool = new ScriptedPool();
        $manager = new TransactionManager($pool, new ScriptedAdapter());
        // 1615 asks for a re-prepare, and the retried statement deadlocks.
        ScriptedStatement::$failures = ['UPDATE t SET v = 1' => [1615, 1213]];
        $refused = null;

        try {
            $manager->run(function (DatabaseAdapterInterface $db) use (&$refused): void {
                try {
                    $db->execute('UPDATE t SET v = 1');
                } catch (DeadlockException) {
                }
                try {
                    $db->execute('INSERT INTO t VALUES (2)');
                } catch (TransactionAbortedException $e) {
                    $refused = $e;
                }
            });
            self::fail('run() must throw the deadlock');
        } catch (DeadlockException $e) {
            self::assertSame(1213, $e->driverCode);
        }

        self::assertInstanceOf(TransactionAbortedException::class, $refused, 'the statement after it was refused');
        self::assertSame(['UPDATE t SET v = 1', 'UPDATE t SET v = 1'], $pool->executed, 'the update ran twice (re-prepared) and the insert never reached the connection');
    }

    #[Test]
    public function under_a_test_transaction_a_caught_deadlock_refuses_what_follows(): void
    {
        $path = sys_get_temp_dir() . '/semitexa-caught-deadlock-' . bin2hex(random_bytes(6)) . '.sqlite';
        $config = new ConnectionConfig(driver: 'sqlite', sqlitePath: $path);
        $transaction = SharedTestTransaction::begin('caught_deadlock_probe', $config);
        $transaction->connection->exec('CREATE TABLE t (v INTEGER)');
        $pool = new ScriptedPool();
        $transaction->connection->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [ScriptedStatement::class, [$pool]]);
        ScriptedStatement::$failures = ['UPDATE t SET v = 1' => [1213]];
        $refused = null;

        try {
            $manager = new OrmManager(config: $config, connectionName: 'caught_deadlock_probe');
            $manager->getTransactionManager()->run(function (DatabaseAdapterInterface $db) use (&$refused): void {
                try {
                    $db->execute('UPDATE t SET v = 1');
                } catch (DeadlockException) {
                }
                try {
                    $db->execute('INSERT INTO t VALUES (2)');
                } catch (TransactionAbortedException $e) {
                    $refused = $e;
                }
            });
            self::fail('run() must throw the deadlock');
        } catch (DeadlockException $e) {
            self::assertSame(1213, $e->driverCode);
        } finally {
            $transaction->rollBack();
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        self::assertInstanceOf(TransactionAbortedException::class, $refused, 'the statement after it was refused');
        self::assertSame(['UPDATE t SET v = 1'], $pool->executed, 'the insert never reached the connection');
    }

    #[Test]
    public function under_a_test_transaction_an_uncaught_refusal_leaves_run_as_the_deadlock(): void
    {
        $path = sys_get_temp_dir() . '/semitexa-caught-deadlock-' . bin2hex(random_bytes(6)) . '.sqlite';
        $config = new ConnectionConfig(driver: 'sqlite', sqlitePath: $path);
        $transaction = SharedTestTransaction::begin('caught_deadlock_probe', $config);
        $transaction->connection->exec('CREATE TABLE t (v INTEGER)');
        $transaction->connection->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [ScriptedStatement::class, [new ScriptedPool()]]);
        ScriptedStatement::$failures = ['UPDATE t SET v = 1' => [1213]];

        try {
            $manager = new OrmManager(config: $config, connectionName: 'caught_deadlock_probe');
            $manager->getTransactionManager()->run(function (DatabaseAdapterInterface $db): void {
                try {
                    $db->execute('UPDATE t SET v = 1');
                } catch (DeadlockException) {
                }
                $db->execute('INSERT INTO t VALUES (2)');
            });
            self::fail('run() must throw');
        } catch (\Throwable $e) {
            self::assertInstanceOf(DeadlockException::class, $e, 'the deadlock, which runWithRetry() matches, not the refusal');
        } finally {
            $transaction->rollBack();
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    #[Test]
    public function a_nested_run_after_a_caught_deadlock_is_refused(): void
    {
        $manager = new TransactionManager(new ScriptedPool(), new ScriptedAdapter());
        ScriptedStatement::$failures = ['UPDATE t SET v = 1' => [1213]];
        $nestedRuns = new \ArrayObject();

        try {
            $manager->run(function (DatabaseAdapterInterface $db) use ($manager, $nestedRuns): void {
                try {
                    $db->execute('UPDATE t SET v = 1');
                } catch (DeadlockException) {
                }
                try {
                    $manager->run(function () use ($nestedRuns): void {
                        $nestedRuns->append(true);
                    });
                } catch (TransactionAbortedException) {
                }
            });
            self::fail('run() must throw the deadlock');
        } catch (DeadlockException $e) {
            self::assertSame(1213, $e->driverCode);
        }

        self::assertCount(0, $nestedRuns, 'no savepoint opens in an ended transaction');
        self::assertFalse($manager->isActive());
    }

    #[Test]
    public function an_uncaught_refusal_leaves_run_as_the_deadlock(): void
    {
        $manager = new TransactionManager(new ScriptedPool(), new ScriptedAdapter());
        ScriptedStatement::$failures = ['UPDATE t SET v = 1' => [1213]];

        $this->expectException(DeadlockException::class);
        $manager->run(function (DatabaseAdapterInterface $db): void {
            try {
                $db->execute('UPDATE t SET v = 1');
            } catch (DeadlockException) {
            }
            $db->execute('INSERT INTO t VALUES (2)');
        });
    }

    #[Test]
    public function a_caught_lock_wait_timeout_leaves_the_transaction_to_commit(): void
    {
        $pool = new ScriptedPool();
        $manager = new TransactionManager($pool, new ScriptedAdapter());
        ScriptedStatement::$failures = ['UPDATE t SET v = 1' => [1205]];

        $result = $manager->run(function (DatabaseAdapterInterface $db): string {
            try {
                $db->execute('UPDATE t SET v = 1');
            } catch (LockWaitTimeoutException) {
            }
            $db->execute('INSERT INTO t VALUES (2)');

            return 'committed';
        });

        self::assertSame('committed', $result);
        self::assertContains('INSERT INTO t VALUES (2)', $pool->executed, 'the statement after the timeout ran');
    }
}

/** A non-SQLite adapter, so run() takes the pooled path MySQL takes. */
final class ScriptedAdapter implements DatabaseAdapterInterface
{
    public function supports(ServerCapability $capability): bool { return true; }
    public function getServerVersion(): string { return '8.0.0'; }
    public function execute(string $sql, array $params = []): QueryResult { return new QueryResult(); }
    public function query(string $sql): QueryResult { return new QueryResult(); }
    public function lastInsertId(): string { return '0'; }
}

/** A SQLite connection per pop whose statements answer from ScriptedStatement's script. */
final class ScriptedPool implements ConnectionPoolInterface
{
    /** @var list<string> */
    public array $executed = [];

    public function pop(?float $timeout = null): \PDO
    {
        $pdo = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE t (v INTEGER)');
        $pool = $this;
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [ScriptedStatement::class, [$pool]]);

        return $pdo;
    }

    public function push(\PDO $connection): void {}
    public function close(): void {}
    public function getSize(): int { return 3; }
    public function getAvailable(): int { return 3; }
    public function switchTo(string $tenantId): void {}
}

/** Fails a scripted statement once with the given MySQL error code, as the server would. */
class ScriptedStatement extends \PDOStatement
{
    /** @var array<string, list<int>> SQL => the driver codes it fails with, one per run */
    public static array $failures = [];

    protected function __construct(private readonly ScriptedPool $pool) {}

    /** @param array<mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        $this->pool->executed[] = $this->queryString;
        $code = null;
        if ((self::$failures[$this->queryString] ?? []) !== []) {
            $code = array_shift(self::$failures[$this->queryString]);
        }
        if ($code !== null) {
            $e = new \PDOException("SQLSTATE[HY000]: General error: {$code} scripted");
            $e->errorInfo = [$code === 1213 ? '40001' : 'HY000', $code, 'scripted'];
            throw $e;
        }
        if (str_starts_with($this->queryString, 'UPDATE') || str_starts_with($this->queryString, 'INSERT')) {
            return true;
        }

        return parent::execute($params);
    }
}
