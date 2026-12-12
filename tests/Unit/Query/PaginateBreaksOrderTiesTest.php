<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Query;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Resource\CollectionCriteria;
use Semitexa\Core\Resource\CollectionPaginationPolicy;
use Semitexa\Core\Resource\Filter\CollectionFilterRequest;
use Semitexa\Core\Resource\Pagination\CollectionPageRequest;
use Semitexa\Core\Resource\Sort\CollectionSortRequest;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelHydrator;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelRelationLoader;
use Semitexa\Orm\Metadata\ColumnRef;
use Semitexa\Orm\Query\CollectionQueryCompiler;
use Semitexa\Orm\Query\Direction;
use Semitexa\Orm\Query\ResourceModelQuery;
use Semitexa\Orm\Tests\Fixture\Collection\CollectionCodeKeyedResourceModel;
use Semitexa\Orm\Tests\Fixture\Collection\CollectionFakeAdapter;
use Semitexa\Orm\Tests\Fixture\Collection\CollectionPingResourceModel;

/**
 * An order that ties leaves the order of the tied rows to the database, and
 * MySQL changes it with the OFFSET: on 500 rows ordered by a three-value
 * column, 25 pages of 20 showed 141 rows twice and 141 never
 * (idea-orm-paginate-primary-key-tiebreaker). paginate() appends the
 * primary key; the collection compiler breaks ties on the model's key, not on
 * a literal `id`.
 */
final class PaginateBreaksOrderTiesTest extends TestCase
{
    #[Test]
    public function a_tied_order_gets_the_primary_key_as_its_last_term(): void
    {
        $adapter = new CollectionFakeAdapter(total: 30, rows: []);
        $query = $this->query($adapter, CollectionPingResourceModel::class)
            ->orderBy(ColumnRef::for(CollectionPingResourceModel::class, 'label'), Direction::Desc);

        $query->paginate(2, 10);

        self::assertSame(
            'SELECT * FROM `collection_pings` ORDER BY `label` DESC, `id` ASC LIMIT 10 OFFSET 10',
            $adapter->executed[1]['sql'],
        );
        self::assertSame('SELECT * FROM `collection_pings` ORDER BY `label` DESC', $query->toSql(), 'the query paginate() was called on is unchanged');
    }

    #[Test]
    public function an_order_that_already_holds_the_key_is_left_alone(): void
    {
        $adapter = new CollectionFakeAdapter(total: 30, rows: []);
        $this->query($adapter, CollectionPingResourceModel::class)
            ->orderBy(ColumnRef::for(CollectionPingResourceModel::class, 'id'), Direction::Desc)
            ->orderBy(ColumnRef::for(CollectionPingResourceModel::class, 'label'), Direction::Asc)
            ->paginate(1, 10);

        self::assertSame(
            'SELECT * FROM `collection_pings` ORDER BY `id` DESC, `label` ASC LIMIT 10 OFFSET 0',
            $adapter->executed[1]['sql'],
        );
    }

    #[Test]
    public function an_unordered_query_gets_no_order(): void
    {
        $adapter = new CollectionFakeAdapter(total: 30, rows: []);
        $this->query($adapter, CollectionPingResourceModel::class)->paginate(1, 10);

        self::assertSame('SELECT * FROM `collection_pings` LIMIT 10 OFFSET 0', $adapter->executed[1]['sql']);
    }

    #[Test]
    public function the_key_is_the_models_own_not_a_literal_id(): void
    {
        $adapter = new CollectionFakeAdapter(total: 30, rows: []);
        $this->query($adapter, CollectionCodeKeyedResourceModel::class)
            ->orderBy(ColumnRef::for(CollectionCodeKeyedResourceModel::class, 'label'), Direction::Asc)
            ->paginate(1, 10);

        self::assertSame(
            'SELECT * FROM `collection_codes` ORDER BY `label` ASC, `code` ASC LIMIT 10 OFFSET 0',
            $adapter->executed[1]['sql'],
        );
    }

    #[Test]
    public function the_collection_compiler_breaks_ties_on_the_models_key(): void
    {
        // A literal `id` tie-breaker named a column this model does not have.
        $adapter = new CollectionFakeAdapter(total: 3, rows: []);
        $policy = new CollectionPaginationPolicy(mode: 'page', defaultPerPage: 5, maxPerPage: 25);
        (new CollectionQueryCompiler())->compile(
            new CollectionCriteria(
                page: CollectionPageRequest::fromQueryParams('1', '5', $policy->defaultPerPage, $policy->maxPerPage),
                sort: CollectionSortRequest::fromQueryParam('label', ['label']),
                filter: CollectionFilterRequest::fromQueryParam(null, []),
                q: null,
                searchFields: [],
                cursor: null,
                policy: $policy,
                pageWasRequested: true,
            ),
            $this->query($adapter, CollectionCodeKeyedResourceModel::class),
            ['key' => 'code', 'label' => 'label'],
        );

        self::assertSame(
            'SELECT * FROM `collection_codes` ORDER BY `label` ASC, `code` ASC LIMIT 5 OFFSET 0',
            $adapter->executed[1]['sql'],
        );
    }

    #[Test]
    public function a_cursor_continues_when_the_sort_already_pins_the_mapped_key(): void
    {
        // `key` maps onto the primary key, so no tie-breaker is appended; the
        // cursor still carries lastId, and was refused as one value too many.
        $rows = [['id' => 'A', 'label' => 'a', 'body' => 'a', 'created_at' => '2026-06-01 10:00:00'], ['id' => 'B', 'label' => 'b', 'body' => 'b', 'created_at' => '2026-06-01 10:00:00']];
        $policy = new CollectionPaginationPolicy(mode: 'cursor', defaultPerPage: 1, maxPerPage: 25);
        $criteria = fn (?string $cursor): CollectionCriteria => new CollectionCriteria(
            page: CollectionPageRequest::fromQueryParams(null, '1', $policy->defaultPerPage, $policy->maxPerPage),
            sort: CollectionSortRequest::fromQueryParam('key', ['key']),
            filter: CollectionFilterRequest::fromQueryParam(null, []),
            q: null,
            searchFields: [],
            cursor: $cursor,
            policy: $policy,
            pageWasRequested: false,
        );

        $first = (new CollectionQueryCompiler())->compile($criteria(null), $this->query(new CollectionFakeAdapter(total: 2, rows: $rows), CollectionPingResourceModel::class), ['key' => 'id']);
        $next = $first->cursorPage?->nextCursor;
        self::assertIsString($next);

        $adapter = new CollectionFakeAdapter(total: 2, rows: [$rows[1]]);
        (new CollectionQueryCompiler())->compile($criteria($next), $this->query($adapter, CollectionPingResourceModel::class), ['key' => 'id']);

        self::assertSame('SELECT * FROM `collection_pings` WHERE (`id` > :raw0) ORDER BY `id` ASC LIMIT 2', $adapter->executed[1]['sql']);
        self::assertSame(['A'], array_values($adapter->executed[1]['params']));
    }

    #[Test]
    public function the_key_breaks_ties_when_its_own_name_is_mapped_onto_another_column(): void
    {
        // `id` as a criteria field means `label`; no field maps onto the key.
        // The tie-breaker resolved `id` through the map to `label`, so two rows
        // with one label had no tie-breaker and the cursor skipped the second.
        $rows = [['id' => 'A', 'label' => 'x', 'body' => 'a', 'created_at' => '2026-06-01 10:00:00'], ['id' => 'B', 'label' => 'x', 'body' => 'b', 'created_at' => '2026-06-01 10:00:00']];
        $policy = new CollectionPaginationPolicy(mode: 'cursor', defaultPerPage: 1, maxPerPage: 25);
        $criteria = fn (?string $cursor): CollectionCriteria => new CollectionCriteria(
            page: CollectionPageRequest::fromQueryParams(null, '1', $policy->defaultPerPage, $policy->maxPerPage),
            sort: CollectionSortRequest::fromQueryParam('id', ['id']),
            filter: CollectionFilterRequest::fromQueryParam(null, []),
            q: null,
            searchFields: [],
            cursor: $cursor,
            policy: $policy,
            pageWasRequested: false,
        );

        $firstAdapter = new CollectionFakeAdapter(total: 2, rows: $rows);
        $first = (new CollectionQueryCompiler())->compile($criteria(null), $this->query($firstAdapter, CollectionPingResourceModel::class), ['id' => 'label']);
        self::assertSame('SELECT * FROM `collection_pings` ORDER BY `label` ASC, `id` ASC LIMIT 2', $firstAdapter->executed[1]['sql']);
        $next = $first->cursorPage?->nextCursor;
        self::assertIsString($next);

        $adapter = new CollectionFakeAdapter(total: 2, rows: [$rows[1]]);
        (new CollectionQueryCompiler())->compile($criteria($next), $this->query($adapter, CollectionPingResourceModel::class), ['id' => 'label']);

        self::assertSame(
            'SELECT * FROM `collection_pings` WHERE (`label` > :raw0 OR (`label` = :raw1 AND `id` > :raw2)) ORDER BY `label` ASC, `id` ASC LIMIT 2',
            $adapter->executed[1]['sql'],
        );
        self::assertSame(['x', 'x', 'A'], array_values($adapter->executed[1]['params']));
    }

    /** @param class-string $model */
    private function query(CollectionFakeAdapter $adapter, string $model): ResourceModelQuery
    {
        $hydrator = new ResourceModelHydrator();

        return new ResourceModelQuery($model, $adapter, $hydrator, new ResourceModelRelationLoader($adapter, $hydrator));
    }
}
