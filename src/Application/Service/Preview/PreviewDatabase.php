<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Preview;

use Semitexa\Orm\Adapter\DatabaseAdapterInterface;

/**
 * The mark a database carries once preview:database built it from the schema and the seeds.
 *
 * A preview runs on a database nothing copied into (operator decision
 * d-20261210-cloud-preview-shape). A database with tables and no mark was made some other
 * way and may hold real rows, so a preview never drops, seeds or reuses it.
 */
final class PreviewDatabase
{
    public const MARKER_TABLE = 'semitexa_preview_database';

    /**
     * @param list<string> $tables the tables the database holds
     */
    public static function isMarked(array $tables): bool
    {
        return in_array(self::MARKER_TABLE, $tables, true);
    }

    /** @param list<string> $tables */
    public static function mayBuildOn(array $tables): bool
    {
        return $tables === [] || self::isMarked($tables);
    }

    public static function mark(DatabaseAdapterInterface $adapter, \DateTimeImmutable $at): void
    {
        // Plain SQL every supported driver takes; the table is no resource model, so no sync
        // adopts it and the next build drops it with the rest.
        $adapter->execute('CREATE TABLE ' . self::MARKER_TABLE . ' (built_at VARCHAR(32) NOT NULL)');
        $adapter->execute('INSERT INTO ' . self::MARKER_TABLE . ' (built_at) VALUES (:at)', ['at' => $at->format(DATE_ATOM)]);
    }
}
