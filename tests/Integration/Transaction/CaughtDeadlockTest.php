<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Transaction;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Exception\DeadlockException;
use Semitexa\Orm\Exception\LockWaitTimeoutException;
use Semitexa\Orm\Exception\TransactionAbortedException;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Support\RequiresDatabase;

/**
 * A deadlock ends the MySQL transaction: the server rolls the victim back at
 * once. A callback that catches the DeadlockException and carries on used to
 * write on with autocommit: what it wrote before the deadlock was gone, what
 * it wrote after was committed, and run() failed with "There is no active
 * transaction", which runWithRetry() does not replay.
 *
 * A lock wait timeout is not that: MySQL undoes only the statement and keeps
 * the transaction (innodb_rollback_on_timeout is off by default).
 */
final class CaughtDeadlockTest extends TestCase
{
    use RequiresDatabase;

    private const TABLE = 'orm_test_caught_deadlock';

    #[Test]
    public function after_a_caught_deadlock_nothing_more_is_written_and_run_rethrows_it(): void
    {
        self::mysqlOrm('deadlocks are InnoDB\'s')->shutdown();
        // enableCoroutine() and Coroutine\run() leave the runtime hooks on and a
        // hook_flags coroutine option set. Put back: the hooks found, then the
        // option. Coroutine::set() cannot remove a key, and an absent
        // hook_flags is Coroutine\run()'s SWOOLE_HOOK_ALL default, so that is
        // what an absent one is set back to (a hook_flags of 0 would turn the
        // default off for every later run()). Setting it re-applies it to the
        // runtime, as Coroutine\run() itself leaves it.
        $previousHooks = \Swoole\Runtime::getHookFlags();
        $previousOptions = \Swoole\Coroutine::getOptions() ?? [];
        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        $outcome = null;
        $afterTheDeadlock = null;
        $rows = [];

        try {
            \Swoole\Coroutine\run(function () use (&$outcome, &$afterTheDeadlock, &$rows): void {
                $orm = $this->freshTable();
                $other = new OrmManager();
                $otherSession = $other->getPool()->pop();
                $holdsRowTwo = new \Swoole\Coroutine\Channel(1);
                $aHoldsRowOne = new \Swoole\Coroutine\Channel(1);
                $otherDone = new \Swoole\Coroutine\Channel(1);

                // The other session: it takes row two, writes enough to be the
                // heavier transaction (InnoDB rolls back the lighter one), then
                // waits for row one, which the transaction under test holds.
                go(function () use ($otherSession, $holdsRowTwo, $aHoldsRowOne, $otherDone): void {
                    $aHoldsRowOne->pop();
                    $otherSession->beginTransaction();
                    $otherSession->exec("UPDATE " . self::TABLE . " SET v = v + 1 WHERE id = 'two'");
                    for ($i = 0; $i < 20; $i++) {
                        $otherSession->exec("INSERT INTO " . self::TABLE . " VALUES ('other-{$i}', 0)");
                    }
                    $holdsRowTwo->push(true);
                    try {
                        $otherSession->exec("UPDATE " . self::TABLE . " SET v = v + 1 WHERE id = 'one'");
                    } finally {
                        $otherSession->rollBack();
                        $otherDone->push(true);
                    }
                });

                try {
                    $orm->getTransactionManager()->run(function (DatabaseAdapterInterface $db) use ($holdsRowTwo, $aHoldsRowOne, &$afterTheDeadlock): void {
                        $db->execute('INSERT INTO ' . self::TABLE . " VALUES ('before', 0)");
                        $db->execute('UPDATE ' . self::TABLE . " SET v = v + 1 WHERE id = 'one'");
                        $aHoldsRowOne->push(true);
                        $holdsRowTwo->pop();
                        \Swoole\Coroutine::sleep(0.3);
                        try {
                            $db->execute('UPDATE ' . self::TABLE . " SET v = v + 1 WHERE id = 'two'");
                        } catch (DeadlockException) {
                            // Caught, and the callback goes on writing.
                        }
                        try {
                            $db->execute('INSERT INTO ' . self::TABLE . " VALUES ('after', 0)");
                            $afterTheDeadlock = 'written';
                        } catch (\Throwable $e) {
                            $afterTheDeadlock = $e::class . ': ' . $e->getMessage();
                        }
                    });
                    $outcome = 'committed';
                } catch (\Throwable $e) {
                    $outcome = $e::class;
                }

                $otherDone->pop();
                $other->getPool()->push($otherSession);
                $other->shutdown();
                $rows = array_column($orm->getAdapter()->execute('SELECT id FROM ' . self::TABLE . " WHERE id IN ('before', 'after') ORDER BY id")->rows, 'id');
                $orm->getAdapter()->execute('DROP TABLE IF EXISTS ' . self::TABLE);
                $orm->shutdown();
            });
        } finally {
            \Swoole\Runtime::setHookFlags($previousHooks);
            \Swoole\Coroutine::set(['hook_flags' => $previousOptions['hook_flags'] ?? SWOOLE_HOOK_ALL] + $previousOptions);
        }

        self::assertSame(DeadlockException::class, $outcome, 'run() rethrows the deadlock, which runWithRetry() replays');
        self::assertIsString($afterTheDeadlock);
        self::assertStringStartsWith(TransactionAbortedException::class, $afterTheDeadlock, 'a statement after the deadlock is refused');
        self::assertStringContainsString('Roll it back', $afterTheDeadlock);
        self::assertStringContainsString('Deadlock', $afterTheDeadlock, 'and the refusal names the deadlock');
        self::assertSame([], $rows, 'neither the row before the deadlock nor one after it is kept');
    }

    #[Test]
    public function after_a_caught_lock_wait_timeout_the_transaction_commits_what_it_wrote(): void
    {
        $orm = self::mysqlOrm('lock wait timeouts are InnoDB\'s');
        $orm->shutdown();
        $orm = $this->freshTable();
        $other = new OrmManager();
        $otherSession = $other->getPool()->pop();
        $otherSession->beginTransaction();
        $otherSession->exec('UPDATE ' . self::TABLE . " SET v = v + 1 WHERE id = 'one'");

        try {
            $timedOut = $orm->getTransactionManager()->run(function (DatabaseAdapterInterface $db): bool {
                $db->execute('SET SESSION innodb_lock_wait_timeout = 1');
                $db->execute('INSERT INTO ' . self::TABLE . " VALUES ('before', 0)");
                try {
                    $db->execute('UPDATE ' . self::TABLE . " SET v = v + 1 WHERE id = 'one'");

                    return false;
                } catch (LockWaitTimeoutException) {
                    $db->execute('INSERT INTO ' . self::TABLE . " VALUES ('after', 0)");

                    return true;
                } finally {
                    $db->execute('SET SESSION innodb_lock_wait_timeout = DEFAULT');
                }
            });
            $otherSession->rollBack();
            $rows = array_column($orm->getAdapter()->execute('SELECT id FROM ' . self::TABLE . " WHERE id IN ('before', 'after') ORDER BY id")->rows, 'id');
        } finally {
            $other->getPool()->push($otherSession);
            $other->shutdown();
            $orm->getAdapter()->execute('DROP TABLE IF EXISTS ' . self::TABLE);
            $orm->shutdown();
        }

        self::assertTrue($timedOut, 'the update waited out the lock and timed out');
        self::assertSame(['after', 'before'], $rows, 'the transaction stayed open and committed both rows');
    }

    private function freshTable(): OrmManager
    {
        $orm = new OrmManager();
        $orm->getAdapter()->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        $orm->getAdapter()->execute('CREATE TABLE ' . self::TABLE . ' (id VARCHAR(32) PRIMARY KEY, v INT NOT NULL) ENGINE=InnoDB');
        $orm->getAdapter()->execute('INSERT INTO ' . self::TABLE . " VALUES ('one', 0), ('two', 0)");

        return $orm;
    }
}
