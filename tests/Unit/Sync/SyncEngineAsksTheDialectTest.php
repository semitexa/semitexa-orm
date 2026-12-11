<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\ServerCapability;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Application\Service\Transaction\SingleConnectionAdapter;
use Semitexa\Orm\Domain\Model\IndexDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;
use Semitexa\Orm\Exception\ConstraintViolationException;

/**
 * ORM dialect step 2 (quoting): SyncEngine takes its identifier quote and its
 * SQLite-or-not answer from the connection's dialect. As `instanceof
 * SqliteAdapter` it planned MySQL DDL for a SQLite connection held by a
 * SingleConnectionAdapter.
 */
final class SyncEngineAsksTheDialectTest extends TestCase
{
    #[Test]
    public function a_held_sqlite_connection_gets_sqlite_ddl(): void
    {
        $diff = new SchemaDiff();
        $diff->addDropIndex('items', 'idx_items_title');

        $plan = (new SyncEngine(new SingleConnectionAdapter(new \PDO('sqlite::memory:'), '3.40')))->buildPlan($diff);

        self::assertSame(['DROP INDEX "idx_items_title"'], array_map(static fn ($op): string => $op->sql, $plan->getOperations()));
    }

    #[Test]
    public function the_sqlite_adapter_plans_the_same_ddl_as_before(): void
    {
        $diff = new SchemaDiff();
        $diff->addDropIndex('items', 'idx_items_title');

        $plan = (new SyncEngine(new SqliteAdapter(':memory:')))->buildPlan($diff);

        self::assertSame(['DROP INDEX "idx_items_title"'], array_map(static fn ($op): string => $op->sql, $plan->getOperations()));
    }

    /**
     * Review, orm#145: the held SQLite connection's AtomicDdl was judged by
     * MySQL's 8.0 threshold, so a drop-and-recreate of an index ran without a
     * transaction. A recreate that fails (duplicates under the new unique key)
     * left the table with no unique index at all.
     */
    #[Test]
    public function a_failed_index_replacement_on_a_held_sqlite_connection_keeps_the_old_index(): void
    {
        $pdo = self::itemsWithDuplicateCodes();
        $engine = new SyncEngine(new SingleConnectionAdapter($pdo, '3.40'));

        try {
            $engine->execute($engine->buildPlan(self::replaceKeyWithCode()), allowDestructive: true);
            self::fail('the recreate under duplicates must fail');
        } catch (ConstraintViolationException) {
        }

        self::assertSame(['idx_items_key'], self::indexNames($pdo));
        self::assertSame('CREATE UNIQUE INDEX "idx_items_key" ON "items" ("title")', self::indexSql($pdo));
    }

    #[Test]
    public function a_transaction_the_caller_holds_is_left_to_the_caller(): void
    {
        $pdo = self::itemsWithDuplicateCodes();
        $pdo->exec('DELETE FROM items WHERE id = 2');
        $pdo->beginTransaction();
        $engine = new SyncEngine(new SingleConnectionAdapter($pdo, '3.40'));

        $engine->execute($engine->buildPlan(self::replaceKeyWithCode()), allowDestructive: true);

        self::assertTrue($pdo->inTransaction(), 'the caller\'s transaction is still open');
        $pdo->rollBack();
        self::assertSame('CREATE UNIQUE INDEX "idx_items_key" ON "items" ("title")', self::indexSql($pdo), 'and the caller decides: rolled back');
    }

    #[Test]
    public function a_held_connection_answers_capabilities_from_its_dialect(): void
    {
        self::assertTrue((new SingleConnectionAdapter(new \PDO('sqlite::memory:'), '3.40'))->supports(ServerCapability::AtomicDdl));
        self::assertFalse((new SingleConnectionAdapter(new \PDO('sqlite::memory:'), '3.40'))->supports(ServerCapability::DeleteLimit));
    }

    private static function itemsWithDuplicateCodes(): \PDO
    {
        $pdo = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, title TEXT, code TEXT)');
        $pdo->exec('CREATE UNIQUE INDEX "idx_items_key" ON "items" ("title")');
        $pdo->exec("INSERT INTO items VALUES (1, 'a', 'x'), (2, 'b', 'x')");

        return $pdo;
    }

    private static function replaceKeyWithCode(): SchemaDiff
    {
        $diff = new SchemaDiff();
        $diff->addDropIndex('items', 'idx_items_key');
        $diff->addAddIndex('items', new IndexDefinition(columns: ['code'], unique: true, name: 'idx_items_key'), 'idx_items_key');

        return $diff;
    }

    /** @return list<string> */
    private static function indexNames(\PDO $pdo): array
    {
        $names = [];
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'items' AND sql IS NOT NULL") ?: [] as $row) {
            $names[] = is_string($row['name'] ?? null) ? $row['name'] : '';
        }

        return $names;
    }

    private static function indexSql(\PDO $pdo): string
    {
        $statement = $pdo->query("SELECT sql FROM sqlite_master WHERE name = 'idx_items_key'");
        $sql = $statement === false ? false : $statement->fetchColumn();

        return is_string($sql) ? $sql : '';
    }
}
