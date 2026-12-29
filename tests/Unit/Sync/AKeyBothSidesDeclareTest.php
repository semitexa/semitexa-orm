<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Application\Service\Schema\SqliteSchemaComparator;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Tests\Fixture\Schema\ShelfAuthorModel;
use Semitexa\Orm\Tests\Fixture\Schema\ShelfBookModel;

/**
 * Author::$books says nothing of ON DELETE, which is RESTRICT, and Book::$author says CASCADE. A new table of SQLite
 * got a key from each side: the order of the models decided which one won, and every later sync found the other to add
 * (tk-orm-shared-column-ledger-misses-two-disagreements).
 */
final class AKeyBothSidesDeclareTest extends TestCase
{
    #[Test]
    public function a_new_table_of_sqlite_has_one_key_and_the_next_sync_has_nothing_to_do(): void
    {
        $discovery = self::createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn([ShelfAuthorModel::class, ShelfBookModel::class]);
        $schema = (new SchemaCollector(classDiscovery: $discovery, driver: 'sqlite'))->collect();
        $database = new SqliteAdapter('sqlite::memory:');
        $plan = static fn (): array => (new SyncEngine($database))->buildPlan((new SqliteSchemaComparator($database))->compare($schema))->getOperations();

        $made = $plan();
        self::assertCount(2, $made, 'two tables');
        array_walk($made, static fn (DdlOperation $operation) => $database->execute($operation->sql));

        self::assertSame([['author_id', 'CASCADE']], array_map(
            static fn (array $key): array => [$key['from'], $key['on_delete']],
            $database->execute('PRAGMA foreign_key_list(shelf_books)')->rows,
        ));
        self::assertSame([], $plan());

        $database->execute('INSERT INTO shelf_authors (id) VALUES (1)');
        $database->execute("INSERT INTO shelf_books (id, author_id) VALUES ('a', 1)");
        $database->execute('DELETE FROM shelf_authors');
        self::assertSame([['books' => 0]], $database->execute('SELECT COUNT(*) AS books FROM shelf_books')->rows, 'the books go with their author');
    }
}
