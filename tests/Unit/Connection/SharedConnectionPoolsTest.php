<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Connection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\ConnectionPool;
use Semitexa\Orm\Adapter\SharedConnectionPools;
use Semitexa\Orm\Adapter\SingleConnectionPool;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Support\RunsAsAWorker;
use Swoole\Runtime;

/**
 * A store built outside the container makes a manager of its own, and every manager made a pool of its own: a worker held
 * several times DB_POOL_SIZE connections. Nothing here connects: a pool opens its first connection when it is asked for one.
 */
final class SharedConnectionPoolsTest extends TestCase
{
    use RunsAsAWorker;

    /** @var array<mixed> what the tests before left in this process */
    private array $known = [];

    protected function setUp(): void
    {
        $this->known = self::pools();
        self::registry()->setValue(null, []);
    }

    protected function tearDown(): void
    {
        self::registry()->setValue(null, $this->known);
    }

    #[Test]
    public function managers_that_connect_alike_have_one_pool(): void
    {
        $this->inAWorker(function (): void {
            $first = $this->manager();

            self::assertInstanceOf(ConnectionPool::class, $first->getPool());
            self::assertSame($first->getPool(), $this->manager()->getPool());
            self::assertSame(2, $first->getPool()->getSize());
        });
    }

    #[Test]
    public function the_containers_manager_and_one_made_without_a_config_have_one_pool(): void
    {
        $driver = getenv('DB_DRIVER');
        putenv('DB_DRIVER=mysql');
        try {
            $this->inAWorker(static function (): void {
                $ofTheContainer = new OrmManager(config: ConnectionConfig::fromEnvironment());

                self::assertSame($ofTheContainer->getPool(), (new OrmManager())->getPool());
            });
        } finally {
            putenv($driver === false ? 'DB_DRIVER' : 'DB_DRIVER=' . $driver);
        }
    }

    /** @return iterable<string, array{string, array<string, string|int|float>}> */
    public static function anotherConnection(): iterable
    {
        yield 'a name of its own' => ['reports', []];
        yield 'server' => ['default', ['host' => 'other.invalid']];
        yield 'port' => ['default', ['port' => '3307']];
        yield 'database' => ['default', ['database' => 'archive']];
        yield 'charset' => ['default', ['charset' => 'latin1']];
        yield 'user' => ['default', ['username' => 'reader']];
        yield 'password' => ['default', ['password' => 'another-made-up-one']];
        yield 'size' => ['default', ['poolSize' => 3]];
        yield 'time to connect' => ['default', ['connectTimeout' => 1.0]];
        yield 'time for a query' => ['default', ['queryTimeout' => 1.0]];
        yield 'pause after a failure' => ['default', ['connectFailureCooldown' => 9.0]];
    }

    /** @param array<string, string|int|float> $config */
    #[Test]
    #[DataProvider('anotherConnection')]
    public function a_manager_that_connects_otherwise_has_a_pool_of_its_own(string $name, array $config): void
    {
        $this->inAWorker(function () use ($name, $config): void {
            $first = $this->manager();

            self::assertNotSame($first->getPool(), $this->manager($name, $config)->getPool());
        });
    }

    #[Test]
    public function the_last_manager_that_shuts_down_closes_the_pool(): void
    {
        $this->inAWorker(function (): void {
            [$first, $second] = [$this->manager(), $this->manager()];
            $pool = $first->getPool();
            $second->getPool();
            self::assertInstanceOf(ConnectionPool::class, $pool);

            $first->shutdown();
            $pool->fill(0); // a closed pool refuses even that
            self::assertSame($pool, $second->getPool());

            $second->shutdown();
            $next = $this->manager()->getPool();
            self::assertNotSame($pool, $next);
            self::assertNotSame($pool, $first->getPool());
            $this->expectExceptionMessage('Connection pool is closed.');
            $pool->fill(0);
        });
    }

    #[Test]
    public function a_manager_that_is_gone_keeps_no_pool_open(): void
    {
        $this->inAWorker(function (): void {
            $first = $this->manager();
            $pool = $first->getPool();
            self::assertSame($pool, $this->manager()->getPool());
            self::assertInstanceOf(ConnectionPool::class, $pool);

            $first->shutdown();
            $this->expectExceptionMessage('Connection pool is closed.');
            $pool->fill(0);
        });
    }

    #[Test]
    public function a_pool_goes_with_its_last_manager(): void
    {
        $this->inAWorker(function (): void {
            $pool = \WeakReference::create($this->manager()->getPool());

            self::assertNull($pool->get());
            self::assertInstanceOf(ConnectionPool::class, $this->manager()->getPool(), 'and the next one gets another');
        });
    }

    /** A worker lives long, and a config of its own is made for a job or a preview. */
    #[Test]
    public function nothing_is_kept_of_pools_that_are_gone(): void
    {
        $this->inAWorker(function (): void {
            foreach (['spring', 'summer', 'autumn'] as $database) {
                $this->manager('default', ['database' => $database])->getPool();
            }
            $kept = $this->manager('default', ['database' => 'winter']);
            $kept->getPool();

            self::assertCount(1, self::pools()); // verify:accept-test-change every test begins with an empty registry now, so all of it is counted
        });
    }

    /** What a test run as a worker leaves behind: twice, since the first restoring is what the second one finds. */
    #[Test]
    public function a_test_run_as_a_worker_leaves_no_hooks(): void
    {
        $option = self::hookOption();
        self::unhook(null);
        try {
            foreach (['first', 'second'] as $time) {
                $this->inAWorker(static fn () => self::assertNotSame(0, Runtime::getHookFlags()));

                self::assertSame(0, Runtime::getHookFlags(), $time);
                self::assertSame(0, proc_close(proc_open(['true'], [], $pipes) ?: self::fail('nothing started')), $time);
            }
        } finally {
            self::unhook($option);
        }
    }

    /** There a connection is one session of one manager: shared, a transaction of one would take in what another writes. */
    #[Test]
    public function outside_a_worker_every_manager_has_its_own_connection(): void
    {
        $option = self::hookOption();
        self::unhook(null);
        try {
            [$first, $second] = [$this->manager(), $this->manager()];

            $pool = $first->getPool();
            self::assertInstanceOf(SingleConnectionPool::class, $pool);
            self::assertNotSame($pool, $second->getPool());

            $connection = new \ReflectionProperty(SingleConnectionPool::class, 'connection');
            $connection->setValue($pool, new \PDO('sqlite::memory:'));
            $first->shutdown();
            self::assertNull($connection->getValue($pool), 'closed: nobody else uses it');
        } finally {
            self::unhook($option);
        }
    }

    /** Read from the closure that connects: a server that is reached says nothing of its address, nor of the time it had. */
    #[Test]
    public function a_connection_is_made_as_the_config_says(): void
    {
        $pool = $this->manager('default', ['port' => '3307', 'cliHost' => 'host.invalid', 'cliPort' => '3308', 'connectTimeout' => 3.0, 'queryTimeout' => 7.0])->getPool();
        $guarded = (new \ReflectionProperty($pool, 'factory'))->getValue($pool);
        self::assertInstanceOf(\Closure::class, $guarded);
        $connects = (new \ReflectionFunction($guarded))->getStaticVariables()['factory'] ?? null;
        self::assertInstanceOf(\Closure::class, $connects);
        $with = (new \ReflectionFunction($connects))->getStaticVariables();

        // On the host the console reaches the server under another address.
        $address = is_file('/.dockerenv') ? 'host=server.invalid;port=3307' : 'host=host.invalid;port=3308';
        self::assertSame("mysql:{$address};dbname=shop;charset=utf8mb4", $with['dsn'] ?? null);
        self::assertIsArray($with['options'] ?? null);
        self::assertSame(3, $with['options'][\PDO::ATTR_TIMEOUT] ?? null);
    }

    private static function registry(): \ReflectionProperty
    {
        return new \ReflectionProperty(SharedConnectionPools::class, 'pools');
    }

    /** @return array<mixed> */
    private static function pools(): array
    {
        return (array) self::registry()->getValue();
    }

    /** @param array<string, string|int|float> $config */
    private function manager(string $name = 'default', array $config = []): OrmManager
    {
        return new OrmManager(
            config: new ConnectionConfig(...$config + ['host' => 'server.invalid', 'database' => 'shop', 'username' => 'shop', 'password' => 'a-made-up-one', 'poolSize' => 2]),
            connectionName: $name,
        );
    }
}
