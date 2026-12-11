<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Query;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Resource\CollectionCriteria;
use Semitexa\Core\Resource\CollectionPaginationPolicy;
use Semitexa\Core\Resource\Cursor\CollectionCursor;
use Semitexa\Core\Resource\Cursor\CollectionCursorCodec;
use Semitexa\Core\Resource\Exception\InvalidCursorException;
use Semitexa\Core\Resource\Exception\InvalidPaginationException;
use Semitexa\Core\Resource\Filter\CollectionFilterRequest;
use Semitexa\Core\Resource\Pagination\CollectionPageRequest;
use Semitexa\Core\Resource\Sort\CollectionSortRequest;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelHydrator;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelRelationLoader;
use Semitexa\Orm\Query\CollectionQueryCompiler;
use Semitexa\Orm\Query\ResourceModelQuery;
use Semitexa\Orm\Tests\Fixture\Collection\CollectionFakeAdapter;
use Semitexa\Orm\Tests\Fixture\Collection\CollectionPingResourceModel;

/**
 * One Way Phase 2: the ORM criteria compiler — push-down SQL shape
 * (WHERE incl. the search OR-group, ORDER BY with the id tie-breaker,
 * LIMIT/OFFSET), the auto-mode flip at countThreshold, cursor
 * windowing + keyset continuation, and the typed-400 postures.
 */
final class CollectionQueryCompilerTest extends TestCase
{
    private const FIELD_MAP = [
        'id'        => 'id',
        'label'     => 'label',
        'body'      => 'body',
        'createdAt' => 'created_at',
        'archivedAt' => 'archived_at',
    ];

    private const SORT_ALLOW = ['createdAt', 'label', 'archivedAt'];
    private const FILTER_ALLOW = ['label' => ['eq', 'contains'], 'id' => ['eq', 'in']];

    /** @param list<array<string, mixed>> $rows */
    private function queryOver(CollectionFakeAdapter $adapter): ResourceModelQuery
    {
        $hydrator = new ResourceModelHydrator();

        return new ResourceModelQuery(
            CollectionPingResourceModel::class,
            $adapter,
            $hydrator,
            new ResourceModelRelationLoader($adapter, $hydrator),
        );
    }

    /** @return list<array<string, mixed>> */
    private static function rows(int $n, string $stamp = '2026-06-01 10:00:00'): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $out[] = [
                'id'         => 'p' . $i,
                'label'      => 'ping ' . $i,
                'body'       => 'body ' . $i,
                'created_at' => $stamp,
            ];
        }

        return $out;
    }

    private function criteria(
        ?string $q = null,
        string $sort = '',
        string $filter = '',
        string $page = '',
        string $perPage = '',
        ?string $cursor = null,
        ?CollectionPaginationPolicy $policy = null,
    ): CollectionCriteria {
        $policy ??= CollectionPaginationPolicy::default();

        return new CollectionCriteria(
            page: CollectionPageRequest::fromQueryParams(
                $page === '' ? null : $page,
                $perPage === '' ? null : $perPage,
                $policy->defaultPerPage,
                $policy->maxPerPage,
            ),
            sort:             CollectionSortRequest::fromQueryParam($sort === '' ? null : $sort, self::SORT_ALLOW),
            filter:           CollectionFilterRequest::fromQueryParam($filter === '' ? null : $filter, self::FILTER_ALLOW),
            q:                $q,
            searchFields:     ['label', 'body'],
            cursor:           $cursor,
            policy:           $policy,
            pageWasRequested: $page !== '',
        );
    }

    private static function autoPolicy(int $threshold = 10): CollectionPaginationPolicy
    {
        return new CollectionPaginationPolicy(
            mode:           CollectionPaginationPolicy::MODE_AUTO,
            defaultPerPage: 5,
            perPageOptions: [5, 10, 25],
            maxPerPage:     25,
            countThreshold: $threshold,
        );
    }

    #[Test]
    public function page_mode_pushes_filter_search_sort_and_window_down_to_sql(): void
    {
        $adapter = new CollectionFakeAdapter(total: 7, rows: self::rows(3));
        $compiled = (new CollectionQueryCompiler())->compile(
            $this->criteria(
                q: 'ping',
                sort: '-createdAt',
                filter: 'label:contains:or',
                page: '2',
                perPage: '3',
                policy: new CollectionPaginationPolicy(mode: 'page', defaultPerPage: 5, maxPerPage: 25),
            ),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );

        $this->assertSame(
            'SELECT COUNT(*) AS __c FROM `collection_pings` '
            . 'WHERE `label` LIKE :w0 ESCAPE \'!\' AND (`label` LIKE :g1 ESCAPE \'!\' OR `body` LIKE :g2 ESCAPE \'!\')',
            $adapter->executed[0]['sql'],
        );
        $this->assertSame(
            'SELECT * FROM `collection_pings` '
            . 'WHERE `label` LIKE :w0 ESCAPE \'!\' AND (`label` LIKE :g1 ESCAPE \'!\' OR `body` LIKE :g2 ESCAPE \'!\') '
            . 'ORDER BY `created_at` DESC, `id` ASC LIMIT 3 OFFSET 3',
            $adapter->executed[1]['sql'],
        );
        $this->assertSame(
            ['w0' => '%or%', 'g1' => '%ping%', 'g2' => '%ping%'],
            $adapter->executed[1]['params'],
        );

        $this->assertNotNull($compiled->page);
        $this->assertSame('page', $compiled->page->mode);
        $this->assertSame(7, $compiled->page->total);
        $this->assertSame(3, $compiled->page->pageCount);
        $this->assertTrue($compiled->page->hasNext);
        $this->assertCount(3, $compiled->items);
        $this->assertContainsOnlyInstancesOf(CollectionPingResourceModel::class, $compiled->items);
    }

    #[Test]
    public function undeclared_policy_omits_the_mode_discriminator(): void
    {
        $adapter = new CollectionFakeAdapter(total: 2, rows: self::rows(2));
        $compiled = (new CollectionQueryCompiler())->compile(
            $this->criteria(),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );

        $this->assertNotNull($compiled->page);
        $this->assertNull($compiled->page->mode);
        $this->assertArrayNotHasKey('mode', $compiled->page->toArray());
    }

    #[Test]
    public function search_wildcards_in_the_term_are_escaped(): void
    {
        $adapter = new CollectionFakeAdapter();
        (new CollectionQueryCompiler())->compile(
            $this->criteria(q: '50%_done', policy: new CollectionPaginationPolicy()),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );

        $this->assertSame('%50!%!_done%', $adapter->executed[0]['params']['g0']);
        $this->assertStringContainsString("LIKE :g0 ESCAPE '!'", $adapter->executed[0]['sql']);
    }

    #[Test]
    public function auto_mode_answers_page_within_the_count_threshold(): void
    {
        $adapter = new CollectionFakeAdapter(total: 7, rows: self::rows(5));
        $compiled = (new CollectionQueryCompiler())->compile(
            $this->criteria(policy: self::autoPolicy()),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );

        $this->assertNotNull($compiled->page);
        $this->assertSame('page', $compiled->page->mode);
        $this->assertNull($compiled->cursorPage);
    }

    /**
     * resolveMode() counts to choose the mode; the cursor envelope needs the
     * same post-filter total. The number reached page mode but not cursor mode,
     * so every AUTO feed past its threshold ran the identical COUNT(*) twice.
     */
    #[Test]
    public function auto_mode_counts_once_whichever_mode_it_picks(): void
    {
        foreach (['cursor' => 19, 'page' => 7] as $mode => $total) {
            $adapter = new CollectionFakeAdapter(total: $total, rows: self::rows(6));
            (new CollectionQueryCompiler())->compile(
                $this->criteria(policy: self::autoPolicy()),
                $this->queryOver($adapter),
                self::FIELD_MAP,
            );

            $counts = array_filter($adapter->executed, static fn (array $q): bool => str_contains($q['sql'], 'COUNT('));
            $this->assertCount(1, $counts, "{$mode} mode ran COUNT(*) " . count($counts) . ' times');
        }
    }

    #[Test]
    public function auto_mode_flips_to_cursor_over_the_count_threshold(): void
    {
        $adapter = new CollectionFakeAdapter(total: 19, rows: self::rows(6));
        $compiled = (new CollectionQueryCompiler())->compile(
            $this->criteria(policy: self::autoPolicy()),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );

        $this->assertNull($compiled->page);
        $this->assertNotNull($compiled->cursorPage);
        $this->assertSame(19, $compiled->cursorPage->total);
        // Peek-ahead: the window fetches perPage + 1.
        $windowSql = end($adapter->executed)['sql'];
        $this->assertStringContainsString('LIMIT 6', $windowSql);
        $this->assertTrue($compiled->cursorPage->hasNext);
        $this->assertCount(5, $compiled->items);
        $this->assertNotNull($compiled->cursorPage->nextCursor);
    }

    #[Test]
    public function auto_mode_rejects_an_explicit_page_over_the_threshold(): void
    {
        $adapter = new CollectionFakeAdapter(total: 19);

        $this->expectException(InvalidPaginationException::class);
        $this->expectExceptionMessageMatches('/exceeds the route countThreshold/');
        (new CollectionQueryCompiler())->compile(
            $this->criteria(page: '2', policy: self::autoPolicy()),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );
    }

    #[Test]
    public function first_cursor_window_encodes_a_replayable_next_cursor(): void
    {
        $adapter = new CollectionFakeAdapter(total: 19, rows: self::rows(6, stamp: '2026-06-05 12:00:00'));
        $compiled = (new CollectionQueryCompiler())->compile(
            $this->criteria(sort: '-createdAt', policy: self::autoPolicy()),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );

        $this->assertNotNull($compiled->cursorPage?->nextCursor);
        $cursor = (new CollectionCursorCodec())->decode(
            $compiled->cursorPage->nextCursor,
            '-createdAt',
            '',
        );
        // Last visible row of the perPage=5 window is row 5.
        $this->assertSame('p5', $cursor->lastId);
        $this->assertSame(['2026-06-05 12:00:00'], $cursor->lastSortKey);
    }

    #[Test]
    public function cursor_continuation_applies_a_keyset_predicate(): void
    {
        $token = (new CollectionCursorCodec())->encode(new CollectionCursor(
            version:         CollectionCursor::CURRENT_VERSION,
            sortSignature:   '-createdAt',
            filterSignature: '',
            lastSortKey:     ['2026-06-05 12:00:00'],
            lastId:          'p5',
        ));

        $adapter = new CollectionFakeAdapter(total: 19, rows: self::rows(3));
        (new CollectionQueryCompiler())->compile(
            $this->criteria(sort: '-createdAt', cursor: $token, policy: self::autoPolicy()),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );

        $windowSql = end($adapter->executed)['sql'];
        $this->assertStringContainsString(
            '(`created_at` < :raw0 OR (`created_at` = :raw1 AND `id` > :raw2))',
            $windowSql,
        );
        $this->assertStringContainsString('ORDER BY `created_at` DESC, `id` ASC LIMIT 6', $windowSql);
        $this->assertSame(
            ['raw0' => '2026-06-05 12:00:00', 'raw1' => '2026-06-05 12:00:00', 'raw2' => 'p5'],
            end($adapter->executed)['params'],
        );
    }

    /**
     * A cursor key must be able to name the row it came from.
     *
     * `format('Y-m-d H:i:s')` truncates, so two rows a fraction of a second
     * apart in a DATETIME(3)/DATETIME(6) column share one cursor key. The
     * keyset predicate then compares against the truncated value: on ASC the
     * rows inside that second come back AGAIN on the next page, on DESC they
     * are skipped. Either way the window is wrong in a way no caller can see.
     */
    #[Test]
    public function a_fractional_timestamp_survives_into_the_cursor_key(): void
    {
        $rows = self::rows(6, stamp: '2026-06-05 12:00:00');
        $rows[4]['created_at'] = '2026-06-05 12:00:00.500000';

        $adapter = new CollectionFakeAdapter(total: 19, rows: $rows);
        $compiled = (new CollectionQueryCompiler())->compile(
            $this->criteria(sort: '-createdAt', policy: self::autoPolicy()),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );

        $cursor = (new CollectionCursorCodec())->decode(
            (string) $compiled->cursorPage?->nextCursor,
            '-createdAt',
            '',
        );

        self::assertSame(
            ['2026-06-05 12:00:00.500000'],
            $cursor->lastSortKey,
            'the sub-second part was dropped, so the next page cannot exclude this row',
        );
    }

    /**
     * A whole-second timestamp keeps its old, shorter form — existing cursors
     * stay decodable and existing rows keep comparing the same way.
     */
    #[Test]
    public function a_whole_second_timestamp_is_unchanged(): void
    {
        $adapter = new CollectionFakeAdapter(total: 19, rows: self::rows(6, stamp: '2026-06-05 12:00:00'));
        $compiled = (new CollectionQueryCompiler())->compile(
            $this->criteria(sort: '-createdAt', policy: self::autoPolicy()),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );

        $cursor = (new CollectionCursorCodec())->decode(
            (string) $compiled->cursorPage?->nextCursor,
            '-createdAt',
            '',
        );

        self::assertSame(['2026-06-05 12:00:00'], $cursor->lastSortKey);
    }

    /**
     * A NULL sort value cannot be expressed as a keyset key.
     *
     * It used to stringify to '', and `col > ''` never matches NULL in SQL —
     * so every row sharing that NULL became unreachable and the collection
     * silently ended early. Refusing is the honest answer: the caller learns
     * the collection cannot be cursor-paginated on that field, instead of
     * receiving a short list that looks complete.
     */
    #[Test]
    public function a_null_sort_value_refuses_to_become_a_cursor(): void
    {
        $rows = self::rows(6);
        foreach ($rows as $i => $row) {
            $rows[$i]['archived_at'] = null;
        }

        $adapter = new CollectionFakeAdapter(total: 19, rows: $rows);

        $this->expectException(InvalidPaginationException::class);
        $this->expectExceptionMessageMatches('/archivedAt/');

        (new CollectionQueryCompiler())->compile(
            $this->criteria(sort: '-archivedAt', policy: self::autoPolicy()),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );
    }

    /**
     * A cursor carrying more or fewer sort keys than the request's sort has
     * terms describes a different query. It used to be padded with '' and
     * produce a window nobody asked for; it is a 400 now.
     */
    #[Test]
    public function a_cursor_whose_key_arity_disagrees_with_the_sort_is_rejected(): void
    {
        $token = (new CollectionCursorCodec())->encode(new CollectionCursor(
            version:         CollectionCursor::CURRENT_VERSION,
            sortSignature:   '-createdAt',
            filterSignature: '',
            lastSortKey:     ['2026-06-05 12:00:00', 'ping 5'],
            lastId:          'p5',
        ));

        $adapter = new CollectionFakeAdapter(total: 19, rows: self::rows(3));

        $this->expectException(InvalidCursorException::class);
        $this->expectExceptionMessageMatches('/sort key/i');

        (new CollectionQueryCompiler())->compile(
            $this->criteria(sort: '-createdAt', cursor: $token, policy: self::autoPolicy()),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );
    }

    /**
     * Two user sort terms plus the id tie-breaker: three branches, each one
     * pinning every earlier term to equality. The single-term case was
     * covered; the expansion that actually has a middle branch was not.
     */
    #[Test]
    public function a_multi_term_sort_expands_into_a_full_keyset_predicate(): void
    {
        $token = (new CollectionCursorCodec())->encode(new CollectionCursor(
            version:         CollectionCursor::CURRENT_VERSION,
            sortSignature:   '-createdAt,label',
            filterSignature: '',
            lastSortKey:     ['2026-06-05 12:00:00', 'ping 5'],
            lastId:          'p5',
        ));

        $adapter = new CollectionFakeAdapter(total: 19, rows: self::rows(3));
        (new CollectionQueryCompiler())->compile(
            $this->criteria(sort: '-createdAt,label', cursor: $token, policy: self::autoPolicy()),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );

        $windowSql = end($adapter->executed)['sql'];

        self::assertStringContainsString(
            '(`created_at` < :raw0'
            . ' OR (`created_at` = :raw1 AND `label` > :raw2)'
            . ' OR (`created_at` = :raw3 AND `label` = :raw4 AND `id` > :raw5))',
            $windowSql,
        );
        self::assertSame(
            [
                'raw0' => '2026-06-05 12:00:00',
                'raw1' => '2026-06-05 12:00:00',
                'raw2' => 'ping 5',
                'raw3' => '2026-06-05 12:00:00',
                'raw4' => 'ping 5',
                'raw5' => 'p5',
            ],
            end($adapter->executed)['params'],
        );
    }

    /**
     * Auto mode counts to decide the mode, then page mode counted again for
     * the envelope — the same COUNT over the same filtered set, twice per
     * request. Query counts are how this project measures collection
     * performance, so this is a budget, not a micro-optimisation.
     */
    #[Test]
    public function auto_mode_page_requests_count_once(): void
    {
        $adapter = new CollectionFakeAdapter(total: 4, rows: self::rows(4));
        (new CollectionQueryCompiler())->compile(
            $this->criteria(policy: self::autoPolicy()),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );

        $counts = array_values(array_filter(
            $adapter->executed,
            static fn (array $q): bool => str_starts_with($q['sql'], 'SELECT COUNT(*)'),
        ));

        self::assertCount(
            1,
            $counts,
            "auto mode decided on a count and then page mode repeated it. Statements:\n  - "
            . implode("\n  - ", array_column($adapter->executed, 'sql')),
        );
    }

    #[Test]
    public function cursor_bound_to_a_different_sort_context_is_rejected(): void
    {
        $token = (new CollectionCursorCodec())->encode(new CollectionCursor(
            version:         CollectionCursor::CURRENT_VERSION,
            sortSignature:   '-createdAt',
            filterSignature: '',
            lastSortKey:     ['2026-06-05 12:00:00'],
            lastId:          'p5',
        ));

        $adapter = new CollectionFakeAdapter(total: 19);

        $this->expectException(InvalidCursorException::class);
        (new CollectionQueryCompiler())->compile(
            $this->criteria(sort: 'createdAt', cursor: $token, policy: self::autoPolicy()),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );
    }

    #[Test]
    public function single_mode_serves_everything_without_a_limit(): void
    {
        $adapter = new CollectionFakeAdapter(total: 3, rows: self::rows(3));
        $compiled = (new CollectionQueryCompiler())->compile(
            $this->criteria(policy: new CollectionPaginationPolicy(mode: 'single')),
            $this->queryOver($adapter),
            self::FIELD_MAP,
        );

        $windowSql = end($adapter->executed)['sql'];
        $this->assertStringNotContainsString('LIMIT', $windowSql);
        $this->assertNotNull($compiled->page);
        $this->assertSame('single', $compiled->page->mode);
        $this->assertSame(3, $compiled->page->total);
        $this->assertFalse($compiled->page->hasNext);
    }

    #[Test]
    public function unsupported_source_is_rejected(): void
    {
        $compiler = new CollectionQueryCompiler();

        $this->assertFalse($compiler->supports(new \stdClass()));
        $this->expectException(\InvalidArgumentException::class);
        $compiler->compile($this->criteria(), new \stdClass(), self::FIELD_MAP);
    }
}
