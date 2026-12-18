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
     * The mark is its table with its row: a table whose INSERT failed is no mark (review,
     * orm#155).
     *
     * @param list<string> $tables the tables the database holds
     */
    public static function isMarked(DatabaseAdapterInterface $adapter, array $tables): bool
    {
        if (!in_array(self::MARKER_TABLE, $tables, true)) {
            return false;
        }
        $row = $adapter->execute('SELECT COUNT(*) AS n FROM ' . self::MARKER_TABLE)->fetchOne();
        $count = $row['n'] ?? 0;

        return is_numeric($count) && (int) $count > 0;
    }

    /** @param list<string> $tables */
    public static function mayBuildOn(DatabaseAdapterInterface $adapter, array $tables): bool
    {
        return $tables === [] || self::isMarked($adapter, $tables);
    }

    /**
     * Takes the mark away before anything else of the database is touched: a server checking
     * it meanwhile, or after a build that stopped halfway, sees no mark and serves nothing
     * (review, orm#156).
     */
    public static function withdraw(DatabaseAdapterInterface $adapter): void
    {
        $adapter->execute('DROP TABLE IF EXISTS ' . self::MARKER_TABLE);
    }

    public static function mark(DatabaseAdapterInterface $adapter, \DateTimeImmutable $at): void
    {
        // Plain SQL every supported driver takes; the table is no resource model and is declared
        // self-managed, so sync neither adopts nor drops it; the next build drops it with the rest.
        $adapter->execute('CREATE TABLE ' . self::MARKER_TABLE . ' (built_at VARCHAR(32) NOT NULL)');
        $adapter->execute('INSERT INTO ' . self::MARKER_TABLE . ' (built_at) VALUES (:at)', ['at' => $at->format(DATE_ATOM)]);
    }
}
