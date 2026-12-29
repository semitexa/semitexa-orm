<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Adapter\SqliteType;
use Semitexa\Orm\Application\Console\Command\OrmDiffCommand;
use Semitexa\Orm\Application\Console\Command\OrmStatusCommand;
use Semitexa\Orm\Application\Console\Command\OrmSyncCommand;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Application\Service\Transaction\SingleConnectionAdapter;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Contract\SchemaComparatorInterface;
use Semitexa\Orm\Domain\Enum\DdlOperationType;
use Semitexa\Orm\Domain\Enum\ForeignKeyAction;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Domain\Model\DbColumnState;
use Semitexa\Orm\Domain\Model\DbTableState;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Domain\Model\ExecutionPlan;
use Semitexa\Orm\Domain\Model\ForeignKeyDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;
use Semitexa\Orm\OrmManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[FromTable(name: 'kept_orders')]
final readonly class KeptOrders
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'note', type: MySqlType::Varchar, length: 32)]
        public string $note,
    ) {}
}

/** One release later: a column that may be empty, one with a default, one that has to be given. */
#[FromTable(name: 'kept_orders')]
#[Index(columns: ['phone'], name: 'idx_kept_orders_phone')]
final readonly class KeptOrdersOneReleaseLater
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'note', type: MySqlType::Varchar, length: 32)]
        public string $note,
        #[Column(name: 'phone', type: MySqlType::Varchar, length: 32, nullable: true)]
        public ?string $phone = null,
        #[Column(name: 'status', type: MySqlType::Varchar, length: 16, default: 'new')]
        public string $status = 'new',
    ) {}
}

#[FromTable(name: 'kept_orders')]
final readonly class KeptOrdersToACity
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'note', type: MySqlType::Varchar, length: 32)]
        public string $note,
        #[Column(name: 'city', type: MySqlType::Varchar, length: 32)]
        public string $city,
    ) {}
}

#[FromTable(name: 'kept_orders')]
final readonly class KeptOrdersCounted
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'note', type: MySqlType::Int)]
        public int $note,
    ) {}
}

/** Another default takes nothing away, and SQLite still cannot give it to a column that is there. */
#[FromTable(name: 'kept_orders')]
final readonly class KeptOrdersWithADefaultNote
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'phone', type: MySqlType::Varchar, length: 32, nullable: true)]
        public ?string $phone = null,
        #[Column(name: 'note', type: MySqlType::Varchar, length: 32, default: 'none')]
        public string $note = 'none',
    ) {}
}

#[FromTable(name: 'kept_items')]
final readonly class KeptItems
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'title', type: MySqlType::Varchar, length: 32)]
        public string $title,
    ) {}
}

/**
 * An app goes back to the version before a new column or table: its database has more than its code. MySQL marks such
 * a thing for a later drop. SQLite has no comments to mark it with, and the sync refused the whole return.
 */
final class SqliteKeepsWhatTheCodeDroppedTest extends TestCase
{
    private const LEFT = 'Not in the code any more, left in the database: ';
    private const COLUMN = self::LEFT . "column '%s' of 'kept_orders', with its data";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/semitexa-kept-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    /**
     * @param array<string, bool|string> $options
     * @param string $there what the sync has to do when the code has the columns again
     */
    #[Test]
    #[TestWith([[], 'Database is up to date. No changes needed.'])]
    #[TestWith([['--allow-destructive' => true], "Add index 'idx_kept_orders_phone' on 'kept_orders' [OK] Executed 1 operation(s)."])]
    public function a_column_the_code_no_longer_has_stays_with_its_data(array $options, string $there): void
    {
        $this->sync([KeptOrdersOneReleaseLater::class]);
        $this->database()->exec("INSERT INTO kept_orders (note, phone, status) VALUES ('first', '+380', 'paid')");

        $said = $this->sync([KeptOrders::class], $options);

        self::assertStringContainsString(sprintf(self::COLUMN, 'phone'), $said);
        self::assertStringContainsString(sprintf(self::COLUMN, 'status'), $said);
        $this->database()->exec("INSERT INTO kept_orders (note) VALUES ('second')");
        self::assertSame(
            [['first', '+380', 'paid'], ['second', null, 'new']],
            $this->rows('SELECT note, phone, status FROM kept_orders ORDER BY id'),
        );

        self::assertStringContainsString($there, $this->sync([KeptOrdersOneReleaseLater::class]));
        self::assertSame([['+380'], [null]], $this->rows('SELECT phone FROM kept_orders ORDER BY id'));
    }

    #[Test]
    public function a_table_the_code_no_longer_has_stays_with_its_data(): void
    {
        $this->sync([KeptOrders::class, KeptItems::class]);
        $this->database()->exec("INSERT INTO kept_items (title) VALUES ('lamp')");

        $said = $this->sync([KeptOrders::class], ['--allow-destructive' => true]);

        self::assertStringContainsString(self::LEFT . "table 'kept_items', with its data", $said);
        self::assertSame([['lamp']], $this->rows('SELECT title FROM kept_items'));
    }

    /**
     * Left as it was, such a column would let the sync pass and every insert after it fail. SQLite before 3.53 cannot
     * change that without the table recreated: there the return is refused, as before.
     */
    #[Test]
    public function a_column_that_has_to_be_given_may_be_empty_once_the_code_does_not_have_it(): void
    {
        $this->sync([KeptOrdersToACity::class]);
        $this->database()->exec("INSERT INTO kept_orders (note, city) VALUES ('first', 'Lviv')");

        $version = $this->database()->getAttribute(\PDO::ATTR_SERVER_VERSION);
        self::assertIsString($version);
        if (version_compare($version, '3.53.0', '<')) {
            self::assertStringContainsString("Let column 'city' in 'kept_orders' be empty", $this->refused([KeptOrders::class]));
            self::assertTrue($this->isRequired('city'));

            return;
        }

        self::assertStringContainsString(sprintf(self::COLUMN, 'city'), $this->sync([KeptOrders::class]));
        $this->database()->exec("INSERT INTO kept_orders (note) VALUES ('second')");
        self::assertSame([['Lviv'], [null]], $this->rows('SELECT city FROM kept_orders ORDER BY id'));

        // Back in the code it has to be given again, which a row without it does not let happen.
        self::assertStringContainsString("Alter column 'city' in 'kept_orders': nullable: NULL → NOT NULL: 1 row(s) have no value for 'city'. Give them one first. SQLSTATE[23000]", $this->refused([KeptOrdersToACity::class]));
        self::assertFalse($this->isRequired('city'));
        $this->database()->exec("UPDATE kept_orders SET city = 'Kyiv' WHERE id = 2");
        $this->sync([KeptOrdersToACity::class]);
        self::assertTrue($this->isRequired('city'));
    }

    /** Its table would have to be recreated without it. Rows it points at still cannot be deleted, so it is named. */
    #[Test]
    public function a_foreign_key_the_code_no_longer_has_is_named(): void
    {
        $diff = new SchemaDiff();
        $diff->addDropForeignKey('order_notes', 'fk_order_notes_order_id');

        $plan = (new SyncEngine(new SingleConnectionAdapter(new \PDO('sqlite::memory:'), '3.54.1')))->buildPlan($diff);

        self::assertSame("No changes needed.\n" . self::LEFT . "foreign key 'fk_order_notes_order_id' of 'order_notes', still in force", $plan->getSummary());
    }

    /** Neither of the two can be done there, so the sync does nothing and says why. */
    #[Test]
    public function a_foreign_key_that_would_be_another_one_stays_and_refuses_the_plan(): void
    {
        $diff = new SchemaDiff();
        $diff->addReplacedForeignKey('fk_order_notes_order_id', new ForeignKeyDefinition('order_notes', 'order_id', 'orders', 'id', ForeignKeyAction::Cascade, ForeignKeyAction::Restrict, 'fk_apart'), ['ON DELETE: RESTRICT → CASCADE'], ['orders', 'id']);
        // held back by itself, which must not take the refusal of the key along
        $diff->addAlterColumn('order_notes', new ColumnDefinition(name: 'order_id', type: SqliteType::Text, phpType: 'string'), ['type: INTEGER → TEXT']);

        $plan = (new SyncEngine(new SingleConnectionAdapter(new \PDO('sqlite::memory:'), '3.54.1')))->buildPlan($diff);

        self::assertSame(["Add FK constraint 'fk_order_notes_order_id' on 'order_notes'.order_id → 'orders'.id"], array_map(static fn (DdlOperation $refused): string => $refused->description, $plan->getRefusedOperations()));
        self::assertStringContainsString(self::LEFT . "foreign key 'fk_order_notes_order_id' of 'order_notes', still in force", $plan->getSummary());
        // verify:accept-test-change the whole line of the operation says more than that a word is not in it
        self::assertSame(
            ["Alter column 'order_id' in 'order_notes': type: INTEGER → TEXT"],
            array_values(array_map(static fn (DdlOperation $held): string => $held->description, array_filter($plan->getOperations(), static fn (DdlOperation $operation): bool => $operation->isDestructive))),
            'the column waits by itself, and says nothing of the key',
        );
    }

    /** Found out half way, it would leave what was done before to a caller who holds the transaction. */
    #[Test]
    public function what_sqlite_cannot_do_is_refused_before_anything_is_done(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        $pdo->beginTransaction();
        $plan = new ExecutionPlan();
        $plan->addOperation(new DdlOperation('ALTER TABLE orders ADD COLUMN note TEXT', DdlOperationType::AddColumn, 'orders', false, 'Add column'));
        $plan->addOperation(new DdlOperation('-- SQLITE_ALTER_COLUMN:orders:id', DdlOperationType::AlterColumn, 'orders', false, 'Alter column'));

        try {
            (new SyncEngine(new SingleConnectionAdapter($pdo, '3.54.1')))->execute($plan);
            $refused = '';
        } catch (\RuntimeException $e) {
            $refused = $e->getMessage();
        }

        self::assertSame('SQLite sync requires table recreation for unsupported operation: Alter column', $refused);
        $columns = $pdo->query("SELECT name FROM pragma_table_info('orders')");
        self::assertInstanceOf(\PDOStatement::class, $columns);
        self::assertSame(['id'], $columns->fetchAll(\PDO::FETCH_COLUMN));
        self::assertTrue($pdo->inTransaction(), 'the transaction is still the caller\'s');
    }

    /** Another type needs the table recreated: refused, and nothing else of the plan is done either. */
    #[Test]
    public function another_type_is_refused_and_changes_nothing(): void
    {
        $this->sync([KeptOrdersToACity::class]);

        $said = $this->refused([KeptOrdersCounted::class, KeptItems::class], ['--allow-destructive' => true]);

        self::assertStringContainsString("requires table recreation for unsupported operation: Alter column 'note' in 'kept_orders': type: varchar(32) → int", $said);
        self::assertTrue($this->isRequired('city'));
        self::assertSame([['kept_orders']], $this->rows("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"));
    }

    /** Whoever asks before a release hears what the release will hear: no, and why. */
    #[Test]
    public function a_dry_run_names_what_the_sync_will_refuse_and_does_not_end_well(): void
    {
        $this->sync([KeptOrders::class]);
        $change = "Alter column 'note' in 'kept_orders': default: none → 'none'";

        $said = $this->refused([KeptOrdersWithADefaultNote::class], ['--dry-run' => true]);
        self::assertStringContainsString('Safe operations: 1 Refused operations: 1 (', $said);
        self::assertMatchesRegularExpression('~Refused operations: -+ \\[\w+\\] ' . preg_quote($change, '~') . ' Safe operations: -+ \\[\w+\\] Add column \'phone\'~u', $said);
        self::assertStringContainsString('The sync would refuse this plan and change nothing', $said);
        self::assertSame(1, substr_count($said, $change), 'named once, and not as safe');

        self::assertStringContainsString("requires table recreation for unsupported operation: {$change}", $this->refused([KeptOrdersWithADefaultNote::class]));
        self::assertSame([['id'], ['note']], $this->rows("SELECT name FROM pragma_table_info('kept_orders')"));
    }

    /** Without the word for it such a change is left out, so the sync does the rest and the dry run says so. */
    #[Test]
    public function a_dry_run_refuses_a_destructive_change_only_when_it_is_asked_for(): void
    {
        $this->sync([KeptOrders::class]);
        $code = [KeptOrdersCounted::class, KeptItems::class];

        $said = $this->sync($code, ['--dry-run' => true]);
        self::assertStringContainsString('Safe operations: 1 Destructive operations: 1 (require --allow-destructive)', $said);
        self::assertStringContainsString('Destructive operations will be skipped.', $said);

        $said = $this->refused($code, ['--dry-run' => true, '--allow-destructive' => true]);
        self::assertMatchesRegularExpression("~ Safe operations: 1 Refused operations: 1 \\([^)]+\\) Refused operations: -+ \\[\w+\\] Alter column 'note' in 'kept_orders': type: varchar\\(32\\) → int Safe operations: ~u", $said);
        self::assertSame(1, substr_count($said, "Alter column 'note'"));
    }

    /**
     * @param array{nullable?: bool, default?: ?string, key?: bool} $is
     * @param list<string> $sql
     */
    #[Test]
    #[TestWith([['nullable' => true], '3.41.0', []])]
    #[TestWith([['default' => "''"], '3.41.0', []])]
    #[TestWith([[], '3.52.9', ['-- SQLITE_ALTER_COLUMN:orders:x']])]
    #[TestWith([[], '3.53.0', ['ALTER TABLE "orders" ALTER COLUMN "x" DROP NOT NULL']])]
    #[TestWith([['default' => 'NULL'], '3.53.0', ['ALTER TABLE "orders" ALTER COLUMN "x" DROP NOT NULL']])]
    #[TestWith([['default' => '( null )'], '3.53.0', ['ALTER TABLE "orders" ALTER COLUMN "x" DROP NOT NULL']])]
    #[TestWith([['default' => "('NULL')"], '3.41.0', []])]
    #[TestWith([['key' => true], '3.53.0', ['-- SQLITE_ALTER_COLUMN:orders:x']])]
    #[TestWith([['key' => true, 'default' => "''"], '3.53.0', ['-- SQLITE_ALTER_COLUMN:orders:x']])]
    public function what_is_done_to_a_column_that_stays(array $is, string $version, array $sql): void
    {
        $diff = new SchemaDiff();
        $diff->addDropColumn('orders', 'x', '', new DbColumnState('x', 'text', 'text', $is['nullable'] ?? false, $is['default'] ?? null, $is['key'] ?? false, false, null, null, null));

        $plan = (new SyncEngine(new SingleConnectionAdapter(new \PDO('sqlite::memory:'), $version)))->buildPlan($diff);

        self::assertSame([$sql, ["column 'x' of 'orders', with its data"]], [$plan->toSqlStatements(true), $plan->getLeft()]);
        foreach ($plan->getOperations() as $operation) {
            $does = $is['key'] ?? false ? "Take column 'x' out of the primary key of 'orders'" : "Let column 'x' in 'orders' be empty";
            self::assertSame($does . ': the code has no such column any more', $operation->description);
        }
    }

    /** @param list<string> $changes */
    #[Test]
    #[TestWith([['nullable: NOT NULL → NULL'], true, false, '3.53.0', 'ALTER TABLE "orders" ALTER COLUMN "x" DROP NOT NULL'])]
    #[TestWith([['nullable: NULL → NOT NULL'], false, false, '3.54.1', 'ALTER TABLE "orders" ALTER COLUMN "x" SET NOT NULL'])]
    #[TestWith([['nullable: NULL → NOT NULL'], false, false, '3.52.9', '-- SQLITE_ALTER_COLUMN:orders:x'])]
    #[TestWith([['nullable: NULL → NOT NULL'], false, true, '3.53.0', '-- SQLITE_ALTER_COLUMN:orders:x'])]
    #[TestWith([['nullable: NULL → NOT NULL', "default: none → 'a'"], false, false, '3.53.0', '-- SQLITE_ALTER_COLUMN:orders:x'])]
    #[TestWith([['type: int → text'], true, false, '3.53.0', '-- SQLITE_ALTER_COLUMN:orders:x'])]
    public function what_of_a_column_changes_in_place(array $changes, bool $nullable, bool $isKey, string $version, string $sql): void
    {
        $diff = new SchemaDiff();
        $diff->addAlterColumn('orders', new ColumnDefinition(name: 'x', type: MySqlType::Text, phpType: 'string', nullable: $nullable, isPrimaryKey: $isKey), $changes);

        $plan = (new SyncEngine(new SingleConnectionAdapter(new \PDO('sqlite::memory:'), $version)))->buildPlan($diff);

        self::assertSame([$sql], $plan->toSqlStatements(true));
    }

    #[Test]
    public function what_is_left_is_no_work_to_do(): void
    {
        $this->sync([KeptOrdersOneReleaseLater::class, KeptItems::class]);
        $this->database()->exec('DROP INDEX idx_kept_orders_phone');
        $code = [KeptOrders::class];

        self::assertStringContainsString('No changes needed.', $this->sync($code, ['--dry-run' => true, '--output' => $this->dir . '/plan.sql']));
        self::assertSame('', file_get_contents($this->dir . '/plan.sql'));

        $status = $this->onVersion(new OrmStatusCommand(), $code)->getDisplay();
        self::assertStringContainsString('Database is in sync with code.', $status);
        self::assertStringContainsString(sprintf(self::COLUMN, 'phone'), $status);
        self::assertStringContainsString(self::LEFT . "table 'kept_items', with its data", $status);
    }

    #[Test]
    public function work_to_do_beside_what_is_left_is_still_work_to_do(): void
    {
        $this->sync([KeptItems::class]);

        $status = $this->onVersion(new OrmStatusCommand(), [KeptOrders::class])->getDisplay();

        self::assertStringContainsString('Database is out of sync.', $status);
        self::assertStringContainsString('Safe operations: 1', $status);
        self::assertStringContainsString(self::LEFT . "table 'kept_items', with its data", $status);

        self::assertStringContainsString('Safe operations: 1', $this->onVersion(new OrmStatusCommand(), [KeptItems::class, KeptOrders::class])->getDisplay());
    }

    /**
     * On MySQL what the code dropped is marked first, and dropped by a later sync.
     *
     * @param list<string> $lines
     */
    #[Test]
    #[TestWith([false, ['- DROP COLUMN phone', '- DROP FK `fk_kept_orders_city` from `kept_orders`', '- DROP TABLE `kept_items` (phase 1 — deprecate)']])]
    #[TestWith([true, ['- COLUMN phone (not in the code any more, stays in the database)', '- FK `fk_kept_orders_city` of `kept_orders` (not in the code any more, stays in the database)', '- TABLE `kept_items` (not in the code any more, stays in the database)']])]
    public function the_differences_say_what_becomes_of_what_the_code_dropped(bool $isSqlite, array $lines): void
    {
        $diff = new SchemaDiff();
        $diff->addDropColumn('kept_orders', 'phone', '', new DbColumnState('phone', 'varchar', 'varchar(32)', true, null, false, false, 32, null, null));
        $diff->addDropForeignKey('kept_orders', 'fk_kept_orders_city');
        $diff->addReplacedForeignKey('fk_kept_orders_client', new ForeignKeyDefinition('kept_orders', 'client_id', 'clients', 'id', ForeignKeyAction::Cascade, ForeignKeyAction::Restrict), ['ON DELETE: RESTRICT → CASCADE', 'to: users.id → clients.id'], ['users', 'id']);
        $diff->addDropTable(new DbTableState('kept_items'));
        $comparator = $this->createStub(SchemaComparatorInterface::class);
        $comparator->method('compare')->willReturn($diff);
        $orm = $this->createStub(OrmManager::class);
        $orm->method('getSchemaCollector')->willReturn(new SchemaCollector($this->createStub(ClassDiscovery::class), 'mysql'));
        $orm->method('getSchemaComparator')->willReturn($comparator);
        // An adapter that does not name its dialect is a MySQL one.
        $orm->method('getAdapter')->willReturn($isSqlite ? new SingleConnectionAdapter(new \PDO('sqlite::memory:'), '3.54.1') : $this->createStub(DatabaseAdapterInterface::class));

        $said = $this->with($orm, new OrmDiffCommand())->getDisplay();

        self::assertSame($lines, array_values(array_filter(array_map(trim(...), explode("\n", $said)), static fn (string $line): bool => str_starts_with($line, '- '))));
        self::assertStringContainsString('~ FK `fk_kept_orders_client` (kept_orders.client_id) ON DELETE: RESTRICT → CASCADE, to: users.id → clients.id' . ($isSqlite ? ' (stays as it is' : "\n"), $said);
    }

    /**
     * @param list<class-string> $code
     * @param array<string, bool|string> $options
     */
    private function sync(array $code, array $options = []): string
    {
        $tester = $this->onVersion(new OrmSyncCommand(), $code, $options);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        return self::plain($tester);
    }

    /**
     * @param list<class-string> $code
     * @param array<string, bool|string> $options
     */
    private function refused(array $code, array $options = []): string
    {
        $tester = $this->onVersion(new OrmSyncCommand(), $code, $options);
        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());

        return self::plain($tester);
    }

    /**
     * @param list<class-string> $code the models of the version that runs
     * @param array<string, bool|string> $options
     */
    private function onVersion(Command $command, array $code, array $options = []): CommandTester
    {
        $discovery = $this->createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn($code);

        return $this->with(new OrmManager($discovery, new ConnectionConfig(driver: 'sqlite', sqlitePath: $this->dir . '/app.sqlite')), $command, $options);
    }

    /** @param array<string, bool|string> $options */
    private function with(OrmManager $orm, Command $command, array $options = []): CommandTester
    {
        $registry = new ConnectionRegistry();
        $registry->register('default', $orm);
        (new \ReflectionProperty($command, 'connections'))->setValue($command, $registry);
        $tester = new CommandTester($command);
        $tester->execute($options);

        return $tester;
    }

    /** What was printed, without the line breaks of the boxes. */
    private static function plain(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    private function database(): \PDO
    {
        return new \PDO('sqlite:' . $this->dir . '/app.sqlite', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /** @return list<mixed> */
    private function rows(string $sql): array
    {
        $statement = $this->database()->query($sql);
        self::assertInstanceOf(\PDOStatement::class, $statement);

        return array_values($statement->fetchAll(\PDO::FETCH_NUM));
    }

    private function isRequired(string $column): bool
    {
        return $this->rows("SELECT \"notnull\" FROM pragma_table_info('kept_orders') WHERE name = '{$column}'") === [[1]];
    }
}
