<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\LoggingAdapter;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\DialectAwareInterface;
use Semitexa\Orm\Adapter\QueryResult;
use Semitexa\Orm\Adapter\SqlDialect;
use Semitexa\Orm\Adapter\SlowQueryLog;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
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
        } catch (ConstraintViolationException $e) {
            self::assertStringStartsWith("Recreate index 'idx_items_key' on 'items': SQLSTATE[23000]", $e->getMessage());
            self::assertSame(['23000', 19], [$e->sqlState, $e->driverCode]);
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

    /**
     * Review, orm#145: a decorator over the held connection hid the caller's
     * transaction, SyncEngine's BEGIN failed, and its ROLLBACK ended the
     * caller's transaction with the caller's own writes in it.
     */
    #[Test]
    public function a_logging_decorator_still_leaves_the_caller_transaction_alone(): void
    {
        $pdo = self::itemsWithDuplicateCodes();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO items VALUES (3, 'c', 'z')");
        $engine = new SyncEngine(new LoggingAdapter(new SingleConnectionAdapter($pdo, '3.41.0')));

        $diff = new SchemaDiff();
        $diff->addAddColumn('items', new ColumnDefinition(name: 'extra', type: MySqlType::Text, phpType: 'string', nullable: true));
        $engine->execute($engine->buildPlan($diff));

        self::assertTrue($pdo->inTransaction());
        self::assertSame(3, self::rowCount($pdo), 'the caller\'s own write is still there');
        $pdo->rollBack();
    }

    /** A decorator that cannot tell: SyncEngine's BEGIN fails, and it ends no transaction it did not open. */
    #[Test]
    public function a_begin_that_failed_is_not_rolled_back(): void
    {
        $pdo = self::itemsWithDuplicateCodes();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO items VALUES (3, 'c', 'z')");
        $held = new SingleConnectionAdapter($pdo, '3.41.0');
        $opaque = new class($held) implements DialectAwareInterface, DatabaseAdapterInterface {
            public function __construct(private readonly SingleConnectionAdapter $inner) {}

            public function dialect(): SqlDialect
            {
                return $this->inner->dialect();
            }

            public function supports(ServerCapability $capability): bool
            {
                return $this->inner->supports($capability);
            }

            public function getServerVersion(): string
            {
                return $this->inner->getServerVersion();
            }

            public function execute(string $sql, array $params = []): QueryResult
            {
                return $this->inner->execute($sql, $params);
            }

            public function query(string $sql): QueryResult
            {
                return $this->inner->query($sql);
            }

            public function lastInsertId(): string
            {
                return $this->inner->lastInsertId();
            }
        };
        $engine = new SyncEngine($opaque);

        try {
            $engine->execute($engine->buildPlan(self::replaceKeyWithCode()), allowDestructive: true);
            self::fail('a second BEGIN fails on SQLite');
        } catch (\PDOException) {
        }

        self::assertTrue($pdo->inTransaction(), 'the caller\'s transaction is still open');
        self::assertSame(3, self::rowCount($pdo));
        $pdo->rollBack();
    }

    /**
     * Review, orm#145: BEGIN ran, then the slow-query log after it threw, and
     * SyncEngine took the transaction for not opened: the held connection
     * kept an abandoned transaction.
     */
    /** @return iterable<string, array{bool}> */
    public static function connections(): iterable
    {
        yield 'held connection' => [true];
        yield 'SqliteAdapter, the one OrmManager gives SyncEngine' => [false];
    }

    #[Test]
    #[DataProvider('connections')]
    public function a_begin_whose_log_threw_is_still_rolled_back(bool $held): void
    {
        $pdo = self::itemsWithDuplicateCodes();
        $sqlite = new SqliteAdapter('sqlite::memory:');
        if (!$held) {
            $pdo = $sqlite->getPdo();
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, title TEXT, code TEXT)');
            $pdo->exec('CREATE UNIQUE INDEX "idx_items_key" ON "items" ("title")');
            $pdo->exec("INSERT INTO items VALUES (1, 'a', 'x'), (2, 'b', 'x')");
        }
        $threshold = new \ReflectionProperty(SlowQueryLog::class, 'thresholdMs');
        $slot = new \ReflectionProperty(StaticLoggerBridge::class, 'logger');
        $savedLogger = $slot->getValue();
        $savedThreshold = $threshold->getValue();
        $threshold->setValue(null, 0.000001);
        StaticLoggerBridge::set(new class implements LoggerInterface {
            public function warning(string $message, array $context = []): void
            {
                if (($context['sql'] ?? null) === 'BEGIN') {
                    throw new \RuntimeException('the log is down');
                }
            }

            public function error(string $message, array $context = []): void {}

            public function critical(string $message, array $context = []): void {}

            public function info(string $message, array $context = []): void {}

            public function notice(string $message, array $context = []): void {}

            public function debug(string $message, array $context = []): void {}
        });
        try {
            $engine = new SyncEngine($held ? new SingleConnectionAdapter($pdo, '3.41.0') : $sqlite);
            try {
                $engine->execute($engine->buildPlan(self::replaceKeyWithCode()), allowDestructive: true);
                self::fail('the log threw');
            } catch (\RuntimeException $e) {
                self::assertSame('the log is down', $e->getMessage());
            }
        } finally {
            $threshold->setValue(null, $savedThreshold);
            $slot->setValue(null, $savedLogger);
        }

        self::assertFalse($pdo->inTransaction(), 'no abandoned transaction on the held connection');
        self::assertSame('CREATE UNIQUE INDEX "idx_items_key" ON "items" ("title")', self::indexSql($pdo));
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

    private static function rowCount(\PDO $pdo): int
    {
        $statement = $pdo->query('SELECT COUNT(*) FROM items');

        return $statement === false ? -1 : (int) $statement->fetchColumn();
    }

    private static function indexSql(\PDO $pdo): string
    {
        $statement = $pdo->query("SELECT sql FROM sqlite_master WHERE name = 'idx_items_key'");
        $sql = $statement === false ? false : $statement->fetchColumn();

        return is_string($sql) ? $sql : '';
    }
}
