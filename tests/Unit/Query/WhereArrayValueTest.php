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
use Semitexa\Orm\Tests\Fixture\Hydration\FakeDatabaseAdapter;
use Semitexa\Orm\Tests\Fixture\Hydration\HydratableProductResourceModel;

/**
 * where() and orWhere() with an array value bound "Array": where('id', '!=',
 * [1, 2]) matched every row and a delete emptied the table. They now refuse it
 * before any SQL is built; a JSON column still takes an array, encoded.
 */
final class WhereArrayValueTest extends TestCase
{
    private DatabaseAdapterInterface $adapter;

    protected function setUp(): void
    {
        $this->adapter = (new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true)))->getAdapter();
        $this->adapter->execute('CREATE TABLE widget (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
        $this->adapter->execute("INSERT INTO widget (id, label) VALUES (1, 'a'), (2, 'b'), (3, 'c')");
    }

    #[Test]
    public function a_delete_with_an_array_value_is_refused_and_the_table_is_untouched(): void
    {
        foreach (['=', '!='] as $operator) {
            foreach ([false, true] as $or) {
                $query = (new DeleteQuery('widget', $this->adapter))->where('label', '=', 'z');
                try {
                    $or ? $query->orWhere('id', $operator, [1, 2]) : $query->where('id', $operator, [1, 2]);
                    $query->executeWhere();
                    self::fail("where('id', '{$operator}', [1, 2]) was accepted.");
                } catch (\InvalidArgumentException $e) {
                    self::assertStringContainsString('where() on id takes one value, not an array: use whereIn() or whereNotIn()', $e->getMessage());
                }
            }
        }

        self::assertSame(3, $this->widgetRows());
    }

    #[Test]
    public function a_refused_value_leaves_the_builder_as_it_was(): void
    {
        $query = new DeleteQuery('widget', $this->adapter);
        try {
            $query->where('id', '!=', [1, 2]);
        } catch (\InvalidArgumentException) {
        }

        self::assertSame(1, $query->whereIn('id', [1])->executeWhere());
        self::assertSame(2, $this->widgetRows());
    }

    #[Test]
    public function an_update_with_an_array_value_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('where() on id takes one value');

        (new UpdateQuery('widget', $this->adapter))->where('id', '!=', [1, 2]);
    }

    #[Test]
    public function a_select_with_an_array_value_is_refused(): void
    {
        $column = HydratableProductResourceModel::column('name');
        foreach ([Operator::Equals, Operator::NotEquals] as $operator) {
            foreach ([false, true] as $or) {
                $query = self::query(HydratableProductResourceModel::class);
                try {
                    $or ? $query->orWhere($column, $operator, ['a', 'b']) : $query->where($column, $operator, ['a', 'b']);
                    self::fail("where(name, {$operator->value}, ['a', 'b']) was accepted.");
                } catch (\InvalidArgumentException $e) {
                    self::assertStringContainsString('where() on name takes one value, not an array', $e->getMessage());
                }
            }
        }
    }

    #[Test]
    public function a_json_column_still_takes_an_array_encoded(): void
    {
        $query = self::query(WhereJsonProbeResource::class)
            ->where(ColumnRef::for(WhereJsonProbeResource::class, 'tags'), Operator::Equals, ['a' => 1]);

        self::assertSame(['w0' => '{"a":1}'], $query->deletion()['params']);
    }

    private function widgetRows(): int
    {
        return (int) $this->adapter->query('SELECT COUNT(*) AS c FROM widget')->rows[0]['c'];
    }

    /** @param class-string $class */
    private static function query(string $class): ResourceModelQuery
    {
        $adapter = new FakeDatabaseAdapter([]);
        $hydrator = new ResourceModelHydrator();

        return new ResourceModelQuery($class, $adapter, $hydrator, new ResourceModelRelationLoader($adapter, $hydrator));
    }
}

#[FromTable(name: 'where_json_probe')]
final readonly class WhereJsonProbeResource
{
    /** @param array<string, mixed> $tags */
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: MySqlType::Json)]
        public array $tags,
    ) {
    }
}
