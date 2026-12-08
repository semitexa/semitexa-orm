<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Query;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelHydrator;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelRelationLoader;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Metadata\ColumnRef;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\DeleteQuery;
use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\Query\ResourceModelQuery;
use Semitexa\Orm\Query\UpdateQuery;

/**
 * where() with a null value bound `= NULL`, which matches no row: a delete by
 * parent_id = null removed 0 of 2 NULL rows, silently. Every operator with
 * null is now refused, naming whereNull()/whereNotNull(), which do match them.
 * Two rows have no parent, one has one.
 */
final class WhereNullValueTest extends TestCase
{
    private const OPERATORS = ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE'];

    private DatabaseAdapterInterface $adapter;

    protected function setUp(): void
    {
        $this->adapter = (new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true)))->getAdapter();
        $this->adapter->execute('CREATE TABLE where_null_probe (id INTEGER PRIMARY KEY, parent_id INTEGER NULL, label TEXT NOT NULL)');
        $this->adapter->execute("INSERT INTO where_null_probe (id, parent_id, label) VALUES (1, NULL, 'a'), (2, NULL, 'b'), (3, 7, 'c')");
    }

    #[Test]
    public function a_delete_or_update_with_a_null_value_is_refused_and_nothing_changes(): void
    {
        foreach (self::OPERATORS as $operator) {
            foreach ([false, true] as $or) {
                foreach (['delete', 'update'] as $kind) {
                    $query = $kind === 'delete' ? new DeleteQuery('where_null_probe', $this->adapter) : new UpdateQuery('where_null_probe', $this->adapter);
                    try {
                        $query->where('label', '=', 'z');
                        $or ? $query->orWhere('parent_id', $operator, null) : $query->where('parent_id', $operator, null);
                        $query instanceof DeleteQuery ? $query->executeWhere() : $query->executeWhere(['label' => 'x']);
                        self::fail("{$kind}: where('parent_id', '{$operator}', null) was accepted.");
                    } catch (\InvalidArgumentException $e) {
                        self::assertStringContainsString('where() on parent_id compares with null, which matches no row: use whereNull() or whereNotNull()', $e->getMessage());
                    }
                }
            }
        }

        self::assertSame([[1, 'a'], [2, 'b'], [3, 'c']], $this->rows());
    }

    #[Test]
    public function delete_execute_by_a_null_value_is_refused(): void
    {
        // execute($column, $value) is where($column, '=', $value) on a clone.
        try {
            (new DeleteQuery('where_null_probe', $this->adapter))->execute('parent_id', null);
            self::fail('execute(parent_id, null) was accepted.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('where() on parent_id compares with null', $e->getMessage());
        }
        self::assertCount(3, $this->rows());
    }

    #[Test]
    public function where_null_does_what_equals_null_never_did(): void
    {
        self::assertSame(2, (new DeleteQuery('where_null_probe', $this->adapter))->whereNull('parent_id')->executeWhere());
        self::assertSame([[3, 'c']], $this->rows());
    }

    #[Test]
    public function a_refused_null_leaves_the_builder_as_it_was(): void
    {
        $query = new DeleteQuery('where_null_probe', $this->adapter);
        try {
            $query->where('parent_id', '=', null);
        } catch (\InvalidArgumentException) {
        }

        self::assertSame(1, $query->where('id', '=', 3)->executeWhere());
        self::assertCount(2, $this->rows());
    }

    #[Test]
    public function a_resource_query_with_a_null_value_is_refused(): void
    {
        $parent = ColumnRef::for(WhereNullProbeResource::class, 'parentId');
        foreach (Operator::cases() as $operator) {
            foreach ([false, true] as $or) {
                $query = $this->query();
                try {
                    $or ? $query->orWhere($parent, $operator, null) : $query->where($parent, $operator, null);
                    self::fail("where(parentId, {$operator->value}, null) was accepted.");
                } catch (\InvalidArgumentException $e) {
                    self::assertStringContainsString('where() on parentId compares with null, which matches no row: use whereNull() or whereNotNull()', $e->getMessage());
                }
            }
        }

        self::assertSame(2, $this->query()->whereNull($parent)->count());
        self::assertSame(1, $this->query()->whereNotNull($parent)->count());
    }

    /** @return list<array{int, string}> */
    private function rows(): array
    {
        return array_map(static fn (array $r): array => [(int) $r['id'], (string) $r['label']], $this->adapter->query('SELECT id, label FROM where_null_probe ORDER BY id')->rows);
    }

    private function query(): ResourceModelQuery
    {
        $hydrator = new ResourceModelHydrator();

        return new ResourceModelQuery(WhereNullProbeResource::class, $this->adapter, $hydrator, new ResourceModelRelationLoader($this->adapter, $hydrator));
    }
}

#[FromTable(name: 'where_null_probe')]
final readonly class WhereNullProbeResource
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: MySqlType::Int, nullable: true, name: 'parent_id')]
        public ?int $parentId,
        #[Column(type: MySqlType::Varchar, length: 32)]
        public string $label,
    ) {
    }
}
