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
 *
 * Two tables (tk-preview-build-recoverable-after-interruption):
 *  - MARKER_TABLE, a row with the time it was built: the database is served. Written last.
 *  - BUILD_TABLE, a row with the build's own token: a build is running or stopped halfway. It
 *    is written first and the mark dropped after it, so the database is never served meanwhile,
 *    by this version or one from before it (which reads only the mark), and the next run knows
 *    the database is its own and rebuilds it. Only the build whose token is in the row clears
 *    it, so a build another run took over never publishes (review, orm#157).
 */
// Sync leaves the mark alone: unclaimed by any resource, it would enter the two-phase drop
// (review, orm#155).
#[SelfManagedTable(PreviewDatabase::MARKER_TABLE)]
#[SelfManagedTable(PreviewDatabase::BUILD_TABLE)]
final class PreviewDatabase
{
    public const MARKER_TABLE = 'semitexa_preview_database';

    public const BUILD_TABLE = 'semitexa_preview_database_build';

    /** Both tables: sync and the build's reset leave them alone. */
    public const TABLES = [self::MARKER_TABLE, self::BUILD_TABLE];

    /**
     * Whether a preview may serve from it: the mark with its row (a table whose INSERT failed is
     * no mark, review orm#155), and no build holding the database.
     *
     * @param list<string> $tables the tables the database holds
     */
    public static function isMarked(DatabaseAdapterInterface $adapter, array $tables): bool
    {
        return self::hasRow($adapter, $tables, self::MARKER_TABLE) && !self::hasRow($adapter, $tables, self::BUILD_TABLE);
    }

    /**
     * Whether preview:database may drop and build it: empty but for its own tables, marked, or
     * left by a build of its own that stopped. A build is known by its owner's row, as a mark by
     * its row: an empty build table, from a schema copy say, proves nothing (review, orm#157).
     *
     * @param list<string> $tables
     */
    public static function mayBuildOn(DatabaseAdapterInterface $adapter, array $tables): bool
    {
        return array_values(array_diff($tables, self::TABLES)) === []
            || self::hasRow($adapter, $tables, self::MARKER_TABLE)
            || self::hasRow($adapter, $tables, self::BUILD_TABLE);
    }

    /**
     * Takes the database for a build before anything else of it is touched: the build's row
     * first, then the mark dropped, so a server checking meanwhile, or after a build stopped
     * halfway, serves nothing (review, orm#156).
     *
     * @return string the build's token, which only mark() with the same token clears
     */
    public static function startBuilding(DatabaseAdapterInterface $adapter): string
    {
        $token = bin2hex(random_bytes(8));
        // Plain SQL every supported driver takes; neither table is a resource model.
        $adapter->execute('CREATE TABLE IF NOT EXISTS ' . self::BUILD_TABLE . ' (owner VARCHAR(32) NOT NULL)');
        // One statement moves an existing row, so no moment leaves the table empty.
        $moved = $adapter->execute('UPDATE ' . self::BUILD_TABLE . ' SET owner = :owner', ['owner' => $token])->rowCount;
        if ($moved === 0) {
            $adapter->execute('INSERT INTO ' . self::BUILD_TABLE . ' (owner) VALUES (:owner)', ['owner' => $token]);
        }
        $adapter->execute('DROP TABLE IF EXISTS ' . self::MARKER_TABLE);

        return $token;
    }

    /**
     * The build is done: the mark written, then the build's row cleared, by its own token only.
     *
     * @throws \RuntimeException when another run took the database over meanwhile: its row stays,
     *     so nothing is served until that run marks it
     */
    public static function mark(DatabaseAdapterInterface $adapter, string $token, \DateTimeImmutable $at): void
    {
        $adapter->execute('CREATE TABLE IF NOT EXISTS ' . self::MARKER_TABLE . ' (built_at VARCHAR(32) NOT NULL)');
        // One transaction: the build's row goes and the mark comes together. A worker that reads
        // only the mark (a release before the build row) and one that reads both never disagree,
        // however the build stops (review, orm#157). The DDL above commits on its own, so it is
        // outside; on the build's session (MySQL) or its file (SQLite), so all of it on one.
        $adapter->execute('BEGIN');
        try {
            if ($adapter->execute('DELETE FROM ' . self::BUILD_TABLE . ' WHERE owner = :owner', ['owner' => $token])->rowCount === 0) {
                throw new \RuntimeException('another preview:database run took this database over; that run marks it when it is done');
            }
            $adapter->execute('DELETE FROM ' . self::MARKER_TABLE);
            $adapter->execute('INSERT INTO ' . self::MARKER_TABLE . ' (built_at) VALUES (:at)', ['at' => $at->format(DATE_ATOM)]);
            $adapter->execute('COMMIT');
        } catch (\Throwable $e) {
            try {
                $adapter->execute('ROLLBACK');
            } catch (\Throwable) {
                // A session that died took its transaction with it.
            }
            throw $e;
        }
    }

    /** @param list<string> $tables */
    private static function hasRow(DatabaseAdapterInterface $adapter, array $tables, string $table): bool
    {
        if (!in_array($table, $tables, true)) {
            return false;
        }
        $count = $adapter->execute('SELECT COUNT(*) AS n FROM ' . $table)->fetchOne()['n'] ?? 0;

        return is_numeric($count) && (int) $count > 0;
    }
}
