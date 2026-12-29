<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\Schema\AbstractSchemaComparator;
use Semitexa\Orm\Domain\Model\DbIndexState;
use Semitexa\Orm\Domain\Model\IndexDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;

/**
 * Tests for the dialect-agnostic half of schema comparison.
 *
 * ep-duplication-sweep lifted three byte-identical methods out of
 * {@see \Semitexa\Orm\Application\Service\Schema\SchemaComparator} and
 * {@see \Semitexa\Orm\Application\Service\Schema\SqliteSchemaComparator} into
 * {@see AbstractSchemaComparator}. Only the SQLite side had any tests, so the
 * shared logic was reachable through exactly one dialect; these cover it
 * directly, for both.
 *
 * The FK guard below is not hypothetical. Moving `compareIndexes()` to the base
 * while `$fkIndexNames` stayed `private` on each subclass produced a silent
 * failure: PHP answers `isset()` on a parent's view of a child's private
 * property with `false` and raises nothing, so the guard would have kept
 * "working" while protecting nothing — and the first migration to drop an
 * FK-backing index would have died with MySQL error 1553. The SQLite suite
 * stayed green throughout. This test is what makes that regression loud.
 */
final class AbstractSchemaComparatorTest extends TestCase
{
    #[Test]
    public function an_index_backing_a_foreign_key_is_never_dropped(): void
    {
        $comparator = new FkAwareComparatorStub(['orders.fk_orders_customer' => true]);
        $diff = new SchemaDiff();

        // The DB has an index the code does not declare. Normally that is a DROP —
        // but a foreign key depends on this one.
        $comparator->runCompareIndexes(
            'orders',
            [],
            [new DbIndexState('fk_orders_customer', ['customer_id'], false)],
            $diff,
        );

        self::assertSame(
            [],
            $diff->getDropIndexes(),
            'an FK-backing index was dropped; the live migration would fail with MySQL error 1553',
        );
    }

    #[Test]
    public function an_unreferenced_db_index_is_still_dropped(): void
    {
        // The counterpart: the guard must protect FK indexes only, not freeze
        // every index the code stopped declaring.
        $comparator = new FkAwareComparatorStub([]);
        $diff = new SchemaDiff();

        $comparator->runCompareIndexes(
            'orders',
            [],
            [new DbIndexState('idx_orders_stale', ['legacy_col'], false)],
            $diff,
        );

        self::assertNotSame([], $diff->getDropIndexes(), 'a genuinely orphaned index should be dropped');
    }

    #[Test]
    public function an_unnamed_index_gets_a_deterministic_generated_name(): void
    {
        // Migrations are re-run and diffed; a name that varied between runs would
        // make every comparison look like a change.
        $comparator = new FkAwareComparatorStub([]);

        self::assertSame(
            'idx_orders_customer_id_status',
            $comparator->runGenerateIndexName('orders', ['customer_id', 'status'], false),
        );
        self::assertSame(
            'uniq_orders_email',
            $comparator->runGenerateIndexName('orders', ['email'], true),
        );
    }

    #[Test]
    public function an_index_matching_by_structure_under_another_name_is_renamed_not_duplicated(): void
    {
        // The DB grew this index under an auto-generated name; the code now names
        // it. Same columns, same uniqueness — so it is a rename, and adding a
        // second identical index would be the wrong answer.
        $comparator = new FkAwareComparatorStub([]);
        $diff = new SchemaDiff();

        $comparator->runCompareIndexes(
            'orders',
            [new IndexDefinition(['customer_id'], false, 'idx_orders_by_customer')],
            [new DbIndexState('orders_customer_id_idx', ['customer_id'], false)],
            $diff,
        );

        // Both maps are keyed by table, so asserting on the map itself counts
        // affected *tables* and would pass just as happily if this emitted the
        // orders rename twice — which is the exact duplication this test exists to
        // rule out. Assert the per-table lists, and their contents.
        self::assertSame(
            ['orders' => ['orders_customer_id_idx']],
            $diff->getDropIndexes(),
            'exactly one drop, for the auto-generated name',
        );

        $added = $diff->getAddIndexes();
        self::assertSame(['orders'], array_keys($added));
        self::assertCount(1, $added['orders'], 'exactly one add, not a duplicate index');
        self::assertSame('idx_orders_by_customer', $added['orders'][0]['name']);
        self::assertSame(['customer_id'], $added['orders'][0]['index']->columns);
    }

    /** MySQL refuses to drop what a foreign key rests on, and the sync stopped there with the declared index not made. */
    #[Test]
    public function one_that_a_foreign_key_rests_on_is_not_dropped_for_its_name(): void
    {
        $diff = new SchemaDiff();
        (new FkAwareComparatorStub(['orders.fk_orders_customer' => true]))->runCompareIndexes(
            'orders',
            [new IndexDefinition(['customer_id'], false, 'idx_orders_by_customer')],
            [new DbIndexState('fk_orders_customer', ['Customer_ID'], false)],
            $diff,
        );

        self::assertSame([], $diff->getDropIndexes());
        self::assertSame(['idx_orders_by_customer'], array_column($diff->getAddIndexes()['orders'] ?? [], 'name'));
    }

    #[Test]
    public function an_index_that_already_matches_produces_no_change(): void
    {
        $comparator = new FkAwareComparatorStub([]);
        $diff = new SchemaDiff();

        $comparator->runCompareIndexes(
            'orders',
            [new IndexDefinition(['customer_id'], false, 'idx_orders_by_customer')],
            [new DbIndexState('idx_orders_by_customer', ['customer_id'], false)],
            $diff,
        );

        self::assertSame([], $diff->getDropIndexes());
        self::assertSame([], $diff->getAddIndexes());
    }

    /**
     * A catalog cell is text, and a number read as text: a cell of any other
     * kind is not a schema the comparator can read, and it says so rather
     * than comparing a cast of it.
     */
    #[Test]
    public function a_catalog_cell_is_read_as_text_and_refused_when_it_is_not(): void
    {
        $row = ['NAME' => 'orders', 'WIDTH' => 11, 'DEFAULT' => null, 'FLAG' => true, 'ODD' => ['x']];

        self::assertSame('orders', FkAwareComparatorStub::cell($row, 'NAME'));
        self::assertSame('11', FkAwareComparatorStub::cell($row, 'WIDTH'));
        self::assertNull(FkAwareComparatorStub::cellOrNull($row, 'DEFAULT'));
        self::assertNull(FkAwareComparatorStub::cellOrNull($row, 'ABSENT'));
        foreach (['DEFAULT', 'FLAG', 'ODD'] as $column) {
            try {
                FkAwareComparatorStub::cell($row, $column);
                self::fail($column . ' was read as text');
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString($column, $e->getMessage());
            }
        }
    }
}
