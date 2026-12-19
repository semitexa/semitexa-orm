<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Preview;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Application\Console\Command\PreviewDatabaseCommand;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Orm\Application\Service\Preview\PreviewDatabase;
use Semitexa\Orm\Application\Service\Sync\SchemaSyncLock;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Fixture\Query\BookedNightResourceModel;
use Semitexa\Orm\Tests\Support\RequiresDatabase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Review, orm#157: on MySQL, preview:database syncs, seeds and marks on the session that holds
 * its build lock, in a database of its own (the test makes one and drops it).
 */
final class PreviewDatabaseCommandMysqlTest extends TestCase
{
    use RequiresDatabase;

    private OrmManager $server;
    private ?OrmManager $preview = null;
    private string $database = '';
    private string|false $appEnv = false;

    private ?\Closure $pause = null;
    private string $seed = '';

    protected function setUp(): void
    {
        // The fixture's static state, as this test found it, is put back after it.
        $this->pause = PreviewTakeoverPause::$whileSeeding;
        $this->seed = PreviewTakeoverPause::$seed;
        $this->server = self::mysqlOrm('the build writes through a MySQL lock session');
        $this->database = 'preview_build_' . bin2hex(random_bytes(4));
        $this->server->getAdapter()->execute("CREATE DATABASE `{$this->database}`");
        $this->appEnv = getenv('APP_ENV');
    }

    protected function tearDown(): void
    {
        PreviewTakeoverPause::$whileSeeding = $this->pause;
        PreviewTakeoverPause::$seed = $this->seed;
        putenv($this->appEnv === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnv);
        $this->preview?->shutdown();
        if ($this->database !== '') {
            $this->server->getAdapter()->execute("DROP DATABASE IF EXISTS `{$this->database}`");
        }
        $this->server->shutdown();
    }

    #[Test]
    public function it_builds_and_marks_its_own_database_through_the_lock_session(): void
    {
        $this->preview = $this->manager(BookedNightResourceModel::class);
        $tester = self::tester($this->preview);

        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());

        $tables = array_values(array_filter(array_map(static fn (array $row): mixed => array_values($row)[0] ?? null, $this->server->getAdapter()->execute("SHOW TABLES FROM `{$this->database}`")->fetchAll()), is_string(...)));
        sort($tables);
        self::assertSame(['orm_test_booked_nights', PreviewDatabase::MARKER_TABLE, PreviewDatabase::BUILD_TABLE], $tables);
        self::assertTrue(PreviewDatabase::isMarked($this->preview->getAdapter(), $tables));
    }

    /**
     * Review, orm#157: build A is paused in its seeds, its lock session is ended from outside,
     * and build B takes the database, rebuilds it and publishes. When A resumes, its next write
     * fails: B's rows and B's mark are all the database holds.
     */
    #[Test]
    public function a_build_resumed_after_another_took_over_writes_nothing_more(): void
    {
        $this->preview = $this->manager(PreviewTakeoverSeedModel::class);
        $lockName = 'semitexa_preview_build_' . substr(hash('sha256', $this->database), 0, 32);
        $taken = null;
        PreviewTakeoverPause::$whileSeeding = function () use ($lockName, &$taken): void {
            $holder = $this->server->getAdapter()->execute('SELECT IS_USED_LOCK(:n) AS id', ['n' => $lockName])->fetchOne();
            self::assertIsArray($holder);
            self::assertIsNumeric($holder['id'] ?? null, 'build A holds the lock while it seeds');
            $this->server->getAdapter()->execute('KILL ' . (int) $holder['id']);

            PreviewTakeoverPause::$seed = 'from-b';
            $b = $this->manager(PreviewTakeoverSeedModel::class);
            $taken = self::tester($b)->execute([]);
            $b->shutdown();
            PreviewTakeoverPause::$seed = 'from-a';
        };
        PreviewTakeoverPause::$seed = 'from-a';
        $tester = self::tester($this->preview);

        $resumed = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $taken, 'build B took the database over and published it. A: ' . $tester->getDisplay());
        self::assertSame(Command::FAILURE, $resumed, $tester->getDisplay());
        $reader = $this->manager(PreviewTakeoverSeedModel::class);
        try {
            self::assertSame([['id' => 'from-b']], $reader->getAdapter()->execute('SELECT id FROM preview_takeover_rows')->fetchAll(), 'build A wrote nothing after the takeover');
            self::assertTrue(PreviewDatabase::isMarked($reader->getAdapter(), [PreviewDatabase::MARKER_TABLE, PreviewDatabase::BUILD_TABLE, 'preview_takeover_rows']), 'B\'s mark stands');
        } finally {
            $reader->shutdown();
        }
    }

    /**
     * Review, orm#157: the build needs one session on the database, the one that holds its lock;
     * a deployment allowed a single connection can still build.
     */
    #[Test]
    public function the_build_holds_one_session_on_its_database(): void
    {
        $this->preview = $this->manager(PreviewTakeoverSeedModel::class);
        $sessions = null;
        PreviewTakeoverPause::$whileSeeding = function () use (&$sessions): void {
            $sessions = $this->server->getAdapter()->execute('SELECT COUNT(*) AS n FROM information_schema.PROCESSLIST WHERE DB = :db', ['db' => $this->database])->fetchOne();
        };
        $tester = self::tester($this->preview);

        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());
        self::assertSame(['n' => 1], $sessions, 'the lock session alone');
    }

    /**
     * Review, orm#157: the build compares the schema under the schema lock, as orm:sync does. A sync
     * that holds the lock and creates a table meanwhile is seen, and its DDL is not run again.
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    public function a_sync_that_ran_while_the_build_waited_for_the_schema_lock_is_seen(): void
    {
        $this->preview = $this->manager(BookedNightResourceModel::class);
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        $child = pcntl_fork();
        if ($child === -1) {
            self::fail('could not fork the other sync');
        }
        if ($child === 0) {
            // Another orm:sync: holds the schema lock, then creates the table once the build reset.
            $sync = $this->manager(BookedNightResourceModel::class);
            $session = $sync->getPool()->pop();
            $session->query("SELECT GET_LOCK('" . SchemaSyncLock::lockName($this->database) . "', 10)");
            fwrite($pair[1], 'locked');
            // Until the build has reset and waits for this lock: its session is then in GET_LOCK.
            $waiting = $session->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE 'SELECT GET_LOCK%'");
            for ($tries = 0; $tries < 300; $tries++) {
                $waiting->execute();
                if ((string) $waiting->fetchColumn() !== '0') {
                    break;
                }
                usleep(50_000);
            }
            $engine = $sync->getSyncEngine();
            $engine->execute($engine->buildPlan($sync->getSchemaComparator()->compare($sync->getSchemaCollector()->collect())));
            $session->query("SELECT RELEASE_LOCK('" . SchemaSyncLock::lockName($this->database) . "')");
            posix_kill(posix_getpid(), \SIGKILL); // no shutdown: the parent's connections are not this process's to close
        }
        self::assertSame('locked', fread($pair[0], 6));
        $tester = self::tester($this->preview);

        $result = $tester->execute([]);
        pcntl_waitpid($child, $status);

        self::assertSame(Command::SUCCESS, $result, $tester->getDisplay());
        self::assertStringContainsString('built from the schema (0 operation(s))', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
    }

    /** A manager for the test's own database, finding only $model. */
    private function manager(string $model): OrmManager
    {
        putenv('APP_ENV=preview');
        $env = ConnectionConfig::fromEnvironment('default');
        $discovery = new class ($model) extends ClassDiscovery {
            public function __construct(private readonly string $model)
            {
            }

            public function findClassesWithAttribute(string $attributeClass): array
            {
                return $attributeClass === FromTable::class ? [$this->model] : [];
            }
        };

        return new OrmManager($discovery, new ConnectionConfig(
            driver: 'mysql', host: $env->host, port: $env->port, database: $this->database,
            username: $env->username, password: $env->password, cliHost: $env->cliHost, cliPort: $env->cliPort,
        ));
    }

    private static function tester(OrmManager $orm): CommandTester
    {
        $registry = new ConnectionRegistry();
        $registry->register('default', $orm);
        $command = new PreviewDatabaseCommand();
        (new \ReflectionProperty(PreviewDatabaseCommand::class, 'connections'))->setValue($command, $registry);
        $application = new Application();
        $application->setAutoExit(false);
        $application->add($command);

        return new CommandTester($command);
    }
}

/** A seeded table whose defaults() can pause the build that asks for them. */
#[FromTable(name: 'preview_takeover_rows')]
final readonly class PreviewTakeoverSeedModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 16)]
        public string $id,
    ) {
    }

    /** @return list<self> */
    public static function defaults(): array
    {
        $pause = PreviewTakeoverPause::$whileSeeding;
        PreviewTakeoverPause::$whileSeeding = null;
        if ($pause !== null) {
            $pause();
        }

        return [new self(PreviewTakeoverPause::$seed)];
    }
}

/** What the seeded table's defaults() do and hand back: the model's own properties are its columns. */
final class PreviewTakeoverPause
{
    public static ?\Closure $whileSeeding = null;
    public static string $seed = 'from-a';
}
