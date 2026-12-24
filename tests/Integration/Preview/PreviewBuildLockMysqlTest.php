<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Preview;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Adapter\MysqlAdapter;
use Semitexa\Orm\Application\Service\Preview\PreviewBuildLock;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Support\RequiresDatabase;

/** Review, orm#157: on MySQL the build lock is a GET_LOCK held by a connection of its own. */
final class PreviewBuildLockMysqlTest extends TestCase
{
    use RequiresDatabase;

    #[Test]
    public function one_build_holds_the_database_until_it_lets_go(): void
    {
        $orm = self::mysqlOrm('GET_LOCK is MySQL\'s');
        $database = $orm->getDatabaseName();
        $connect = static fn (): OrmManager => self::configuredOrm();

        $first = PreviewBuildLock::acquire(DialectResolver::forDriver('mysql'), $database, $connect);
        self::assertNotNull($first);
        try {
            self::assertNull(PreviewBuildLock::acquire(DialectResolver::forDriver('mysql'), $database, $connect), 'a second run is kept out');
            $orm->shutdown(); // a build step's shutdown does not end the lock
            self::assertNull(PreviewBuildLock::acquire(DialectResolver::forDriver('mysql'), $database, $connect));
        } finally {
            $first->release();
        }

        $next = PreviewBuildLock::acquire(DialectResolver::forDriver('mysql'), $database, $connect);
        self::assertNotNull($next, 'released, the next run takes it');
        $next->release();
    }

    /**
     * Review, orm#157: a build whose lock session ended knows it before it writes again.
     *
     * Needs Performance Schema on and SELECT on performance_schema.variables_by_thread and
     * performance_schema.threads for the test user (the project's MySQL image has both): the lock
     * session's own wait_timeout is read from there.
     */
    #[Test]
    public function a_lock_whose_session_ended_is_no_longer_held(): void
    {
        $orm = self::mysqlOrm('GET_LOCK is MySQL\'s');
        $database = $orm->getDatabaseName();
        $lock = PreviewBuildLock::acquire(DialectResolver::forDriver('mysql'), $database, static fn (): OrmManager => self::configuredOrm());
        self::assertNotNull($lock);
        self::assertTrue($lock->holds());
        $name = ['n' => 'semitexa_preview_build_' . substr(hash('sha256', $database), 0, 32)];
        try {
            $timeout = $orm->getAdapter()->execute(
                "SELECT VARIABLE_VALUE AS v FROM performance_schema.variables_by_thread v JOIN performance_schema.threads t ON t.THREAD_ID = v.THREAD_ID WHERE v.VARIABLE_NAME = 'wait_timeout' AND t.PROCESSLIST_ID = IS_USED_LOCK(:n)",
                $name,
            )->fetchOne();
        } catch (\PDOException|\Semitexa\Orm\Exception\DatabaseException $e) {
            $lock->release();
            self::fail('This test reads the lock session\'s wait_timeout from Performance Schema: it needs performance_schema ON and SELECT on performance_schema.variables_by_thread and .threads for the test user. ' . $e->getMessage());
        }
        self::assertSame(['v' => '31536000'], $timeout, 'the idle lock session is not ended by a short wait_timeout');

        $holder = $orm->getAdapter()->execute('SELECT IS_USED_LOCK(:n) AS id', $name)->fetchOne();
        self::assertIsArray($holder);
        self::assertIsNumeric($holder['id'] ?? null);
        $orm->getAdapter()->execute('KILL ' . (int) $holder['id']);

        self::assertFalse($lock->holds());
        $lock->release();
        $orm->shutdown();
    }

    /**
     * Review, orm#157: the build writes through the lock's own session and no other. Once that
     * session is ended from outside, the build's next write fails instead of landing on a fresh
     * session beside the run that took the database over.
     */
    #[Test]
    public function a_build_whose_lock_session_ended_writes_nothing_more(): void
    {
        $orm = self::mysqlOrm('GET_LOCK is MySQL\'s');
        $database = $orm->getDatabaseName();
        $table = 'preview_fence_' . bin2hex(random_bytes(4));
        $lock = PreviewBuildLock::acquire(DialectResolver::forDriver('mysql'), $database, static fn (): OrmManager => self::configuredOrm());
        self::assertNotNull($lock);
        $pool = $lock->writePool();
        self::assertNotNull($pool);
        $writer = new MysqlAdapter($pool, 'default');
        try {
            $writer->execute("CREATE TABLE {$table} (id INT PRIMARY KEY)");
            $writer->execute("INSERT INTO {$table} (id) VALUES (1)");
            $session = $writer->execute('SELECT CONNECTION_ID() AS id')->fetchOne();
            self::assertIsArray($session);
            self::assertIsNumeric($session['id'] ?? null);
            $holder = $orm->getAdapter()->execute('SELECT IS_USED_LOCK(:n) AS id', ['n' => 'semitexa_preview_build_' . substr(hash('sha256', $database), 0, 32)])->fetchOne();
            self::assertSame(['id' => $session['id']], $holder, 'the writes run on the session that holds the lock');

            $orm->getAdapter()->execute('KILL ' . (int) $session['id']);

            try {
                $writer->execute("INSERT INTO {$table} (id) VALUES (2)");
                $refused = null;
            } catch (\Throwable $refused) {
            }
            self::assertNotNull($refused, 'a write was taken after the lock session ended');
            self::assertSame([['id' => 1]], $orm->getAdapter()->execute("SELECT id FROM {$table}")->fetchAll());
        } finally {
            $lock->release();
            $orm->getAdapter()->execute("DROP TABLE IF EXISTS {$table}");
            $orm->shutdown();
        }
    }
}
