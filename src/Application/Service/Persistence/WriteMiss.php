<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Persistence;

use Semitexa\Orm\Exception\RowNotFoundException;
use Semitexa\Orm\Exception\StaleAggregateException;

/**
 * What an UPDATE or DELETE by primary key that matched no row means.
 *
 * With a #[Version] guard: the row changed since it was read, or is gone.
 * Without one: it is gone or was never written. A tenant-scoped write never
 * gets here with a missing row: assertTargetWithinTenantScope refuses it first
 * with TenantScopeViolationException, which hides whether the row exists. The count is of rows MATCHED on both
 * drivers: SQLite counts them, and the ORM's MySQL connections set
 * ATTR_FOUND_ROWS, so an UPDATE writing the stored values is not a miss.
 */
final class WriteMiss
{
    public static function assertMatched(int $rowCount, string $verb, string $table, mixed $pk, ?int $expectedVersion): void
    {
        if ($rowCount !== 0) {
            return;
        }

        if ($expectedVersion !== null) {
            throw self::stale($verb, $table, $pk, $expectedVersion);
        }

        throw new RowNotFoundException(sprintf(
            'No row to %s in %s: pk %s matched nothing. It was deleted or never written.',
            $verb === 'updating' ? 'update' : 'delete',
            $table,
            self::show($pk),
        ));
    }

    public static function stale(string $verb, string $table, mixed $pk, int $expectedVersion): StaleAggregateException
    {
        return new StaleAggregateException(sprintf(
            'Optimistic-lock miss %s %s (pk %s, expected version %d): the row was modified concurrently or no longer exists. Re-read and retry.',
            $verb,
            $table,
            self::show($pk),
            $expectedVersion,
        ));
    }

    private static function show(mixed $pk): string
    {
        return is_scalar($pk) ? (string) $pk : get_debug_type($pk);
    }
}
