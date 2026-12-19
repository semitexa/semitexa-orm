<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Preview;

use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Attribute\SelfManagedTable;

/**
 * The mark a database carries once preview:database built it from the schema and the seeds.
 *
 * A preview runs on a database nothing copied into (operator decision
 * d-20261210-cloud-preview-shape). A database with tables and no mark was made some other
 * way and may hold real rows, so a preview never drops, seeds or reuses it.
 */
// Sync leaves the mark alone: unclaimed by any resource, it would enter the two-phase drop
// (review, orm#155).
#[SelfManagedTable(PreviewDatabase::MARKER_TABLE)]
final class PreviewDatabase
{
    public const MARKER_TABLE = 'semitexa_preview_database';

    /**
     * What the mark's row holds while a build runs; once it is done, the time it was built. A
     * database marked as building is this command's and may be rebuilt, but is never served: a
     * build interrupted anywhere after it began is retried by the next run, not refused
     * (tk-preview-build-recoverable-after-interruption).
     */
    public const BUILDING = 'building';

    /**
     * Whether a preview may serve from it: the mark's table with a row saying it was built. A
     * table whose INSERT failed is no mark (review, orm#155); one saying building is not yet one.
     *
     * @param list<string> $tables the tables the database holds
     */
    public static function isMarked(DatabaseAdapterInterface $adapter, array $tables): bool
    {
        if (!in_array(self::MARKER_TABLE, $tables, true)) {
            return false;
        }
        $row = $adapter->execute('SELECT COUNT(*) AS n FROM ' . self::MARKER_TABLE . ' WHERE built_at <> :building', ['building' => self::BUILDING])->fetchOne();

        return self::positive($row['n'] ?? 0);
    }

    /**
     * Whether preview:database may drop and build it: empty but for the mark's own table, or
     * carrying the mark, built or building.
     *
     * @param list<string> $tables
     */
    public static function mayBuildOn(DatabaseAdapterInterface $adapter, array $tables): bool
    {
        if (array_values(array_diff($tables, [self::MARKER_TABLE])) === []) {
            return true;
        }
        if (!in_array(self::MARKER_TABLE, $tables, true)) {
            return false;
        }

        return self::positive($adapter->execute('SELECT COUNT(*) AS n FROM ' . self::MARKER_TABLE)->fetchOne()['n'] ?? 0);
    }

    /**
     * Turns the mark to building before anything else of the database is touched: a server
     * checking it meanwhile, or after a build that stopped halfway, sees no built mark and serves
     * nothing (review, orm#156), while the next run still knows the database is its own.
     */
    public static function startBuilding(DatabaseAdapterInterface $adapter): void
    {
        self::put($adapter, self::BUILDING);
    }

    public static function mark(DatabaseAdapterInterface $adapter, \DateTimeImmutable $at): void
    {
        self::put($adapter, $at->format(DATE_ATOM));
    }

    /**
     * One row, set by one UPDATE once it exists: no moment between two statements leaves the
     * table without its row, which would be refused as no mark.
     */
    private static function put(DatabaseAdapterInterface $adapter, string $value): void
    {
        // Plain SQL every supported driver takes; the table is no resource model and is declared
        // self-managed, so sync neither adopts nor drops it, and the build's reset keeps it.
        $adapter->execute('CREATE TABLE IF NOT EXISTS ' . self::MARKER_TABLE . ' (built_at VARCHAR(32) NOT NULL)');
        if (self::positive($adapter->execute('SELECT COUNT(*) AS n FROM ' . self::MARKER_TABLE)->fetchOne()['n'] ?? 0)) {
            $adapter->execute('UPDATE ' . self::MARKER_TABLE . ' SET built_at = :value', ['value' => $value]);

            return;
        }
        $adapter->execute('INSERT INTO ' . self::MARKER_TABLE . ' (built_at) VALUES (:value)', ['value' => $value]);
    }

    private static function positive(mixed $count): bool
    {
        return is_numeric($count) && (int) $count > 0;
    }
}
