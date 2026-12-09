<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Persistence;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\Mapping\MapperRegistry;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Exception\RowNotFoundException;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Fixture\Metadata\ValidCategoryResourceModel;
use Semitexa\Orm\Tests\Fixture\Persistence\KeyOnly;
use Semitexa\Orm\Tests\Fixture\Persistence\KeyOnlyMapper;
use Semitexa\Orm\Tests\Fixture\Persistence\KeyOnlyResourceModel;
use Semitexa\Orm\Tests\Fixture\Persistence\PersistableCategoryDomainModel;
use Semitexa\Orm\Tests\Fixture\Persistence\PersistableCategoryMapper;
use Semitexa\Orm\Tests\Support\RequiresDatabase;

/**
 * REGRESSION (tk-orm-update-delete-of-gone-row-reports-success). update() and
 * delete() of an aggregate with no #[Version] ran their statement, matched no
 * row and returned as if they had written: a save of a row another request
 * had deleted was lost without a word. They now throw RowNotFoundException, a
 * StaleAggregateException, so a caller that already handles a stale write
 * handles this too. An update that writes the stored values matched a row
 * and is no miss, on MySQL too (ATTR_FOUND_ROWS).
 */
final class WriteOfAGoneRowTest extends TestCase
{
    use RequiresDatabase;

    private ?OrmManager $orm = null;

    /** The table this test created, and so may drop. */
    private ?string $table = null;

    /** @return iterable<string, array{string}> */
    public static function drivers(): iterable
    {
        yield 'sqlite' => ['sqlite'];
        yield 'mysql' => ['mysql'];
    }

    protected function tearDown(): void
    {
        if ($this->orm !== null) {
            try {
                if ($this->table !== null) {
                    $this->orm->getAdapter()->execute('DROP TABLE ' . $this->table);
                }
            } finally {
                $this->orm->shutdown();
            }
        }
    }

    #[Test]
    #[DataProvider('drivers')]
    public function a_write_of_a_row_that_is_gone_says_so(string $driver): void
    {
        $engine = $this->ownTheTable($driver)->getAggregateWriteEngine();
        $registry = new MapperRegistry();
        $registry->build(mapperClasses: [PersistableCategoryMapper::class], domainModelClasses: [PersistableCategoryDomainModel::class]);

        $saved = $engine->insert(new PersistableCategoryDomainModel('', 'Tools'), ValidCategoryResourceModel::class, $registry);
        self::assertInstanceOf(PersistableCategoryDomainModel::class, $saved);
        self::assertNotSame('', $saved->id);

        // The stored values again: a row matched, nothing changed, no miss.
        $engine->update(new PersistableCategoryDomainModel($saved->id, 'Tools'), ValidCategoryResourceModel::class, $registry);

        $engine->delete($saved, ValidCategoryResourceModel::class, $registry);

        foreach (['update' => 'No row to update in categories', 'delete' => 'No row to delete in categories'] as $write => $message) {
            try {
                $write === 'update'
                    ? $engine->update(new PersistableCategoryDomainModel($saved->id, 'Renamed'), ValidCategoryResourceModel::class, $registry)
                    : $engine->delete($saved, ValidCategoryResourceModel::class, $registry);
                self::fail("{$write} of a deleted row must throw");
            } catch (RowNotFoundException $e) {
                self::assertInstanceOf(StaleAggregateException::class, $e, 'caught wherever a stale write is');
                self::assertStringContainsString($message, $e->getMessage());
                self::assertStringContainsString($saved->id, $e->getMessage());
            }
        }

        $count = $this->orm?->getAdapter()->query('SELECT COUNT(*) AS n FROM categories')->rows[0]['n'] ?? null;
        self::assertIsNumeric($count);
        self::assertSame(0, (int) $count, 'the failed update wrote nothing back');
    }

    #[Test]
    #[DataProvider('drivers')]
    public function an_update_with_no_column_to_write_still_needs_its_row(string $driver): void
    {
        $orm = $this->ownTheTable($driver, 'key_only_tags', 'CREATE TABLE key_only_tags (id VARCHAR(36) PRIMARY KEY)');
        $engine = $orm->getAggregateWriteEngine();
        $registry = new MapperRegistry();
        $registry->build(mapperClasses: [KeyOnlyMapper::class], domainModelClasses: [KeyOnly::class]);

        $saved = $engine->insert(new KeyOnly(''), KeyOnlyResourceModel::class, $registry);
        self::assertInstanceOf(KeyOnly::class, $saved);
        $engine->update($saved, KeyOnlyResourceModel::class, $registry);

        $this->expectException(RowNotFoundException::class);
        $this->expectExceptionMessage('No row to update in key_only_tags');
        $engine->update(new KeyOnly('00000000-0000-7000-8000-000000000000'), KeyOnlyResourceModel::class, $registry);
    }

    private function ownTheTable(string $driver, string $table = 'categories', ?string $create = null): OrmManager
    {
        $this->orm = $driver === 'sqlite'
            ? new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true))
            : self::mysqlOrm('the matched-rows count on MySQL needs ATTR_FOUND_ROWS');
        // CREATE without IF NOT EXISTS: a categories table that is not this
        // test's fails it instead of being written to or dropped.
        $this->orm->getAdapter()->execute($create ?? 'CREATE TABLE categories (id VARCHAR(36) PRIMARY KEY, name VARCHAR(255) NOT NULL)');
        $this->table = $table;

        return $this->orm;
    }
}
