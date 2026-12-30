<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\QueryResult;
use Semitexa\Orm\Adapter\ServerCapability;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Adapter\SqliteType;
use Semitexa\Orm\Application\Service\Schema\SqliteSchemaComparator;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Orm\Domain\Model\TableDefinition;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Application\Service\Transaction\SingleConnectionAdapter;
use Semitexa\Orm\Domain\Model\DbIndexState;
use Semitexa\Orm\Domain\Model\IndexDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;
use Semitexa\Orm\Exception\InvalidIndexDeclarationException;
use Semitexa\Orm\Tests\Unit\Schema\FkAwareComparatorStub;

/**
 * A unique index recreated under its name with every column it had and more
 * (a key that gains owner_id) loses no data and cannot fail: every row unique
 * under the narrower key is unique under the wider one. Sync plans it as safe,
 * so a plain update applies it; anything else about an index stays destructive.
 */
final class UniqueIndexWideningTest extends TestCase
{
    #[Test]
    public function a_unique_key_that_gains_columns_is_marked_widened(): void
    {
        $diff = self::compare(
            new IndexDefinition(['tenant_id', 'owner_id', 'kind', 'title_key'], true, 'uniq_node'),
            new DbIndexState('uniq_node', ['tenant_id', 'kind', 'title_key'], true),
        );

        self::assertSame(['nodes' => ['uniq_node']], $diff->getDropIndexes());
        self::assertTrue($diff->isUniqueIndexWidened('nodes', 'uniq_node'));
    }

    #[Test]
    public function narrowing_a_unique_key_or_making_an_index_unique_is_not(): void
    {
        $cases = [
            'a narrower key can be violated by rows already there' => [
                new IndexDefinition(['tenant_id', 'kind'], true, 'uniq_node'),
                new DbIndexState('uniq_node', ['tenant_id', 'kind', 'title_key'], true),
            ],
            'a new uniqueness can be violated' => [
                new IndexDefinition(['tenant_id', 'owner_id', 'kind'], true, 'uniq_node'),
                new DbIndexState('uniq_node', ['tenant_id', 'kind'], false),
            ],
            'a column dropped from the key' => [
                new IndexDefinition(['tenant_id', 'owner_id'], true, 'uniq_node'),
                new DbIndexState('uniq_node', ['tenant_id', 'kind'], true),
            ],
        ];
        foreach ($cases as $why => [$code, $db]) {
            $diff = self::compare($code, $db);
            // The index is replaced, so the mark's absence is the decision, not an empty diff.
            self::assertSame(['nodes' => ['uniq_node']], $diff->getDropIndexes(), $why);
            self::assertEquals(['nodes' => [['index' => $code, 'name' => 'uniq_node']]], $diff->getAddIndexes(), $why);
            self::assertFalse($diff->isUniqueIndexWidened('nodes', 'uniq_node'), $why);
        }
    }

    /**
     * A unique index may be the parent key of a foreign key this ORM did not
     * declare: a wider index no longer serves it (SQLite wants the exact
     * columns), so widening it stays destructive (CodeRabbit, orm#153).
     */
    #[Test]
    public function a_key_a_foreign_key_points_at_is_not_widened_safely(): void
    {
        $diff = new SchemaDiff();
        (new FkAwareComparatorStub([], ['nodes.title_key' => true]))->runCompareIndexes(
            'nodes',
            [new IndexDefinition(['title_key', 'owner_id'], true, 'uniq_node')],
            [new DbIndexState('uniq_node', ['title_key'], true)],
            $diff,
        );

        self::assertSame(['nodes' => ['uniq_node']], $diff->getDropIndexes());
        self::assertFalse($diff->isUniqueIndexWidened('nodes', 'uniq_node'));
    }

    /**
     * An index a foreign key of this table rests on: MySQL refuses to drop it
     * (1553) unless another index is led by the key's columns, so the plan
     * cannot call it safe (review, orm#153).
     */
    #[Test]
    public function a_key_a_foreign_key_of_its_own_table_rests_on_is_not_widened_safely(): void
    {
        $diff = new SchemaDiff();
        (new FkAwareComparatorStub(['nodes.uniq_node' => true]))->runCompareIndexes(
            'nodes',
            [new IndexDefinition(['tenant_id', 'owner_id'], true, 'uniq_node')],
            [new DbIndexState('uniq_node', ['owner_id'], true)],
            $diff,
        );

        self::assertSame(['nodes' => ['uniq_node']], $diff->getDropIndexes());
        self::assertFalse($diff->isUniqueIndexWidened('nodes', 'uniq_node'));
    }

    /**
     * A second code index with the old structure of a widened one is a new
     * index, not a rename of it: the widened one is dropped once (review, orm#153).
     */
    #[Test]
    public function an_index_claimed_by_its_name_is_never_also_renamed(): void
    {
        $diff = new SchemaDiff();
        $wide = new IndexDefinition(['a', 'b'], true, 'uniq_node');
        $narrow = new IndexDefinition(['a'], true, 'uniq_node_a');
        (new FkAwareComparatorStub([]))->runCompareIndexes('nodes', [$narrow, $wide], [new DbIndexState('uniq_node', ['a'], true)], $diff);

        self::assertSame(['nodes' => ['uniq_node']], $diff->getDropIndexes());
        self::assertEquals(
            ['nodes' => [['index' => $narrow, 'name' => 'uniq_node_a'], ['index' => $wide, 'name' => 'uniq_node']]],
            $diff->getAddIndexes(),
        );
        self::assertTrue($diff->isUniqueIndexWidened('nodes', 'uniq_node'));
    }

    #[Test]
    public function a_reordered_key_that_gains_nothing_is_not_widened(): void
    {
        $diff = self::compare(
            new IndexDefinition(['b', 'a'], true, 'uniq_node'),
            new DbIndexState('uniq_node', ['a', 'b'], true),
        );

        self::assertSame(['nodes' => ['uniq_node']], $diff->getDropIndexes());
        self::assertFalse($diff->isUniqueIndexWidened('nodes', 'uniq_node'));
    }

    /**
     * SQLite lists two foreign keys on one column as two rows; the comparator
     * keeps one per child column, so the parent key of the other must be
     * noted before that (CodeRabbit, orm#153). A real database, not a stub.
     */
    /** CodeRabbit, orm#153: SQLite matches REFERENCES NODES(TITLE_KEY) to nodes.title_key. */
    #[Test]
    public function a_sqlite_reference_in_another_case_is_still_seen(): void
    {
        $adapter = new SqliteAdapter('sqlite::memory:');
        $adapter->execute('CREATE TABLE nodes (id TEXT PRIMARY KEY, title_key TEXT NOT NULL, owner_id TEXT NOT NULL DEFAULT \'\')');
        $adapter->execute('CREATE UNIQUE INDEX uniq_node ON nodes (title_key)');
        $adapter->execute('CREATE TABLE child (id TEXT PRIMARY KEY, ref TEXT REFERENCES NODES(TITLE_KEY))');

        $diff = (new SqliteSchemaComparator($adapter))->compare(['nodes' => self::widenedNodes()]);

        self::assertSame(['uniq_node'], $diff->getDropIndexes()['nodes'] ?? null);
        self::assertFalse($diff->isUniqueIndexWidened('nodes', 'uniq_node'));
    }

    #[Test]
    public function every_parent_key_a_sqlite_column_points_at_is_seen(): void
    {
        $adapter = new SqliteAdapter('sqlite::memory:');
        $adapter->execute('CREATE TABLE nodes (id TEXT PRIMARY KEY, title_key TEXT NOT NULL, owner_id TEXT NOT NULL DEFAULT \'\')');
        $adapter->execute('CREATE UNIQUE INDEX uniq_node ON nodes (title_key)');
        $adapter->execute('CREATE TABLE other (id TEXT PRIMARY KEY, title_key TEXT NOT NULL)');
        $adapter->execute('CREATE UNIQUE INDEX uniq_other ON other (title_key)');
        $adapter->execute('CREATE TABLE child (id TEXT PRIMARY KEY, ref TEXT REFERENCES other(title_key) REFERENCES nodes(title_key))');

        $diff = (new SqliteSchemaComparator($adapter))->compare(['nodes' => self::widenedNodes()]);

        self::assertSame(['uniq_node'], $diff->getDropIndexes()['nodes'] ?? null);
        self::assertFalse($diff->isUniqueIndexWidened('nodes', 'uniq_node'), 'child.ref points at nodes.title_key too');
    }

    #[Test]
    public function sync_plans_a_widened_key_as_safe_and_any_other_recreation_as_destructive(): void
    {
        $widened = self::compare(
            new IndexDefinition(['tenant_id', 'owner_id', 'title_key'], true, 'uniq_node'),
            new DbIndexState('uniq_node', ['tenant_id', 'title_key'], true),
        );
        $narrowed = self::compare(
            new IndexDefinition(['tenant_id'], true, 'uniq_node'),
            new DbIndexState('uniq_node', ['tenant_id', 'title_key'], true),
        );

        $mysql = new SyncEngine(self::mysql());
        // One combined ALTER on MySQL: drop and re-add in one statement.
        self::assertSame(
            [['DropIndex', false, 'ALTER TABLE `nodes` DROP INDEX `uniq_node`, ADD UNIQUE INDEX `uniq_node` (`tenant_id`, `owner_id`, `title_key`)']],
            self::operations($mysql->buildPlan($widened)->getOperations()),
        );
        self::assertSame(
            [['DropIndex', true, 'ALTER TABLE `nodes` DROP INDEX `uniq_node`, ADD UNIQUE INDEX `uniq_node` (`tenant_id`)']],
            self::operations($mysql->buildPlan($narrowed)->getOperations()),
        );

        // SQLite: DROP, then CREATE.
        $sqlite = new SyncEngine(new SingleConnectionAdapter(new \PDO('sqlite::memory:'), '3.40'));
        self::assertSame(
            [
                ['DropIndex', false, 'DROP INDEX "uniq_node"'],
                ['AddIndex', false, 'CREATE UNIQUE INDEX "uniq_node" ON "nodes" ("tenant_id", "owner_id", "title_key")'],
            ],
            self::operations($sqlite->buildPlan($widened)->getOperations()),
        );
        self::assertSame(
            [
                ['DropIndex', true, 'DROP INDEX "uniq_node"'],
                // verify:accept-test-change held back with its DROP: alone it found the name taken and stopped the sync
                ['AddIndex', true, 'CREATE UNIQUE INDEX "uniq_node" ON "nodes" ("tenant_id")'],
            ],
            self::operations($sqlite->buildPlan($narrowed)->getOperations()),
        );
    }

    /** Such an index let rows outside its WHERE repeat, so the wider key may be refused: not a safe step of a deploy. */
    #[Test]
    public function a_partial_index_is_not_widened_but_replaced(): void
    {
        $code = new IndexDefinition(['tenant_id', 'title_key'], true, 'uniq_node');

        self::assertTrue(self::compare($code, new DbIndexState('uniq_node', ['title_key'], true))->isUniqueIndexWidened('nodes', 'uniq_node'));
        $diff = self::compare($code, new DbIndexState('uniq_node', ['title_key'], true, partial: true));
        self::assertSame(['nodes' => ['uniq_node']], $diff->getDropIndexes());
        self::assertFalse($diff->isUniqueIndexWidened('nodes', 'uniq_node'));
    }

    /** Dropped and made under two spellings, the CREATE of a sync that may drop nothing found the name taken, on MySQL too. */
    #[Test]
    public function an_index_whose_name_or_columns_are_written_in_other_letters_is_the_same_one(): void
    {
        $there = new DbIndexState('UNIQ_node', ['Tenant_id', 'title_key'], true);
        self::assertTrue(self::compare(new IndexDefinition(['tenant_id', 'title_key'], true, 'uniq_node'), $there)->isEmpty());

        $changed = self::compare(new IndexDefinition(['title_key'], true, 'uniq_node'), $there);
        self::assertSame(
            [['DropIndex', true, 'ALTER TABLE `nodes` DROP INDEX `UNIQ_node`, ADD UNIQUE INDEX `UNIQ_node` (`title_key`)']],
            self::operations((new SyncEngine(self::mysql()))->buildPlan($changed)->getOperations()),
        );
        $wider = self::compare(new IndexDefinition(['TENANT_ID', 'title_key', 'owner_id'], true, 'uniq_node'), $there);
        self::assertTrue($wider->isUniqueIndexWidened('nodes', 'UNIQ_node'));

        // An index named by the framework keeps the name it has; one that another declares is not taken for it.
        $older = new DbIndexState('UNIQ_Older', ['title_key'], true);
        $diff = new SchemaDiff();
        $comparator = new FkAwareComparatorStub([]);
        $comparator->runCompareIndexes('nodes', [new IndexDefinition(['title_key'], true, 'uniq_nodes_title_key', namedByUs: true)], [$older], $diff);
        self::assertTrue($diff->isEmpty());
        $comparator->runCompareIndexes('nodes', [new IndexDefinition(['title_key'], true, 'uniq_node'), new IndexDefinition(['title_key'], true, 'Uniq_older')], [$older], $diff);
        self::assertSame([], $diff->getDropIndexes());
        self::assertSame(['uniq_node'], array_column($diff->getAddIndexes()['nodes'], 'name'));
    }

    /** Two that are declared were both taken for the one that is there: SQLite stopped at the second DROP of it (review, orm#173). */
    #[Test]
    public function an_index_that_is_there_stands_for_one_declared(): void
    {
        [$one, $two] = [new IndexDefinition(['a'], false, 'idx_one'), new IndexDefinition(['a'], false, 'idx_two')];
        $ours = new IndexDefinition(['a'], false, 'idx_nodes_a', namedByUs: true);
        $there = static fn (string ...$names): array => array_map(static fn (string $name): DbIndexState => new DbIndexState($name, ['A'], false), $names);
        $changes = static function (array $declared, array $there): array {
            $diff = new SchemaDiff();
            (new FkAwareComparatorStub([]))->runCompareIndexes('nodes', $declared, $there, $diff);

            return [$diff->getDropIndexes()['nodes'] ?? [], array_column($diff->getAddIndexes()['nodes'] ?? [], 'name')];
        };

        self::assertSame([['old_idx'], ['idx_one', 'idx_two']], $changes([$one, $two], $there('old_idx')));
        self::assertSame([['old_idx', 'older_idx'], ['idx_one', 'idx_two']], $changes([$one, $two], $there('old_idx', 'older_idx')));
        self::assertSame([[], ['idx_two']], $changes([$ours, $two], $there('old_idx')), 'the framework\'s own keeps the one that is there, and the other is made');
        self::assertSame([[], []], $changes([$ours, $two], $there('old_idx', 'idx_two')), 'so the next sync has nothing to do');
        // One that is made anew under its own name needs no other, and leaves it to the next.
        self::assertSame([['idx_one'], ['idx_one']], $changes([$one, $ours], [new DbIndexState('idx_one', ['b'], false), ...$there('old_idx')]));
    }

    /** A name may have a comma in it: joined by one, the index of the column "a,b" read as that of a and b, and was left as it is. */
    #[Test]
    public function an_index_of_a_column_with_a_comma_in_its_name_is_not_that_of_two(): void
    {
        $both = new IndexDefinition(['a', 'b'], true, 'uniq_ab');

        self::assertSame(['nodes' => ['uniq_ab']], self::compare($both, new DbIndexState('uniq_ab', ['a,b'], true))->getDropIndexes());
        self::assertSame(['uniq_ab'], array_column(self::compare($both, new DbIndexState('uniq_other', ['a,b'], true))->getAddIndexes()['nodes'] ?? [], 'name'));
        self::assertTrue(self::compare($both, new DbIndexState('uniq_ab', ['A', 'b'], true))->isEmpty());
    }

    /** The database has one name for both, so the second would take the place of the first without a word. */
    #[Test]
    public function two_indexes_of_a_table_whose_names_differ_in_their_letters_alone_are_refused(): void
    {
        $table = new TableDefinition('nodes');
        $table->addIndex(new IndexDefinition(['title_key'], true, 'IDX_title'));
        $table->addIndex(new IndexDefinition(['title_key'], true, 'idx_title'));
        $table->addIndex(new IndexDefinition(['TITLE_key'], true, 'idx_title'));
        self::assertCount(1, $table->getIndexes(), 'the same one twice is one');

        $this->expectException(InvalidIndexDeclarationException::class);
        $this->expectExceptionMessage('"idx_TITLE" is already defined');
        $table->addIndex(new IndexDefinition(['title_key'], false, 'idx_TITLE'));
    }

    private static function compare(IndexDefinition $code, DbIndexState $db): SchemaDiff
    {
        $diff = new SchemaDiff();
        (new FkAwareComparatorStub([]))->runCompareIndexes('nodes', [$code], [$db], $diff);

        return $diff;
    }

    /**
     * @param iterable<\Semitexa\Orm\Domain\Model\DdlOperation> $operations
     * @return list<array{0: string, 1: bool, 2: string}> type, destructive, SQL — in plan order
     */
    private static function operations(iterable $operations): array
    {
        $out = [];
        foreach ($operations as $operation) {
            $out[] = [$operation->type->name, $operation->isDestructive, $operation->sql];
        }

        return $out;
    }

    /** An adapter that does not name its dialect: sync plans MySQL for it. */
    private static function mysql(): DatabaseAdapterInterface
    {
        return new class implements DatabaseAdapterInterface {
            public function supports(ServerCapability $capability): bool
            {
                return true;
            }

            public function getServerVersion(): string
            {
                return '8.0.36';
            }

            public function execute(string $sql, array $params = []): QueryResult
            {
                throw new \LogicException('planning only');
            }

            public function query(string $sql): QueryResult
            {
                throw new \LogicException('planning only');
            }

            public function lastInsertId(): string
            {
                return '';
            }
        };
    }

    private static function widenedNodes(): TableDefinition
    {
        $nodes = new TableDefinition('nodes');
        $nodes->addColumn(new ColumnDefinition(name: 'id', type: SqliteType::Varchar, phpType: 'string', isPrimaryKey: true, pkStrategy: 'manual'));
        $nodes->addColumn(new ColumnDefinition(name: 'title_key', type: SqliteType::Varchar, phpType: 'string'));
        $nodes->addColumn(new ColumnDefinition(name: 'owner_id', type: SqliteType::Varchar, phpType: 'string'));
        $nodes->addIndex(new IndexDefinition(['title_key', 'owner_id'], true, 'uniq_node'));

        return $nodes;
    }
}
