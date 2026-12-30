<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Sync;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Application\Service\Schema\SchemaComparator;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Exception\ConstraintViolationException;
use Semitexa\Orm\OrmManager;

#[FromTable(name: 'sync_rt_orders')]
#[Index(columns: ['customer_email', 'placed_at'], name: 'idx_sync_rt_orders_customer')]
#[Index(columns: ['reference'], unique: true, name: 'uniq_sync_rt_orders_reference')]
final readonly class SyncRoundTripOrderV1
{
    public function __construct(
        #[PrimaryKey(strategy: 'uuid')]
        #[Column(type: MySqlType::Binary, length: 16)]
        public string $id,
        #[Column(name: 'reference', type: MySqlType::Varchar, length: 32)]
        public string $reference,
        #[Column(name: 'customer_email', type: MySqlType::Varchar, length: 255)]
        public string $customerEmail,
        #[Column(name: 'total', type: MySqlType::Decimal, precision: 12, scale: 2)]
        public string $total,
        #[Column(name: 'paid', type: MySqlType::Boolean, default: false)]
        public bool $paid,
        #[Column(name: 'items', type: MySqlType::Json)]
        public string $items,
        #[Column(name: 'placed_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $placedAt,
        #[Column(name: 'note', type: MySqlType::Text, nullable: true)]
        public ?string $note = null,
        #[Column(name: 'quantity', type: MySqlType::Int, default: 1)]
        public int $quantity = 1,
    ) {}
}

/** The same table one release later: a column and an index more. */
#[FromTable(name: 'sync_rt_orders')]
#[Index(columns: ['customer_email', 'placed_at'], name: 'idx_sync_rt_orders_customer')]
#[Index(columns: ['reference'], unique: true, name: 'uniq_sync_rt_orders_reference')]
#[Index(columns: ['status'], name: 'idx_sync_rt_orders_status')]
final readonly class SyncRoundTripOrderV2
{
    public function __construct(
        #[PrimaryKey(strategy: 'uuid')]
        #[Column(type: MySqlType::Binary, length: 16)]
        public string $id,
        #[Column(name: 'reference', type: MySqlType::Varchar, length: 32)]
        public string $reference,
        #[Column(name: 'customer_email', type: MySqlType::Varchar, length: 255)]
        public string $customerEmail,
        #[Column(name: 'total', type: MySqlType::Decimal, precision: 12, scale: 2)]
        public string $total,
        #[Column(name: 'paid', type: MySqlType::Boolean, default: false)]
        public bool $paid,
        #[Column(name: 'items', type: MySqlType::Json)]
        public string $items,
        #[Column(name: 'placed_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $placedAt,
        #[Column(name: 'status', type: MySqlType::Varchar, length: 16, default: 'new')]
        public string $status = 'new',
        #[Column(name: 'note', type: MySqlType::Text, nullable: true)]
        public ?string $note = null,
        #[Column(name: 'quantity', type: MySqlType::Int, default: 1)]
        public int $quantity = 1,
    ) {}
}

#[FromTable(name: 'sync_rt_orders')]
final readonly class SyncRoundTripCounted
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'note', type: MySqlType::Varchar, length: 32)]
        public string $note,
    ) {}
}

/** The same table one release later: a column that has to be given. */
#[FromTable(name: 'sync_rt_orders')]
final readonly class SyncRoundTripToACity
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

/**
 * Migrations end to end (parity matrix: "no model → apply → empty diff test"):
 * a model is collected, compared with the live database, planned and applied —
 * and compared again, which must find nothing. Then the model grows a column
 * and an index, and the same must hold. A diff that is never empty would
 * re-run DDL on every deploy; one that misses a change would never apply it.
 */
final class SchemaSyncRoundTripTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function drivers(): iterable
    {
        yield 'sqlite' => ['sqlite'];
        yield 'mysql' => ['mysql'];
    }

    #[Test]
    #[DataProvider('drivers')]
    public function applying_the_plan_leaves_nothing_to_apply_and_a_change_is_applied_once(string $driver): void
    {
        $orm = $this->orm($driver);
        try {
            self::assertFalse($this->isEmptyForMine($this->diff($orm, $driver, SyncRoundTripOrderV1::class)), 'a new table is a change');
            $this->apply($orm, $driver, SyncRoundTripOrderV1::class);
            self::assertSame([], $this->describe($this->diff($orm, $driver, SyncRoundTripOrderV1::class)), 'after applying, nothing is left to apply');

            $grown = $this->diff($orm, $driver, SyncRoundTripOrderV2::class);
            self::assertFalse($this->isEmptyForMine($grown), 'a new column and index are a change');
            $this->apply($orm, $driver, SyncRoundTripOrderV2::class);
            self::assertSame([], $this->describe($this->diff($orm, $driver, SyncRoundTripOrderV2::class)), 'after the second apply, nothing is left either');
        } finally {
            $orm->getAdapter()->execute('DROP TABLE IF EXISTS sync_rt_orders');
            $orm->shutdown();
        }
    }

    /** The ledger's tables have such a key: with BIGINT ... AUTOINCREMENT no app that has them could sync on SQLite. */
    #[Test]
    #[DataProvider('drivers')]
    public function a_bigint_key_counts_by_itself(string $driver): void
    {
        $orm = $this->orm($driver);
        try {
            $this->apply($orm, $driver, SyncRoundTripCounted::class);
            self::assertSame([], $this->describe($this->diff($orm, $driver, SyncRoundTripCounted::class)), 'nothing is left to apply');

            foreach (['a', 'b'] as $note) {
                $orm->getAdapter()->execute('INSERT INTO sync_rt_orders (note) VALUES (:note)', ['note' => $note]);
            }
            self::assertSame(['1', '2'], array_map(static fn (array $row): string => is_scalar($row['id']) ? (string) $row['id'] : '', $orm->getAdapter()->query('SELECT id FROM sync_rt_orders ORDER BY id')->fetchAll()));
        } finally {
            $orm->getAdapter()->execute('DROP TABLE IF EXISTS sync_rt_orders');
            $orm->shutdown();
        }
    }

    /** An app goes back to the version before a column that has to be given, stores a row, and comes forward again. */
    #[Test]
    public function a_version_without_a_column_stores_rows_and_the_one_with_it_says_how_many_lack_it(): void
    {
        $orm = $this->orm('mysql');
        $database = $orm->getAdapter();
        $cities = static fn (): array => array_column($database->query('SELECT city FROM sync_rt_orders ORDER BY id')->fetchAll(), 'city');
        $refused = static function (callable $does): string {
            try {
                $does();
            } catch (ConstraintViolationException|\PDOException $e) {
                return $e->getMessage();
            }

            return 'not refused';
        };
        $store = static fn (string $note): \Closure => static fn () => $database->execute('INSERT INTO sync_rt_orders (note) VALUES (:note)', ['note' => $note]);
        try {
            $this->apply($orm, 'mysql', SyncRoundTripToACity::class);
            $database->execute("INSERT INTO sync_rt_orders (note, city) VALUES ('first', 'Lviv')");
            self::assertStringContainsString("1364 Field 'city' doesn't have a default value", $refused($store('no city')));

            $this->apply($orm, 'mysql', SyncRoundTripCounted::class);
            $store('second')();
            self::assertSame(['Lviv', null], $cities());

            self::assertStringContainsString("Alter column 'city' in 'sync_rt_orders': nullable: NULL → NOT NULL, comment: deprecation mark cleared (back in code): 1 row(s) have no value for 'city'. Give them one first. SQLSTATE", $refused(fn () => $this->apply($orm, 'mysql', SyncRoundTripToACity::class)));

            $database->execute("UPDATE sync_rt_orders SET city = 'Kyiv' WHERE note = 'second'");
            $this->apply($orm, 'mysql', SyncRoundTripToACity::class);
            self::assertSame([], $this->describe($this->diff($orm, 'mysql', SyncRoundTripToACity::class)), 'nothing is left to apply');
            self::assertStringContainsString("1364 Field 'city' doesn't have a default value", $refused($store('no city')));

            // A version before this one marked the column and left it as it was.
            $database->execute("ALTER TABLE sync_rt_orders MODIFY COLUMN city varchar(32) NOT NULL COMMENT 'SEMITEXA_DEPRECATED'");
            $this->apply($orm, 'mysql', SyncRoundTripCounted::class);
            $store('third')();
            self::assertSame(['Lviv', 'Kyiv', null], $cities());
        } finally {
            $database->execute('DROP TABLE IF EXISTS sync_rt_orders');
            $orm->shutdown();
        }
    }

    /**
     * MODIFY COLUMN sets a column's definition anew, so what the mark left out was gone: with the collation of `code`
     * its two values were one, and the unique key refused the sync; CURRENT_TIMESTAMP in quotes refused it by itself.
     */
    #[Test]
    public function a_column_the_code_dropped_is_marked_and_its_definition_kept(): void
    {
        $orm = $this->orm('mysql');
        $database = $orm->getAdapter();
        $columns = static function () use ($database): array {
            $table = $database->query('SHOW CREATE TABLE sync_rt_orders')->fetchAll()[0]['Create Table'] ?? null;
            preg_match_all('~^  `(?!id|note)(.+),$~m', is_string($table) ? $table : '', $lines);

            return $lines[1];
        };
        try {
            $database->execute("CREATE TABLE sync_rt_orders (id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, note VARCHAR(32) NOT NULL,
                code VARCHAR(32) COLLATE utf8mb4_bin NOT NULL, old VARCHAR(10) CHARACTER SET latin1 NOT NULL DEFAULT 'new',
                made TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, seen DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
                said VARCHAR(40) NOT NULL DEFAULT (concat('a''b, ', ') NOT NULL')), kind ENUM('a NOT NULL','b COMMENT ''c''') NOT NULL COMMENT 'it''s \\\\ a NOT NULL, `x`\nline',
                total INT GENERATED ALWAYS AS (length(note) + 1) STORED NOT NULL, twice INT GENERATED ALWAYS AS (length(note) * 2) VIRTUAL COMMENT 'v',
                hidden INT NOT NULL INVISIBLE, spot POINT NOT NULL SRID 4326, items JSON NOT NULL, `we``ird, name` DECIMAL(10,2) UNSIGNED,
                UNIQUE KEY uniq_code (code)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            foreach (['A', 'a'] as $code) {
                $database->execute("INSERT INTO sync_rt_orders (note, code, kind, hidden, spot, items) VALUES ('first', :code, 'a NOT NULL', 7, ST_SRID(POINT(1, 2), 4326), '[1]')", ['code' => $code]);
            }
            $this->apply($orm, 'mysql', SyncRoundTripCounted::class);

            $mark = " COMMENT 'SEMITEXA_DEPRECATED'";
            self::assertSame([
                'code` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL' . $mark,
                "old` varchar(10) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL DEFAULT 'new'" . $mark,
                'made` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP' . $mark,
                'seen` datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)' . $mark,
                "said` varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT (concat(_utf8mb4'a\\'b, ',_utf8mb4') NOT NULL'))" . $mark,
                "kind` enum('a NOT NULL','b COMMENT ''c''') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL" . $mark,
                'total` int GENERATED ALWAYS AS ((length(`note`) + 1)) STORED' . $mark,
                'twice` int GENERATED ALWAYS AS ((length(`note`) * 2)) VIRTUAL' . $mark,
                'hidden` int DEFAULT NULL /*!80023 INVISIBLE */' . $mark,
                'spot` point /*!80003 SRID 4326 */ DEFAULT NULL' . $mark,
                'items` json DEFAULT NULL' . $mark,
                'we``ird, name` decimal(10,2) unsigned DEFAULT NULL' . $mark,
            ], $columns());
            $database->execute("INSERT INTO sync_rt_orders (note) VALUES ('second')");
            self::assertSame([['A', 7], ['a', 7], [null, null]], array_map(static fn (array $row): array => [$row['code'], $row['hidden'] === null ? null : (is_numeric($row['hidden']) ? (int) $row['hidden'] : 'no number')], array_values($database->query('SELECT code, hidden FROM sync_rt_orders ORDER BY id')->fetchAll())));
        } finally {
            $database->execute('DROP TABLE IF EXISTS sync_rt_orders');
            $orm->shutdown();
        }
    }

    /** MySQL drops no column that a foreign key uses (1828), and the key went after it: each sync stopped there. */
    #[Test]
    public function a_column_goes_together_with_its_foreign_key(): void
    {
        $orm = $this->orm('mysql');
        $database = $orm->getAdapter();
        try {
            $database->execute('CREATE TABLE sync_rt_orders (id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, note VARCHAR(32) NOT NULL, parent_id BIGINT NOT NULL,
                KEY idx_parent (parent_id), CONSTRAINT fk_sync_rt_orders_parent_id FOREIGN KEY (parent_id) REFERENCES sync_rt_orders (id))');
            $this->apply($orm, 'mysql', SyncRoundTripCounted::class);
            $database->execute("INSERT INTO sync_rt_orders (note) VALUES ('no parent')");
            // verify:accept-test-change the index of a key that goes is dropped in the sync of the key: here it waits for the flag with it
            self::assertSame(['drop column parent_id', 'drop index idx_parent'], $this->describe($this->diff($orm, 'mysql', SyncRoundTripCounted::class)), 'marked, and still there');

            $this->apply($orm, 'mysql', SyncRoundTripCounted::class, allowDestructive: true);
            self::assertSame([], $orm->getSyncEngine()->buildPlan($this->diff($orm, 'mysql', SyncRoundTripCounted::class))->getOperations());
        } finally {
            $database->execute('DROP TABLE IF EXISTS sync_rt_orders');
            $orm->shutdown();
        }
    }

    private function orm(string $driver): OrmManager
    {
        if ($driver === 'sqlite') {
            return new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        }
        try {
            $orm = new OrmManager();
            $why = $orm->getDriver() !== 'mysql' ? 'not MySQL'
                : ($orm->getAdapter()->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sync_rt_orders'")->fetchAll() !== []
                    ? 'sync_rt_orders already exists here; it is not this test\'s to drop' : null);
        } catch (\Throwable $e) {
            $why = 'MySQL unavailable: ' . $e->getMessage();
        }
        if ($why !== null) {
            if (isset($orm)) {
                $orm->shutdown();
            }
            self::markTestSkipped($why);
        }

        return $orm;
    }

    /** @param class-string $model */
    private function diff(OrmManager $orm, string $driver, string $model): \Semitexa\Orm\Domain\Model\SchemaDiff
    {
        $code = $this->collector($driver, $model)->collect();
        if ($driver === 'sqlite') {
            return $orm->getSchemaComparator()->compare($code);
        }
        // The collector knows this one model: any other table of a shared database would read as one to mark for a drop.
        $names = static fn (string $sql): array => array_map(static fn (array $row): string => is_string($row['name']) ? $row['name'] : '', array_values($orm->getAdapter()->query($sql)->fetchAll()));
        $others = array_diff($names('SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'), ['sync_rt_orders']);

        return (new SchemaComparator($orm->getAdapter(), $names('SELECT DATABASE() AS name')[0], $others))->compare($code);
    }

    /** @param class-string $model */
    private function apply(OrmManager $orm, string $driver, string $model, bool $allowDestructive = false): void
    {
        $engine = $orm->getSyncEngine();
        $plan = $engine->buildPlan($this->diff($orm, $driver, $model));
        self::assertSame(['sync_rt_orders'], array_values(array_unique(array_map(static fn (DdlOperation $operation): string => $operation->tableName, $plan->getOperations()))), 'another table of the database is not this test\'s to change');
        $engine->execute($plan, $allowDestructive);
    }

    /** @param class-string $model */
    private function collector(string $driver, string $model): SchemaCollector
    {
        $discovery = $this->createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn([$model]);

        return new SchemaCollector($discovery, $driver);
    }

    /**
     * What the diff would still do to this test's table, readable when it fails.
     * Other tables are left out: the collector sees only this model, so on a
     * shared test database every other table reads as one to drop.
     *
     * @return list<string>
     */
    private function describe(\Semitexa\Orm\Domain\Model\SchemaDiff $diff): array
    {
        $mine = 'sync_rt_orders';
        $out = [];
        foreach ($diff->getCreateTables() as $table) {
            if ($table->name === $mine) {
                $out[] = 'create table';
            }
        }
        foreach ($diff->getAddColumns()[$mine] ?? [] as $column) {
            $out[] = 'add column ' . $column->name;
        }
        foreach ($diff->getAlterColumns()[$mine] ?? [] as $alter) {
            $out[] = 'alter column ' . $alter['column']->name . ': ' . json_encode($alter['changes']);
        }
        foreach ($diff->getDropColumns()[$mine] ?? [] as $drop) {
            $out[] = 'drop column ' . $drop['name'];
        }
        foreach ($diff->getAddIndexes()[$mine] ?? [] as $name => $index) {
            $out[] = 'add index ' . $name;
        }
        foreach ($diff->getDropIndexes()[$mine] ?? [] as $name) {
            $out[] = 'drop index ' . (is_string($name) ? $name : json_encode($name));
        }

        return $out;
    }

    /** Only this test's table: other tables of a shared database are not this test's business. */
    private function isEmptyForMine(\Semitexa\Orm\Domain\Model\SchemaDiff $diff): bool
    {
        return $this->describe($diff) === [];
    }
}
