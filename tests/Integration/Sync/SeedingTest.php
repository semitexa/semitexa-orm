<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Sync;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Application\Service\Sync\SeedRunner;
use Semitexa\Orm\Application\Service\Sync\SmartUpsert;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Support\RequiresDatabase;
use Semitexa\Orm\Trait\Seedable;

/**
 * REGRESSION. `orm:seed` runs `defaults()` and `Seedable::create()` builds the
 * rows — and create() could not build a single valid model: it called the
 * constructor with no arguments, and a resource model is a final readonly
 * class whose constructor takes every column (ArgumentCountError). Nothing in
 * the workspace seeded through it, so nothing noticed (tk-parity-proof-gaps).
 *
 * The create() cases need no database. The end-to-end cases run the real
 * SeedRunner on in-memory SQLite always, and on MySQL when one is configured.
 * REGRESSION (tk-orm-seed-sqlite): the upsert was `INSERT … ON DUPLICATE KEY
 * UPDATE` only, and orm:seed failed on SQLite on the syntax.
 */
final class SeedingTest extends TestCase
{
    use RequiresDatabase;

    #[Test]
    public function create_builds_a_readonly_model_through_its_constructor(): void
    {
        $model = SeedingRoleModel::create(id: 'r-admin', name: 'Administrator', rank: 1);

        self::assertSame(['r-admin', 'Administrator', 1], [$model->id, $model->name, $model->rank]);
    }

    #[Test]
    public function create_names_a_column_the_model_does_not_have(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'title'");

        SeedingRoleModel::create(id: 'r-admin', name: 'Administrator', rank: 1, title: 'x');
    }

    #[Test]
    public function create_names_a_required_column_that_was_left_out(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'rank'");

        SeedingRoleModel::create(id: 'r-admin', name: 'Administrator');
    }

    #[Test]
    public function create_fills_the_constructor_then_the_writable_properties(): void
    {
        // review: create() went constructor-only and refused `name` here, a
        // shape that seeded before — optional constructor + a writable property.
        $model = SeedingMutableModel::create(id: 'x', name: 'y');

        self::assertSame(['x', 'y'], [$model->id, $model->name]);
    }

    #[Test]
    public function create_names_a_property_it_cannot_write(): void
    {
        foreach (['stamp' => 'readonly', 'secret' => 'private', 'counter' => 'static', 'title' => 'missing'] as $name => $why) {
            try {
                SeedingMutableModel::create(...['id' => 'x', $name => 'z']);
                self::fail("create() accepted the {$why} property '{$name}'");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString("'{$name}'", $e->getMessage(), $why);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function drivers(): iterable
    {
        yield 'sqlite' => ['sqlite'];
        yield 'mysql' => ['mysql'];
    }

    #[Test]
    #[DataProvider('drivers')]
    public function seeding_a_batch_that_repeats_a_key_counts_one_insert(string $driver): void
    {
        // verify:accept-test-change tk-orm-seed-sqlite: the same case now runs per driver (SQLite always, MySQL when configured); the assertions are unchanged
        [$orm, $db] = $this->ownTheRolesTable($driver);
        try {
            // MySQL inserts the first row and updates it with the second
            // (rowCount 3), SQLite the same (2 changes): one row in the table,
            // so one insert and one update.
            $stats = (new SmartUpsert($db))->upsert([
                new SeedingRoleModel(id: 'e', name: 'E', rank: 1),
                new SeedingRoleModel(id: 'e', name: 'E2', rank: 1),
            ]);

            self::assertSame(1, (int) $db->query('SELECT COUNT(*) AS n FROM seeding_test_roles')->fetchAll()[0]['n']);
            self::assertSame(['inserted' => 1, 'updated' => 1, 'unchanged' => 0], $stats);
        } finally {
            $db->execute('DROP TABLE IF EXISTS seeding_test_roles');
            $orm?->shutdown();
        }
    }

    #[Test]
    #[DataProvider('drivers')]
    public function seeding_inserts_the_defaults_once_and_updates_a_changed_row(string $driver): void
    {
        // verify:accept-test-change tk-orm-seed-sqlite: runs per driver; adds the unchanged and second-insert counts, which SQLite derives differently from MySQL
        [$orm, $db] = $this->ownTheRolesTable($driver);
        $adminName = SeedingDefaults::$adminName;
        try {
            $runner = new SeedRunner($db, new SeedingOneClassDiscovery());

            $first = $runner->run();
            $again = $runner->run();
            SeedingDefaults::$adminName = 'Admin';
            $changed = $runner->run();

            self::assertSame(2, $first['seeding_test_roles']['inserted'] ?? null);
            self::assertSame(0, $again['seeding_test_roles']['inserted'] ?? null, 'seeding twice must not duplicate');
            self::assertSame(['inserted' => 0, 'updated' => 0, 'unchanged' => 2], $again['seeding_test_roles'] ?? null, 'identical rows are not updates');
            self::assertSame(2, (int) $db->query('SELECT COUNT(*) AS n FROM seeding_test_roles')->fetchAll()[0]['n']);
            self::assertSame(['inserted' => 0, 'updated' => 1, 'unchanged' => 1], $changed['seeding_test_roles'] ?? null);
            self::assertSame('Admin', $db->query("SELECT name FROM seeding_test_roles WHERE id = 'r-admin'")->fetchAll()[0]['name']);
        } finally {
            SeedingDefaults::$adminName = $adminName;
            $db->execute('DROP TABLE IF EXISTS seeding_test_roles');
            $orm?->shutdown();
        }
    }

    /** A re-seed set created_at to the moment of the re-seed: every seeded row looked created today. */
    #[Test]
    #[DataProvider('drivers')]
    public function a_re_seed_keeps_the_row_s_created_at(string $driver): void
    {
        [$orm, $db] = $this->ownTheRolesTable($driver, 'seeding_test_stamped', 'created_at VARCHAR(32) NULL');
        try {
            $upsert = new SmartUpsert($db);
            $upsert->upsert([new SeedingStampedModel(id: 's', name: 'S', created_at: '2026-01-01 00:00:00')]);
            $again = $upsert->upsert([new SeedingStampedModel(id: 's', name: 'S', created_at: '2026-10-23 00:00:00')]);
            $changed = $upsert->upsert([new SeedingStampedModel(id: 's', name: 'S2', created_at: '2026-10-24 00:00:00')]);

            self::assertSame(['inserted' => 0, 'updated' => 0, 'unchanged' => 1], $again, 'only the stamp differs: unchanged');
            self::assertSame(['inserted' => 0, 'updated' => 1, 'unchanged' => 0], $changed);
            $row = $db->query("SELECT name, created_at FROM seeding_test_stamped WHERE id = 's'")->fetchAll()[0];
            self::assertSame(['S2', '2026-01-01 00:00:00'], [$row['name'], $row['created_at']]);
        } finally {
            $db->execute('DROP TABLE IF EXISTS seeding_test_stamped');
            $orm?->shutdown();
        }
    }

    /**
     * REGRESSION (tk-orm-seed-upsert-overwrites-row-through-other-unique-key).
     * MySQL's ON DUPLICATE KEY UPDATE fires on any unique key, so a seed row
     * with a new id but a code a user's row already holds overwrote that row,
     * reported as an insert. SQLite threw on the same batch. Both now refuse
     * before writing, with the same message, and the user's row stays.
     */
    #[Test]
    #[DataProvider('drivers')]
    public function a_seed_row_that_shares_a_unique_code_with_another_row_is_refused(string $driver): void
    {
        [$orm, $db] = $this->ownTheRolesTable($driver, 'seeding_test_coded', 'code VARCHAR(20) NOT NULL UNIQUE');
        try {
            $db->execute("INSERT INTO seeding_test_coded (id, name, code) VALUES ('u7', 'user-made row', 'ADMIN')");

            try {
                (new SmartUpsert($db))->upsert([
                    new SeedingCodedModel(id: 's-editor', name: 'Editor', code: 'EDITOR'),
                    new SeedingCodedModel(id: 's-admin', name: 'seed', code: 'ADMIN'),
                ]);
                self::fail('the seed must be refused');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('seeding_test_coded', $e->getMessage());
                self::assertStringContainsString('id = s-admin', $e->getMessage());
                self::assertStringContainsString('id = u7', $e->getMessage());
                self::assertStringContainsString('unique index (code)', $e->getMessage());
            }

            $rows = $db->query('SELECT id, name, code FROM seeding_test_coded ORDER BY id')->fetchAll();
            self::assertSame([['id' => 'u7', 'name' => 'user-made row', 'code' => 'ADMIN']], $rows, 'nothing written, the user row unchanged');

            // Its own row again, same code: a re-seed, not a collision.
            (new SmartUpsert($db))->upsert([new SeedingCodedModel(id: 'u7', name: 'renamed', code: 'ADMIN')]);
            self::assertSame('renamed', $db->query("SELECT name FROM seeding_test_coded WHERE id = 'u7'")->fetchAll()[0]['name']);
        } finally {
            $db->execute('DROP TABLE IF EXISTS seeding_test_coded');
            $orm?->shutdown();
        }
    }

    /** MySQL's default collation matches 'admin' with 'ADMIN': the guard asks the database, not PHP. */
    #[Test]
    public function on_mysql_a_code_that_differs_only_in_case_is_the_same_key(): void
    {
        // The collation said, not inherited: a database whose default is _bin keeps the two apart (review, orm#135).
        [$orm, $db] = $this->ownTheRolesTable('mysql', 'seeding_test_coded', 'code VARCHAR(20) COLLATE utf8mb4_general_ci NOT NULL UNIQUE');
        try {
            $db->execute("INSERT INTO seeding_test_coded (id, name, code) VALUES ('u7', 'user-made row', 'ADMIN')");

            try {
                (new SmartUpsert($db))->upsert([new SeedingCodedModel(id: 's-admin', name: 'seed', code: 'admin')]);
                self::fail('the seed must be refused');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('id = u7', $e->getMessage());
            }

            self::assertSame('user-made row', $db->query("SELECT name FROM seeding_test_coded WHERE id = 'u7'")->fetchAll()[0]['name']);
        } finally {
            $db->execute('DROP TABLE IF EXISTS seeding_test_coded');
            $orm?->shutdown();
        }
    }

    /** review, orm#135: one seed row owning the code did not exempt another seed row that collides on it. */
    #[Test]
    #[DataProvider('drivers')]
    public function a_batch_with_the_owner_and_another_row_on_its_code_is_refused(string $driver): void
    {
        [$orm, $db] = $this->ownTheRolesTable($driver, 'seeding_test_coded', 'code VARCHAR(20) NOT NULL UNIQUE');
        try {
            $db->execute("INSERT INTO seeding_test_coded (id, name, code) VALUES ('u7', 'user-made row', 'ADMIN')");

            try {
                (new SmartUpsert($db))->upsert([
                    new SeedingCodedModel(id: 'u7', name: 'own', code: 'ADMIN'),
                    new SeedingCodedModel(id: 's-x', name: 'seed', code: 'ADMIN'),
                ]);
                self::fail('the seed must be refused');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('id = u7', $e->getMessage());
                self::assertStringContainsString('seed row id = s-x', $e->getMessage(), 'the colliding seed row is named, not the owner');
            }

            self::assertSame('user-made row', $db->query("SELECT name FROM seeding_test_coded WHERE id = 'u7'")->fetchAll()[0]['name']);
        } finally {
            $db->execute('DROP TABLE IF EXISTS seeding_test_coded');
            $orm?->shutdown();
        }
    }

    /** review, orm#135: on a case-sensitive key 'U7' is another row, and it is the seed row named. */
    #[Test]
    public function the_seed_row_named_is_the_one_the_database_pairs(): void
    {
        [, $db] = $this->ownTheRolesTable('sqlite', 'seeding_test_coded', 'code VARCHAR(20) NOT NULL UNIQUE');
        $db->execute("INSERT INTO seeding_test_coded (id, name, code) VALUES ('u7', 'user-made row', 'ADMIN')");

        try {
            (new SmartUpsert($db))->upsert([
                // This order: the owner last, where a PHP comparison without case named it.
                new SeedingCodedModel(id: 'U7', name: 'seed', code: 'ADMIN'),
                new SeedingCodedModel(id: 'u7', name: 'own', code: 'ADMIN'),
            ]);
            self::fail('the seed must be refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('seed row id = U7', $e->getMessage());
            self::assertStringContainsString('existing row id = u7', $e->getMessage());
        }
    }

    /** review, orm#135: a row skipped for a NULL in the index left its binding behind, and PDO refused the batch. */
    #[Test]
    #[DataProvider('drivers')]
    public function a_seed_row_with_a_null_in_the_index_is_skipped_by_the_check(string $driver): void
    {
        [$orm, $db] = $this->ownTheRolesTable($driver, 'seeding_test_localized', 'locale VARCHAR(5) NOT NULL, code VARCHAR(20) NULL, UNIQUE (locale, code)');
        try {
            $stats = (new SmartUpsert($db))->upsert([
                new SeedingLocalizedModel(id: 'a', name: 'A', locale: 'en', code: null),
                new SeedingLocalizedModel(id: 'b', name: 'B', locale: 'en', code: 'ADMIN'),
            ]);

            self::assertSame(2, $stats['inserted']);
        } finally {
            $db->execute('DROP TABLE IF EXISTS seeding_test_localized');
            $orm?->shutdown();
        }
    }

    /** review, orm#135: one OR term per seed row passed SQLite's expression depth (1000) at 1100 rows. */
    #[Test]
    public function a_large_batch_is_checked_in_chunks(): void
    {
        [, $db] = $this->ownTheRolesTable('sqlite', 'seeding_test_coded', 'code VARCHAR(20) NOT NULL UNIQUE');
        $rows = [];
        for ($i = 0; $i < 1100; $i++) {
            $rows[] = new SeedingCodedModel(id: 's' . $i, name: 'N', code: 'C' . $i);
        }

        self::assertSame(1100, (new SmartUpsert($db))->upsert($rows)['inserted']);

        // The last chunk is checked too: a collision in row 1050 is refused.
        $db->execute("INSERT INTO seeding_test_coded (id, name, code) VALUES ('u', 'user', 'LATE')");
        $rows[1050] = new SeedingCodedModel(id: 's1050', name: 'N', code: 'LATE');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('id = u ');
        (new SmartUpsert($db))->upsert($rows);
    }

    /** review, orm#135: on a case-insensitive key 'U7' is the row 'u7', and re-seeding it is no collision. */
    #[Test]
    public function on_mysql_a_key_that_differs_only_in_case_is_the_same_row(): void
    {
        [$orm, $db] = $this->ownTheRolesTable('mysql', 'seeding_test_ci', 'code VARCHAR(20) COLLATE utf8mb4_general_ci NOT NULL UNIQUE');
        try {
            $db->execute('ALTER TABLE seeding_test_ci MODIFY id VARCHAR(36) COLLATE utf8mb4_general_ci NOT NULL');
            $db->execute("INSERT INTO seeding_test_ci (id, name, code) VALUES ('u7', 'user-made row', 'ADMIN')");

            (new SmartUpsert($db))->upsert([new SeedingCiModel(id: 'U7', name: 'renamed', code: 'ADMIN')]);

            self::assertSame('renamed', $db->query("SELECT name FROM seeding_test_ci WHERE id = 'u7'")->fetchAll()[0]['name']);
        } finally {
            $db->execute('DROP TABLE IF EXISTS seeding_test_ci');
            $orm?->shutdown();
        }
    }

    /**
     * Creates seeding_test_roles on a fresh in-memory SQLite, or on MySQL —
     * there it skips rather than touch a table this test did not create.
     *
     * @return array{0: ?OrmManager, 1: DatabaseAdapterInterface}
     */
    private function ownTheRolesTable(string $driver, string $table = 'seeding_test_roles', ?string $third = null): array
    {
        $sqliteThird = $third ?? '"rank" INT NOT NULL';
        $mysqlThird = $third ?? '`rank` INT NOT NULL';
        if ($driver === 'sqlite') {
            $db = new SqliteAdapter('sqlite::memory:');
            $db->execute("CREATE TABLE {$table} (id VARCHAR(36) PRIMARY KEY, name VARCHAR(64) NOT NULL, {$sqliteThird})");

            return [null, $db];
        }

        $orm = self::mysqlOrm('the upsert is MySQL-only');
        $db = $orm->getAdapter();

        // Never drop a table this test did not create: a database that already
        // has one by this name keeps it, and the test says why it did not run.
        // verify:accept-test-change review (orm#89): the old setup dropped any existing seeding_test_roles in the configured database; a table it does not own now skips instead
        // information_schema, not SHOW TABLES LIKE: there `_` is a wildcard.
        if ($db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}'")->fetchAll() !== []) {
            $orm->shutdown();
            self::markTestSkipped("{$table} already exists in this database; it is not this test's to drop.");
        }
        $db->execute("CREATE TABLE {$table} (id VARCHAR(36) PRIMARY KEY, name VARCHAR(64) NOT NULL, {$mysqlThird})");

        return [$orm, $db];
    }
}

#[FromTable(name: 'seeding_test_coded')]
#[Index(columns: 'code', unique: true)]
final readonly class SeedingCodedModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,
        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $name,
        #[Column(type: MySqlType::Varchar, length: 20)]
        public string $code,
    ) {}
}

#[FromTable(name: 'seeding_test_localized')]
#[Index(columns: ['locale', 'code'], unique: true)]
final readonly class SeedingLocalizedModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,
        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $name,
        #[Column(type: MySqlType::Varchar, length: 5)]
        public string $locale,
        #[Column(type: MySqlType::Varchar, length: 20, nullable: true)]
        public ?string $code = null,
    ) {}
}

#[FromTable(name: 'seeding_test_ci')]
#[Index(columns: 'code', unique: true)]
final readonly class SeedingCiModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,
        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $name,
        #[Column(type: MySqlType::Varchar, length: 20)]
        public string $code,
    ) {}
}

#[FromTable(name: 'seeding_test_stamped')]
final readonly class SeedingStampedModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,
        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $name,
        #[Column(type: MySqlType::Varchar, length: 32, nullable: true)]
        public ?string $created_at = null,
    ) {}
}

#[FromTable(name: 'seeding_test_roles')]
final readonly class SeedingRoleModel
{
    use Seedable;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,
        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $name,
        #[Column(type: MySqlType::Int)]
        public int $rank,
    ) {}

    /** @return list<self> */
    public static function defaults(): array
    {
        return [
            self::create(id: 'r-admin', name: SeedingDefaults::$adminName, rank: 1),
            self::create(id: 'r-editor', name: 'Editor', rank: 2),
        ];
    }
}

/** Not readonly: an optional constructor plus properties set after it. */
final class SeedingMutableModel
{
    use Seedable;

    public string $name = '';
    public readonly string $stamp;
    private string $secret = '';
    public static string $counter = '';

    public function __construct(public ?string $id = null)
    {
        $this->stamp = 's';
    }

    public function secret(): string
    {
        return $this->secret;
    }
}

/** What the second seeding run changes: a readonly model class cannot hold it. */
final class SeedingDefaults
{
    public static string $adminName = 'Administrator';
}

final class SeedingOneClassDiscovery extends ClassDiscovery
{
    public function __construct()
    {
    }

    public function findClassesWithAttribute(string $attributeClass): array
    {
        return $attributeClass === FromTable::class ? [SeedingRoleModel::class] : [];
    }
}
