<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Transaction;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\NullConnectionPool;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Exception\LockWaitTimeoutException;
use Semitexa\Orm\Application\Service\Transaction\TransactionManager;

/**
 * On the SQLite path beginTransaction() used to run OUTSIDE the try/finally.
 * A failure there skipped the cleanup, leaving depth=1 and an active
 * connection behind — so the NEXT run() on the same coroutine took the
 * nested-savepoint branch against a transaction that was never opened, and
 * every later transaction on that coroutine was corrupt.
 */
final class TransactionManagerSqliteBeginFailureTest extends TestCase
{
    #[Test]
    public function a_failing_begin_leaves_no_transaction_state_behind(): void
    {
        $adapter = new BeginRefusingSqliteAdapter();
        $manager = new TransactionManager(new NullConnectionPool(), $adapter);

        $callbackRan = false;

        try {
            $manager->run(static function () use (&$callbackRan) {
                $callbackRan = true;

                return null;
            });
            self::fail('the BEGIN failure must propagate');
        } catch (\Throwable $e) {
            self::assertStringContainsString('cannot start a transaction', $e->getMessage());
        }

        self::assertFalse($callbackRan, 'the callback must not run when the transaction never opened');
        self::assertFalse($manager->isActive(), 'depth must be reset so the next run() takes the OUTER branch');
        self::assertSame([], $manager->getPendingEvents());
        self::assertNull($manager->currentAdapter(), 'no transaction adapter may linger');
    }

    #[Test]
    public function a_begin_refused_without_a_throw_runs_no_callback(): void
    {
        // ERRMODE_SILENT: BEGIN IMMEDIATE answers false. The callback must not
        // run, or its writes autocommit outside any transaction (orm#136).
        $manager = new TransactionManager(new NullConnectionPool(), new SilentBeginRefusingSqliteAdapter());
        $callbackRan = false;

        try {
            $manager->run(static function () use (&$callbackRan) {
                $callbackRan = true;
                return null;
            });
            self::fail('a refused BEGIN must throw');
        } catch (\Throwable $e) {
            self::assertInstanceOf(LockWaitTimeoutException::class, $e);
            self::assertSame(5, $e->driverCode, 'classified from the connection\'s errorInfo');
        }

        self::assertFalse($callbackRan, 'no callback may run without a transaction');
        self::assertFalse($manager->isActive());
        self::assertNull($manager->currentAdapter());
    }
}

/** The same refusal on a connection in ERRMODE_SILENT: exec() answers false. */
final class SilentBeginRefusingSqliteAdapter extends SqliteAdapter
{
    private ?\PDO $refusing = null;

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
    }

    public function getPdo(): \PDO
    {
        return $this->refusing ??= new SilentBeginRefusingPdo();
    }

    public function getServerVersion(): string
    {
        return '3.45.0';
    }
}

final class SilentBeginRefusingPdo extends \PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    }

    public function exec(string $statement): int|false
    {
        return preg_match('/^\s*BEGIN\b/i', $statement) === 1 ? false : parent::exec($statement);
    }

    /** @return array{0: string, 1: int, 2: string} */
    public function errorInfo(): array
    {
        return ['HY000', 5, 'database is locked'];
    }
}

/** A SQLite adapter whose connection refuses to open a transaction. */
final class BeginRefusingSqliteAdapter extends SqliteAdapter
{
    private ?\PDO $refusing = null;

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
    }

    public function getPdo(): \PDO
    {
        return $this->refusing ??= new BeginRefusingPdo();
    }

    public function getServerVersion(): string
    {
        return '3.45.0';
    }
}

/** A PDO that fails to begin a transaction, like a locked/unusable database file. */
final class BeginRefusingPdo extends \PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
    }

    public function beginTransaction(): bool
    {
        throw new \PDOException('SQLSTATE[HY000]: General error: 5 cannot start a transaction within a transaction');
    }

    // The manager opens its SQLite transactions with a raw BEGIN IMMEDIATE
    // (tk-orm-sqlite-transactions-begin-deferred): refuse that one too.
    public function exec(string $statement): int|false
    {
        if (preg_match('/^\s*BEGIN\b/i', $statement) === 1) {
            $this->beginTransaction();
        }

        return parent::exec($statement);
    }
}
