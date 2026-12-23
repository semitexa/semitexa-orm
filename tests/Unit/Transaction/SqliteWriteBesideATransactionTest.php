<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Transaction;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Adapter\QueryResult;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;

/**
 * Two requests of one worker on SQLite: a statement made outside a transaction is not part of the
 * one another request has open. MEASURED on 2026-12-23: B's plain INSERT, told "stored", was gone
 * after A's rollback.
 */
final class SqliteWriteBesideATransactionTest extends TestCase
{
    private string $file = '';

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            if ($this->file !== '' && is_file($this->file . $suffix)) {
                unlink($this->file . $suffix);
            }
        }
    }

    /** @return iterable<string, array{bool, list<string>}> */
    public static function databases(): iterable
    {
        yield 'a file: only what is committed is read' => [false, []];
        yield 'in memory: one connection, which sees it all' => [true, ['A']];
    }

    /** @param list<string> $readMeanwhile */
    #[Test]
    #[DataProvider('databases')]
    public function a_write_outside_a_transaction_survives_its_rollback(bool $memory, array $readMeanwhile): void
    {
        $log = [];
        $orm = $this->orm($memory);
        Coroutine\run(static function () use ($orm, &$log): void {
            $orm->getAdapter()->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, who TEXT)');
            $both = new WaitGroup(2);
            Coroutine::create(static function () use ($orm, $both, &$log): void {
                try {
                    $orm->getTransactionManager()->run(static function (DatabaseAdapterInterface $tx) use ($orm, &$log): void {
                        $tx->execute("INSERT INTO t (who) VALUES ('A')");
                        Coroutine::sleep(0.05);
                        $log['A reads'] = self::who($orm->getAdapter()->query('SELECT who FROM t'));
                        $orm->getAdapter()->execute("INSERT INTO t (who) VALUES ('A by the adapter itself')");
                        throw new \RuntimeException('A rolls back');
                    });
                } catch (\RuntimeException $e) {
                    $log['A'] = $e->getMessage();
                }
                $both->done();
            });
            Coroutine::create(static function () use ($orm, $both, &$log): void {
                Coroutine::sleep(0.01);
                $log['B reads'] = self::who($orm->getQueryAdapter()->query('SELECT who FROM t'));
                $log['B stored'] = $orm->getQueryAdapter()->execute("INSERT INTO t (who) VALUES ('B')")->rowCount;
                $both->done();
            });
            $both->wait();
            $log['stored'] = self::who($orm->getAdapter()->query('SELECT who FROM t'));
        });
        $orm->shutdown();

        ksort($log);
        self::assertSame(['A' => 'A rolls back', 'A reads' => ['A'], 'B reads' => $readMeanwhile, 'B stored' => 1, 'stored' => ['B']], $log);
    }

    #[Test]
    public function many_writers_of_both_kinds_lose_nothing(): void
    {
        $orm = $this->orm(false);
        $counted = null;
        $errors = [];
        Coroutine\run(static function () use ($orm, &$counted, &$errors): void {
            $orm->getAdapter()->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, who TEXT)');
            $all = new WaitGroup(20);
            for ($i = 0; $i < 20; $i++) {
                Coroutine::create(static function () use ($orm, $all, $i, &$errors): void {
                    try {
                        $write = static function (DatabaseAdapterInterface $db): void {
                            $db->execute("INSERT INTO t (who) VALUES ('x')");
                            Coroutine::sleep(0.002);
                            $db->execute("INSERT INTO t (who) VALUES ('y')");
                        };
                        $i % 2 === 0 ? $orm->getTransactionManager()->run($write) : $write($orm->getQueryAdapter());
                    } catch (\Throwable $e) {
                        $errors[] = $e->getMessage();
                    }
                    $all->done();
                });
            }
            $all->wait();
            $counted = $orm->getAdapter()->query('SELECT COUNT(*) FROM t')->fetchColumn();
        });
        $orm->shutdown();

        self::assertSame([], $errors);
        self::assertSame(40, $counted);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function besideTheHolder(): iterable
    {
        yield 'a read' => ['SELECT who FROM t', true];
        yield 'a read with a CTE' => ['WITH x AS (SELECT who FROM t) SELECT who FROM x', true];
        yield 'a read after a comment' => ["/* list */ -- all\n SELECT who FROM t", true];
        yield 'a read whose CTE has a quoted name' => ['WITH [x] AS (SELECT who FROM t) SELECT who FROM [x]', true];
        yield 'a read whose CTE has a name in letters of its own' => ['WITH café AS (SELECT who FROM t) SELECT who FROM café', true];
        yield 'a read of a column named after a write' => ["WITH x AS (SELECT who, 'today' AS updated_at FROM t) SELECT who FROM x WHERE updated_at <> ''", true];
        yield 'a look at the schema' => ['PRAGMA table_info("t")', true];
        yield 'a setting' => ['PRAGMA user_version = 7', false];
        yield 'a read that calls replace()' => ["WITH x AS (SELECT replace(who, 'a', 'b') AS who FROM t) SELECT who FROM x", true];
        yield 'a read naming a write waits, to be sure' => ["WITH x AS (SELECT 'delete' AS who) SELECT who FROM x", false];
        yield 'a write behind a bracket' => ["WITH x AS (SELECT 'B' AS [) SELECT]) INSERT INTO t (who) SELECT * FROM x", false];
        yield 'a replace with a CTE' => ["WITH x AS (SELECT 'B' AS who) REPLACE INTO t (who) SELECT who FROM x", false];
        yield 'a write with a CTE' => ["WITH x AS (SELECT 'B' AS who) INSERT INTO t (who) SELECT who FROM x", false];
        yield 'a write after a comment' => ["/* SELECT */ DELETE FROM t", false];
    }

    /** Review, semitexa-orm#158: a transaction waiting for a child that only reads timed out by how the read was spelled. */
    #[Test]
    #[DataProvider('besideTheHolder')]
    public function a_read_waits_for_nobody_however_it_is_spelled(string $sql, bool $reads): void
    {
        $orm = $this->orm(false);
        $before = null;
        Coroutine\run(static function () use ($orm, $sql, &$before): void {
            $orm->getAdapter()->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, who TEXT)');
            $orm->getTransactionManager()->run(static function () use ($orm, $sql, &$before): void {
                $done = false;
                Coroutine::create(static function () use ($orm, $sql, &$done): void {
                    $orm->getQueryAdapter()->query($sql);
                    $done = true;
                });
                Coroutine::sleep(0.02);
                $before = $done;
            });
        });
        $orm->shutdown();

        self::assertSame($reads, $before);
    }

    /** @return list<string> */
    private static function who(QueryResult $result): array
    {
        return array_map(static fn (array $row): string => is_string($row['who'] ?? null) ? $row['who'] : '', array_values($result->fetchAll()));
    }

    /**
     * Review, orm#158: SyncEngine and an app's own code send BEGIN as a statement. With the turn
     * given back after each statement, B wrote inside that transaction and its ROLLBACK took B's row.
     */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function a_begin_sent_as_a_statement_keeps_the_turn_until_it_is_over(bool $memory): void
    {
        $log = [];
        $orm = $this->orm($memory);
        Coroutine\run(static function () use ($orm, &$log): void {
            $db = $orm->getAdapter();
            self::assertInstanceOf(SqliteAdapter::class, $db);
            $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, who TEXT)');
            $all = new WaitGroup(6);
            $do = static function (string $who, \Closure $work) use ($all, &$log): void {
                Coroutine::create(static function () use ($who, $work, $all, &$log): void {
                    try {
                        $work();
                        $log[$who] = 'done';
                    } catch (\Throwable $e) {
                        $log[$who] = $e->getMessage();
                    }
                    $all->done();
                });
            };
            $start = microtime(true);
            $do('A holds it', static fn () => $orm->getTransactionManager()->run(static fn () => Coroutine::sleep(0.03)));
            $do('B by hand', static function () use ($db, $orm): void {
                $db->execute('BEGIN');
                $db->execute("INSERT INTO t (who) VALUES ('B, undone')");
                try {
                    $orm->getTransactionManager()->run(static fn () => null);
                } finally {
                    $db->query('ROLLBACK');
                }
            });
            // Ended on the connection itself, which the adapter does not see.
            $do('F on its PDO', static function () use ($db, $orm): void {
                $db->execute('BEGIN');
                $db->execute("INSERT INTO t (who) VALUES ('F')");
                $db->getPdo()->commit();
                $orm->getTransactionManager()->run(static fn (DatabaseAdapterInterface $tx) => $tx->execute("INSERT INTO t (who) VALUES ('F again')"));
                $db->execute('BEGIN');
                $db->getPdo()->commit();
            });
            $do('C', static fn () => $db->execute("INSERT INTO t (who) VALUES ('C')"));
            // Ends without ending its transaction: the next in line is not kept waiting for it.
            $do('D leaves', static function () use ($db): void {
                $db->execute('BEGIN');
                $db->execute("INSERT INTO t (who) VALUES ('D, undone')");
            });
            $do('E', static fn () => $orm->getTransactionManager()->run(static fn (DatabaseAdapterInterface $tx) => $tx->execute("INSERT INTO t (who) VALUES ('E')")));
            $all->wait();
            $log['in time'] = microtime(true) - $start < 5.0;
            $log['stored'] = self::who($db->query('SELECT who FROM t ORDER BY who'));
        });
        $orm->shutdown();

        ksort($log);
        self::assertSame([
            'A holds it' => 'done',
            'B by hand' => 'This coroutine already has a transaction open on connection "default", begun with a BEGIN of its own: end that one first.',
            'C' => 'done',
            'D leaves' => 'done',
            'E' => 'done',
            'F on its PDO' => 'done',
            'in time' => true,
            'stored' => ['C', 'E', 'F', 'F again'],
        ], $log);
    }

    /** Review, orm#158: the owner waits for a writer after ending its BEGIN where the adapter does not see it. */
    #[Test]
    public function a_begin_ended_on_the_pdo_holds_no_one_up(): void
    {
        $log = [];
        $orm = $this->orm(false);
        Coroutine\run(static function () use ($orm, &$log): void {
            $db = $orm->getAdapter();
            self::assertInstanceOf(SqliteAdapter::class, $db);
            $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, who TEXT)');
            $db->execute('BEGIN');
            $log[] = $db->inTransaction() ? 'mine' : 'none';
            $other = new WaitGroup(1);
            Coroutine::create(static function () use ($db, $other, &$log): void {
                $log[] = $db->inTransaction() ? 'mine too' : 'not mine';
                $other->done();
            });
            $other->wait();
            $db->getPdo()->commit();
            $other = new WaitGroup(1);
            $start = microtime(true);
            Coroutine::create(static function () use ($db, $other, &$log): void {
                try {
                    $db->execute("INSERT INTO t (who) VALUES ('B')");
                } catch (\Throwable $e) {
                    $log[] = $e::class;
                }
                $other->done();
            });
            $other->wait();
            $log[] = microtime(true) - $start < 5.0 ? 'in time' : 'late';
            $log[] = self::who($db->query('SELECT who FROM t'));
        });
        $orm->shutdown();

        self::assertSame(['mine', 'not mine', 'in time', ['B']], $log);
    }

    /**
     * Review, orm#158: in memory run() is on the shared connection, and SyncEngine beside it took
     * that transaction for its own: its DDL ran in none, and what ran before a failure stayed.
     */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function a_transaction_of_another_coroutine_is_not_the_callers(bool $memory): void
    {
        $log = [];
        $orm = $this->orm($memory);
        Coroutine\run(static function () use ($orm, &$log): void {
            $db = $orm->getAdapter();
            self::assertInstanceOf(SqliteAdapter::class, $db);
            $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, who TEXT)');
            $orm->getTransactionManager()->run(static function () use ($db, &$log): void {
                $log['the holder'] = $db->inTransaction();
                $other = new WaitGroup(1);
                Coroutine::create(static function () use ($db, $other, &$log): void {
                    $log['another'] = $db->inTransaction();
                    $other->done();
                });
                $other->wait();
            });
            $log['after'] = $db->inTransaction();
        });
        $orm->shutdown();

        self::assertSame(['the holder' => true, 'another' => false, 'after' => false], $log);
    }

    /** Review, orm#158: a second connection to a database in memory is another, empty one. */
    #[Test]
    #[TestWith(['sqlite::memory:', true])]
    #[TestWith(['sqlite:file:db?cache=private&mode=memory', true])]
    #[TestWith(['sqlite:file:db?mode=memory#part', true])]
    #[TestWith(['sqlite:file:db#?mode=memory', false])]
    #[TestWith(['sqlite:/data/mode=memory.sqlite', false])]
    public function a_database_in_memory_is_known_by_its_parameters(string $dsn, bool $private): void
    {
        self::assertSame($private, (new \ReflectionMethod(SqliteAdapter::class, 'isPrivateDatabase'))->invoke(new SqliteAdapter($dsn)));
    }

    private function orm(bool $memory): OrmManager
    {
        if (!$memory) {
            // A name is no mode (review, orm#158): this one is a file for all it says.
            $this->file = sys_get_temp_dir() . '/orm-turn-mode=memory-' . bin2hex(random_bytes(6)) . '.sqlite';
        }

        return new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqlitePath: $memory ? null : $this->file, sqliteMemory: $memory));
    }
}
