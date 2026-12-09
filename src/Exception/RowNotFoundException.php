<?php

declare(strict_types=1);

namespace Semitexa\Orm\Exception;

/**
 * An update() or delete() of an aggregate with no #[Version] matched no row:
 * it was deleted, never written, or belongs to another tenant. It used to
 * succeed silently (tk-orm-update-delete-of-gone-row-reports-success).
 *
 * A StaleAggregateException, which already said "or the row no longer
 * exists": code that catches a stale write catches this too.
 */
final class RowNotFoundException extends StaleAggregateException
{
}
