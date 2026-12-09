<?php

declare(strict_types=1);

namespace Semitexa\Orm\Exception;

/**
 * An update() or delete() of an aggregate with no #[Version] matched no row:
 * it was deleted or never written. It used to succeed silently
 * (tk-orm-update-delete-of-gone-row-reports-success). A tenant-scoped write
 * throws TenantScopeViolationException instead, before the statement runs: a
 * missing row and another tenant's must read the same.
 *
 * A StaleAggregateException, which already said "or the row no longer
 * exists": code that catches a stale write catches this too.
 */
final class RowNotFoundException extends StaleAggregateException
{
}
