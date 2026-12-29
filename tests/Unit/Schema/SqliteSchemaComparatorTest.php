<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Adapter\SqliteType;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Orm\Domain\Enum\ForeignKeyAction;
use Semitexa\Orm\Domain\Model\ForeignKeyDefinition;
use Semitexa\Orm\Domain\Model\IndexDefinition;
use Semitexa\Orm\Application\Service\Schema\SqliteSchemaComparator;
use Semitexa\Orm\Domain\Model\TableDefinition;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Fixture\Hydration\FakeDatabaseAdapter;

final class SqliteSchemaComparatorTest extends TestCase
{
    #[Test]
    public function skips_separate_add_fk_diffs_for_new_tables(): void
    {
        $adapter = new FakeDatabaseAdapter([
            "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name" => [],
            "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'" => [],
        ]);

        $posts = new TableDefinition('posts');
        $posts->addColumn(new ColumnDefinition(
            name: 'id',
            type: SqliteType::Varchar,
            phpType: 'string',
            isPrimaryKey: true,
            pkStrategy: 'uuid',
        ));
        $posts->addColumn(new ColumnDefinition(
            name: 'author_id',
            type: SqliteType::Varchar,
            phpType: 'string',
        ));
        $posts->addForeignKey(new ForeignKeyDefinition(
            table: 'posts',
            column: 'author_id',
            referencedTable: 'authors',
            referencedColumn: 'id',
            onDelete: ForeignKeyAction::Cascade,
            onUpdate: ForeignKeyAction::Cascade,
        ));

        $diff = (new SqliteSchemaComparator($adapter))->compare([
            'posts' => $posts,
        ]);

        $this->assertCount(1, $diff->getCreateTables());
        $this->assertSame([], $diff->getAddForeignKeys());
    }

    #[Test]
    public function drops_composite_indexes_that_only_happen_to_include_fk_columns(): void
    {
        $adapter = new FakeDatabaseAdapter([
            "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name" => [
                ['name' => 'posts'],
            ],
            'PRAGMA table_info("posts")' => [
                ['name' => 'id', 'type' => 'TEXT', 'notnull' => 1, 'dflt_value' => null, 'pk' => 1],
                ['name' => 'author_id', 'type' => 'TEXT', 'notnull' => 1, 'dflt_value' => null, 'pk' => 0],
                ['name' => 'slug', 'type' => 'TEXT', 'notnull' => 1, 'dflt_value' => null, 'pk' => 0],
            ],
            'PRAGMA index_list("posts")' => [
                ['name' => 'idx_posts_author_id_slug', 'unique' => 0],
            ],
            'PRAGMA index_info("idx_posts_author_id_slug")' => [
                ['name' => 'author_id'],
                ['name' => 'slug'],
            ],
            "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'" => [
                ['name' => 'posts'],
            ],
            'PRAGMA foreign_key_list("posts")' => [
                [
                    'from' => 'author_id',
                    'table' => 'authors',
                    'to' => 'id',
                    'on_delete' => 'CASCADE',
                    'on_update' => 'CASCADE',
                ],
            ],
        ]);

        $posts = new TableDefinition('posts');
        $posts->addColumn(new ColumnDefinition(
            name: 'id',
            type: SqliteType::Varchar,
            phpType: 'string',
            isPrimaryKey: true,
            pkStrategy: 'uuid',
        ));
        $posts->addColumn(new ColumnDefinition(
            name: 'author_id',
            type: SqliteType::Varchar,
            phpType: 'string',
        ));
        $posts->addColumn(new ColumnDefinition(
            name: 'slug',
            type: SqliteType::Varchar,
            phpType: 'string',
        ));
        $posts->addForeignKey(new ForeignKeyDefinition(
            table: 'posts',
            column: 'author_id',
            referencedTable: 'authors',
            referencedColumn: 'id',
            onDelete: ForeignKeyAction::Cascade,
            onUpdate: ForeignKeyAction::Cascade,
        ));

        $diff = (new SqliteSchemaComparator($adapter))->compare([
            'posts' => $posts,
        ]);

        $this->assertSame(['posts' => ['idx_posts_author_id_slug']], $diff->getDropIndexes());
    }

    /** Nothing there refuses the drop, so one index is left and not two of the same column. On MySQL the key's index stays. */
    #[Test]
    public function the_index_of_a_key_s_column_gets_its_declared_name(): void
    {
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $orm->getAdapter()->execute('CREATE TABLE posts (id TEXT NOT NULL PRIMARY KEY, author_id TEXT NOT NULL REFERENCES posts (id))');
        $orm->getAdapter()->execute('CREATE INDEX by_hand ON posts (author_id)');
        $posts = new TableDefinition('posts');
        $posts->addColumn(new ColumnDefinition(name: 'id', type: SqliteType::Text, phpType: 'string', isPrimaryKey: true, pkStrategy: 'uuid'));
        $posts->addColumn(new ColumnDefinition(name: 'author_id', type: SqliteType::Text, phpType: 'string'));
        $posts->addIndex(new IndexDefinition(['author_id'], false, 'idx_author'));

        $diff = (new SqliteSchemaComparator($orm->getAdapter()))->compare(['posts' => $posts]);

        self::assertSame(['posts' => ['by_hand']], $diff->getDropIndexes());
        self::assertSame(['idx_author'], array_column($diff->getAddIndexes()['posts'] ?? [], 'name'));
    }

    #[Test]
    public function treats_all_positive_pk_ordinals_as_primary_key_membership(): void
    {
        $adapter = new FakeDatabaseAdapter([
            "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name" => [
                ['name' => 'memberships'],
            ],
            'PRAGMA table_info("memberships")' => [
                ['name' => 'tenant_id', 'type' => 'TEXT', 'notnull' => 0, 'dflt_value' => null, 'pk' => 1],
                ['name' => 'user_id', 'type' => 'TEXT', 'notnull' => 0, 'dflt_value' => null, 'pk' => 2],
            ],
            'PRAGMA index_list("memberships")' => [],
            "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'" => [
                ['name' => 'memberships'],
            ],
            'PRAGMA foreign_key_list("memberships")' => [],
        ]);

        $table = new TableDefinition('memberships');
        $table->addColumn(new ColumnDefinition(
            name: 'tenant_id',
            type: SqliteType::Varchar,
            phpType: 'string',
            isPrimaryKey: true,
            pkStrategy: 'uuid',
        ));
        $table->addColumn(new ColumnDefinition(
            name: 'user_id',
            type: SqliteType::Varchar,
            phpType: 'string',
            isPrimaryKey: true,
            pkStrategy: 'uuid',
        ));

        $diff = (new SqliteSchemaComparator($adapter))->compare([
            'memberships' => $table,
        ]);

        $this->assertSame([], $diff->getAlterColumns());
    }

    /** Nothing can drop it on SQLite but a new table: a sync that wanted to would be refused every time. */
    #[Test]
    public function the_key_of_a_table_that_is_left_alone_is_left_too(): void
    {
        $adapter = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true))->getAdapter();
        $adapter->execute('CREATE TABLE image (id INTEGER PRIMARY KEY)');
        $adapter->execute('CREATE TABLE left_alone (id INTEGER PRIMARY KEY, image_id INTEGER REFERENCES image (id))');
        $drops = static fn (string ...$ignored): array => array_column((new SqliteSchemaComparator($adapter, $ignored))->compare([])->getDropForeignKeys(), 'table');

        self::assertSame([['left_alone'], []], [$drops(), $drops('left_alone')]);
    }
}
