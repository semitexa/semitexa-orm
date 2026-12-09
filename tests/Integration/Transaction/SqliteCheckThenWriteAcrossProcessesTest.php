<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Transaction;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * REGRESSION (tk-orm-sqlite-transactions-begin-deferred). Two workers, two
 * connections to one SQLite file, each reading a counter and writing it back
 * plus one inside runWithRetry(). The outer transaction opened with PDO's
 * deferred BEGIN: the read took a snapshot, and once the other worker had
 * written, the first write failed at once with SQLITE_BUSY. SQLite does not
 * wait then, so busy_timeout never applied, and BUSY was no typed exception,
 * so nothing replayed it. Measured: of 2 × 200 increments, one worker lost all
 * 200. Now BEGIN IMMEDIATE takes the write lock first (busy_timeout waits for
 * it) and BUSY replays: every increment lands.
 *
 * Processes, not coroutines: a coroutine waiting on busy_timeout blocks its
 * worker, so two connections in one process could not show the race.
 */
final class SqliteCheckThenWriteAcrossProcessesTest extends TestCase
{
    private const INCREMENTS = 100;

    private int $savedHookFlags = 0;

    /** Co\run()'s hook_flags option as found: null when none was ever set. */
    private ?int $savedHookOption = null;

    // An earlier test in the suite leaves Swoole's runtime hooks on, and a
    // hooked proc_open() outside a coroutine is a fatal error ("API must be
    // called in the coroutine") that ends the whole run. Off for this test,
    // and both settings restored after: the runtime flags, and Co\run()'s
    // option, which enableCoroutine() overwrites (an explicit 0 stays 0).
    protected function setUp(): void
    {
        if (class_exists(\Swoole\Runtime::class)) {
            $this->savedHookFlags = \Swoole\Runtime::getHookFlags();
            $option = \Swoole\Coroutine::getOptions()['hook_flags'] ?? null;
            $this->savedHookOption = is_int($option) ? $option : null;
            \Swoole\Runtime::enableCoroutine(0);
        }
    }

    protected function tearDown(): void
    {
        if (class_exists(\Swoole\Runtime::class)) {
            \Swoole\Runtime::enableCoroutine($this->savedHookFlags);
            // No option set before means Co\run()'s default, which is HOOK_ALL.
            \Swoole\Coroutine::set(['hook_flags' => $this->savedHookOption ?? SWOOLE_HOOK_ALL]);
        }
    }

    #[Test]
    public function two_workers_doing_check_then_write_lose_no_increment(): void
    {
        $dir = sys_get_temp_dir() . '/semitexa-sqlite-tx-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $file = $dir . '/counter.db';
        try {
            $pdo = new \PDO('sqlite:' . $file);
            $pdo->exec('PRAGMA journal_mode=WAL');
            $pdo->exec('CREATE TABLE c (id INTEGER PRIMARY KEY, n INTEGER NOT NULL)');
            $pdo->exec('INSERT INTO c (id, n) VALUES (1, 0)');
            $pdo = null;

            $script = $dir . '/worker.php';
            file_put_contents($script, self::worker());

            $workers = [];
            foreach ([1, 2] as $i) {
                $pipes = [];
                $process = proc_open([PHP_BINARY, $script, self::autoloader(), $file, (string) self::INCREMENTS], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                $workers[] = [$process, $pipes];
            }
            $reports = [];
            foreach ($workers as [$process, $pipes]) {
                $out = (string) stream_get_contents($pipes[1]);
                $err = (string) stream_get_contents($pipes[2]);
                $exit = proc_close($process);
                self::assertSame(0, $exit, $out . $err);
                $reports[] = $out;
            }

            self::assertSame(['failed=0', 'failed=0'], array_map('trim', $reports), 'no increment failed in either worker');
            $read = (new \PDO('sqlite:' . $file))->query('SELECT n FROM c WHERE id = 1');
            self::assertInstanceOf(\PDOStatement::class, $read);
            $total = (int) $read->fetchColumn();
            self::assertSame(2 * self::INCREMENTS, $total, 'every read-then-write landed');
        } finally {
            foreach (glob($dir . '/*') ?: [] as $path) {
                @unlink($path);
            }
            @rmdir($dir);
        }
    }

    private static function autoloader(): string
    {
        $vendor = dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2);

        return $vendor . '/autoload.php';
    }

    private static function worker(): string
    {
        return <<<'PHP'
        <?php
        [, $autoload, $file, $n] = $argv;
        require $autoload;
        $adapter = new Semitexa\Orm\Adapter\SqliteAdapter('sqlite:' . $file);
        $transactions = new Semitexa\Orm\Application\Service\Transaction\TransactionManager(new Semitexa\Orm\Adapter\NullConnectionPool(), $adapter);
        $failed = 0;
        for ($i = 0; $i < (int) $n; $i++) {
            try {
                $transactions->runWithRetry(static function ($tx): void {
                    $value = (int) $tx->query('SELECT n FROM c WHERE id = 1')->fetchColumn();
                    usleep(1000);
                    $tx->execute('UPDATE c SET n = :n WHERE id = 1', ['n' => $value + 1]);
                }, 20);
            } catch (Throwable $e) {
                $failed++;
                fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
            }
        }
        echo 'failed=', $failed, "\n";
        PHP;
    }
}
