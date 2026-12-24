<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Preview;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Console\Command\PreviewDatabaseCommand;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Application\Service\Preview\PreviewBuildLock;
use Semitexa\Orm\Application\Service\Preview\PreviewDatabase;
use Semitexa\Orm\Application\Service\Sync\SchemaReset;
use Semitexa\Orm\Attribute\SelfManagedTable;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/** A preview's database is built from the schema and the seeds, never on a database it did not build (tk-preview-seed-only-database). */
final class PreviewDatabaseCommandTest extends TestCase
{
    private string|false $appEnv;

    private string $file;

    /** @var \ArrayObject<int, string> the steps the build ran, in order */
    private \ArrayObject $ran;

    protected function setUp(): void
    {
        $this->appEnv = getenv('APP_ENV');
        $this->ran = new \ArrayObject();
        $this->file = sys_get_temp_dir() . '/semitexa-preview-' . bin2hex(random_bytes(4)) . '.sqlite';
    }

    protected function tearDown(): void
    {
        putenv($this->appEnv === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnv);
        @unlink($this->file);
        @unlink($this->file . '.preview-build.lock');
    }

    #[Test]
    public function it_runs_with_app_env_preview_alone_before_touching_a_connection(): void
    {
        foreach (['dev', 'prod', 'test', ''] as $env) {
            putenv('APP_ENV=' . $env);
            // No connection registry is injected: reaching one would throw.
            $tester = new CommandTester(new PreviewDatabaseCommand());

            self::assertSame(Command::FAILURE, $tester->execute([]), $env);
            self::assertStringContainsString('runs only with APP_ENV preview', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()), $env);
        }
    }

    #[Test]
    public function a_database_it_did_not_build_is_refused_and_left_as_it_was(): void
    {
        putenv('APP_ENV=preview');
        $this->orm()->getAdapter()->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY, client TEXT)');
        $this->orm()->getAdapter()->execute("INSERT INTO orders (client) VALUES ('a real client')");

        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('was not built by preview:database', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame([], $this->ran->getArrayCopy(), 'neither sync nor seed ran');
        self::assertSame(['orders'], $this->tables(), 'nothing was dropped');
    }

    #[Test]
    public function an_empty_database_is_synced_seeded_and_marked_then_rebuilt_on_the_next_run(): void
    {
        putenv('APP_ENV=preview');

        self::assertSame(Command::SUCCESS, $this->tester()->execute([]));
        self::assertSame(['orm:sync', 'orm:seed'], $this->ran->getArrayCopy());
        self::assertSame([PreviewDatabase::MARKER_TABLE, PreviewDatabase::BUILD_TABLE], $this->tables());

        // Its own database again: left over rows go, and it is built afresh.
        $this->orm()->getAdapter()->execute('CREATE TABLE drafts (id INTEGER PRIMARY KEY)');
        $this->ran->exchangeArray([]);
        self::assertSame(Command::SUCCESS, $this->tester()->execute([]));
        self::assertSame(['orm:sync', 'orm:seed'], $this->ran->getArrayCopy());
        self::assertSame([PreviewDatabase::MARKER_TABLE, PreviewDatabase::BUILD_TABLE], $this->tables(), 'the leftover table was dropped');
    }

    /** Review, orm#157: while one run builds, another touches nothing; once it is done, the next one builds. */
    #[Test]
    public function a_run_while_another_builds_refuses_and_touches_nothing(): void
    {
        putenv('APP_ENV=preview');
        self::assertSame(Command::SUCCESS, $this->tester()->execute([]));
        $this->orm()->getAdapter()->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        $this->ran->exchangeArray([]);
        $building = PreviewBuildLock::acquire(DialectResolver::forDriver('sqlite'), $this->file, static fn (): never => throw new \LogicException('SQLite needs no connection'));
        self::assertNotNull($building);

        try {
            $tester = $this->tester();
            self::assertSame(Command::FAILURE, $tester->execute([]));
            self::assertStringContainsString('Another preview:database run is building', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
            self::assertSame([], $this->ran->getArrayCopy(), 'neither sync nor seed ran');
            self::assertSame(['orders', PreviewDatabase::MARKER_TABLE, PreviewDatabase::BUILD_TABLE], $this->tables(), 'nothing was dropped, the mark stands');
        } finally {
            $building->release();
        }

        self::assertSame(Command::SUCCESS, $this->tester()->execute([]));
        self::assertSame(['orm:sync', 'orm:seed'], $this->ran->getArrayCopy());
        $after = PreviewBuildLock::acquire(DialectResolver::forDriver('sqlite'), $this->file, static fn (): never => throw new \LogicException('SQLite needs no connection'));
        self::assertNotNull($after, 'the run let its lock go');
        $after->release();
    }

    /** Review, orm#157: with no path set, the database's name is the file the adapter opens. */
    #[Test]
    public function a_sqlite_database_with_no_path_is_named_by_the_file_it_opens(): void
    {
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite'));

        self::assertSame(\Semitexa\Core\Support\ProjectRoot::get() . '/var/database/semitexa.sqlite', $orm->getDatabaseName());
        // A path the adapter takes as given is named as given, '0' included (review, orm#157).
        self::assertSame('0', (new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqlitePath: '0')))->getDatabaseName());
    }

    /** Review, orm#157: the driver's name counts in any case, so the name asked for is of the database that is open. */
    #[Test]
    public function a_driver_written_in_capitals_names_the_same_database(): void
    {
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'SQLite', sqlitePath: $this->file));

        self::assertSame('sqlite', $orm->getDriver());
        self::assertSame($this->file, $orm->getDatabaseName());
        self::assertSame(':memory:', (new OrmManager(config: new ConnectionConfig(driver: 'SQLITE', sqliteMemory: true)))->getDatabaseName());
        self::assertSame('shop', (new OrmManager(config: new ConnectionConfig(driver: 'MySQL', database: 'shop')))->getDatabaseName());
    }

    /** Review, orm#157: a symlink to the database is the same database, so the same lock. */
    #[Test]
    public function a_symlink_to_the_database_takes_the_same_lock(): void
    {
        touch($this->file);
        $alias = $this->file . '.alias';
        symlink($this->file, $alias);
        $none = static fn (): never => throw new \LogicException('SQLite needs no connection');
        $building = PreviewBuildLock::acquire(DialectResolver::forDriver('sqlite'), $this->file, $none);
        self::assertNotNull($building);
        try {
            self::assertNull(PreviewBuildLock::acquire(DialectResolver::forDriver('sqlite'), $alias, $none));
        } finally {
            $building->release();
            @unlink($alias);
        }
    }

    /** tk-preview-build-recoverable-after-interruption: a failed build is never served, and the next run rebuilds it. */
    #[Test]
    public function a_build_that_fails_half_way_is_not_served_and_the_next_run_rebuilds_it(): void
    {
        putenv('APP_ENV=preview');

        self::assertSame(Command::FAILURE, $this->tester(seedFails: true)->execute([]));
        self::assertSame(['orm:sync', 'orm:seed'], $this->ran->getArrayCopy());
        // The stub steps create no table: what is left is what the build made, marked building.
        $this->orm()->getAdapter()->execute('CREATE TABLE half_built (id INTEGER PRIMARY KEY)');
        self::assertSame(['half_built', PreviewDatabase::BUILD_TABLE], $this->tables(), 'held by the build, the mark dropped');
        self::assertFalse(PreviewDatabase::isMarked($this->orm()->getAdapter(), $this->tables()), 'not served');

        $this->ran->exchangeArray([]);
        self::assertSame(Command::SUCCESS, $this->tester()->execute([]), 'the next run rebuilds it');
        self::assertSame(['orm:sync', 'orm:seed'], $this->ran->getArrayCopy());
        self::assertSame([PreviewDatabase::MARKER_TABLE, PreviewDatabase::BUILD_TABLE], $this->tables());
        self::assertTrue(PreviewDatabase::isMarked($this->orm()->getAdapter(), $this->tables()));
    }

    /**
     * tk-preview-build-recoverable-after-interruption: a build stopped right after it began (the
     * mark turned to building, part of the tables dropped) is never served, and is rebuilt.
     */
    #[Test]
    public function a_build_interrupted_right_after_it_began_is_rebuilt_and_never_served(): void
    {
        putenv('APP_ENV=preview');
        self::assertSame(Command::SUCCESS, $this->tester()->execute([]));
        $adapter = $this->orm()->getAdapter();
        $adapter->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        $adapter->execute('CREATE TABLE products (id INTEGER PRIMARY KEY)');

        // What the next build did before it stopped: the mark turned, one table of two dropped.
        PreviewDatabase::startBuilding($adapter);
        $adapter->execute('DROP TABLE orders');
        self::assertSame(['products', PreviewDatabase::BUILD_TABLE], $this->tables());
        self::assertFalse(PreviewDatabase::isMarked($adapter, $this->tables()), 'never served');

        $this->ran->exchangeArray([]);
        self::assertSame(Command::SUCCESS, $this->tester()->execute([]));
        self::assertSame([PreviewDatabase::MARKER_TABLE, PreviewDatabase::BUILD_TABLE], $this->tables(), 'the leftover table was dropped');
        self::assertTrue(PreviewDatabase::isMarked($adapter, $this->tables()));
    }

    /** A mark written before the building state (a time in its row) is a built one. */
    #[Test]
    public function a_mark_from_before_the_building_state_is_served_and_rebuilt(): void
    {
        putenv('APP_ENV=preview');
        $adapter = $this->orm()->getAdapter();
        $adapter->execute('CREATE TABLE ' . PreviewDatabase::MARKER_TABLE . ' (built_at VARCHAR(32) NOT NULL)');
        $adapter->execute('INSERT INTO ' . PreviewDatabase::MARKER_TABLE . " (built_at) VALUES ('2026-12-17T10:00:00+00:00')");
        $adapter->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');

        self::assertTrue(PreviewDatabase::isMarked($adapter, $this->tables()));
        self::assertSame(Command::SUCCESS, $this->tester()->execute([]));
        self::assertSame([PreviewDatabase::MARKER_TABLE, PreviewDatabase::BUILD_TABLE], $this->tables());
    }

    /** Review, orm#157: a build table with no owner's row, from a schema copy say, is no build. */
    #[Test]
    public function a_build_table_without_its_row_is_refused(): void
    {
        putenv('APP_ENV=preview');
        $this->orm()->getAdapter()->execute('CREATE TABLE ' . PreviewDatabase::BUILD_TABLE . ' (owner VARCHAR(32) NOT NULL)');
        $this->orm()->getAdapter()->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');

        self::assertSame(Command::FAILURE, $this->tester()->execute([]));
        self::assertSame([], $this->ran->getArrayCopy());
        self::assertSame(['orders', PreviewDatabase::BUILD_TABLE], $this->tables(), 'nothing was dropped');
    }

    /** Review, orm#155: a mark whose row never landed is no mark. */
    #[Test]
    public function a_mark_table_without_its_row_is_refused(): void
    {
        putenv('APP_ENV=preview');
        $this->orm()->getAdapter()->execute('CREATE TABLE ' . PreviewDatabase::MARKER_TABLE . ' (built_at VARCHAR(32) NOT NULL)');
        $this->orm()->getAdapter()->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');

        self::assertSame(Command::FAILURE, $this->tester()->execute([]));
        self::assertSame([], $this->ran->getArrayCopy());
        self::assertSame(['orders', PreviewDatabase::MARKER_TABLE], $this->tables());
    }

    /**
     * Review, orm#156/#157: a build takes the database before anything is dropped, and touches
     * nothing else; the mark is gone, so a worker from before the build table serves nothing either.
     */
    #[Test]
    public function starting_a_build_holds_the_database_and_touches_nothing_else(): void
    {
        $adapter = $this->orm()->getAdapter();
        PreviewDatabase::mark($adapter, PreviewDatabase::startBuilding($adapter), new \DateTimeImmutable());
        $adapter->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        self::assertTrue(PreviewDatabase::isMarked($adapter, $this->tables()));

        PreviewDatabase::startBuilding($adapter);
        PreviewDatabase::startBuilding($adapter);

        self::assertSame(['orders', PreviewDatabase::BUILD_TABLE], $this->tables(), 'the mark is gone: a worker reading only it serves nothing');
        self::assertSame(1, count($adapter->execute('SELECT owner FROM ' . PreviewDatabase::BUILD_TABLE)->fetchAll()), 'one row, moved by each start');
        self::assertFalse(PreviewDatabase::isMarked($adapter, $this->tables()));
        self::assertTrue(PreviewDatabase::mayBuildOn($adapter, $this->tables()));
    }

    /** Review, orm#157: the tables orm owns are left alone by every comparison, whatever discovery lists. */
    #[Test]
    public function the_preview_tables_are_ignored_even_when_discovery_lists_nothing(): void
    {
        $nothing = new class () extends \Semitexa\Core\Discovery\ClassDiscovery {
            public function findClassesWithAttribute(string $attributeClass): array
            {
                return [];
            }
        };

        $ignored = \Semitexa\Orm\Application\Service\Schema\IgnoredTables::resolve($nothing);

        self::assertEqualsCanonicalizing(PreviewDatabase::TABLES, array_values(array_intersect($ignored, PreviewDatabase::TABLES)));
    }

    /** Review, orm#157: a build another run took over never publishes; the run holding it does. */
    #[Test]
    public function only_the_build_holding_the_database_marks_it(): void
    {
        $adapter = $this->orm()->getAdapter();
        $first = PreviewDatabase::startBuilding($adapter);
        $second = PreviewDatabase::startBuilding($adapter);

        try {
            PreviewDatabase::mark($adapter, $first, new \DateTimeImmutable());
            self::fail('the build that was taken over marked the database');
        } catch (\RuntimeException $e) {
            self::assertSame('another preview:database run took this database over; that run marks it when it is done', $e->getMessage());
        }
        self::assertFalse(PreviewDatabase::isMarked($adapter, $this->tables()), 'not served while the second build runs');
        // Nor by a worker that reads the mark alone: the refused mark left none (review, orm#157).
        // verify:accept-test-change no row is the claim: a refused mark leaves the marker table empty
        self::assertSame([], $adapter->execute('SELECT built_at FROM ' . PreviewDatabase::MARKER_TABLE)->fetchAll());

        PreviewDatabase::mark($adapter, $second, new \DateTimeImmutable());
        self::assertTrue(PreviewDatabase::isMarked($adapter, $this->tables()));
    }

    /** Review, orm#155: an in-memory database is a new one per connection; checked is not built. */
    #[Test]
    public function an_in_memory_database_is_refused(): void
    {
        putenv('APP_ENV=preview');
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));

        $tester = $this->tester();
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('in-memory SQLite', $tester->getDisplay());
        self::assertSame([], $this->ran->getArrayCopy());
    }

    /** Review, orm#155: sync leaves the mark alone, as it does every self-managed table. */
    #[Test]
    public function the_mark_is_a_self_managed_table(): void
    {
        $declared = array_map(
            static fn (\ReflectionAttribute $attribute): string => $attribute->newInstance()->table,
            (new \ReflectionClass(PreviewDatabase::class))->getAttributes(SelfManagedTable::class),
        );

        self::assertSame([PreviewDatabase::MARKER_TABLE, PreviewDatabase::BUILD_TABLE], $declared);
    }

    private function tester(bool $seedFails = false): CommandTester
    {
        $registry = new ConnectionRegistry();
        $registry->register('default', $this->orm());
        $command = new PreviewDatabaseCommand();
        (new \ReflectionProperty(PreviewDatabaseCommand::class, 'connections'))->setValue($command, $registry);

        $application = new Application();
        $application->setAutoExit(false);
        $application->add($command);
        foreach (['orm:sync' => false, 'orm:seed' => $seedFails] as $name => $fails) {
            $application->add($this->step($name, $fails));
        }

        return new CommandTester($command);
    }

    private function step(string $name, bool $fails): Command
    {
        return new class ($name, $fails, $this->ran) extends Command {
            /** @param \ArrayObject<int, string> $ran */
            public function __construct(string $name, private readonly bool $fails, private readonly \ArrayObject $ran)
            {
                parent::__construct($name);
                $this->addOption('connection', null, InputOption::VALUE_REQUIRED);
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                $this->ran->append((string) $this->getName());

                return $this->fails ? Command::FAILURE : Command::SUCCESS;
            }
        };
    }

    private ?OrmManager $orm = null;

    /**
     * Review, orm#157: the build lock opens on the server and database of the manager the build
     * runs on, not on the environment's: a sibling carries that manager's own configuration.
     */
    #[Test]
    public function the_lock_manager_is_configured_like_the_build_manager(): void
    {
        $registered = new OrmManager(config: new ConnectionConfig(driver: 'mysql', host: 'preview-db.internal', database: 'preview_of_pr_42'));

        $sibling = $registered->sibling('preview-build-lock');

        self::assertNotSame($registered, $sibling);
        self::assertSame('preview_of_pr_42', $sibling->getDatabaseName());
        self::assertSame('mysql', $sibling->getDriver());
        self::assertSame($registered->getClassDiscovery(), $sibling->getClassDiscovery());
        $config = new \ReflectionProperty(OrmManager::class, 'config');
        self::assertSame($config->getValue($registered), $config->getValue($sibling), 'the same host, port, user and database');
    }

    private function orm(): OrmManager
    {
        return $this->orm ??= new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqlitePath: $this->file));
    }

    /** @return list<string> */
    private function tables(): array
    {
        return (new SchemaReset($this->orm()->getAdapter(), 'sqlite', $this->orm()->getDatabaseName()))->tables();
    }
}
