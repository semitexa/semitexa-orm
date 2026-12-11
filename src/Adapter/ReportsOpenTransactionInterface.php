<?php

declare(strict_types=1);

namespace Semitexa\Orm\Adapter;

/**
 * An adapter over a connection someone else may already have opened a
 * transaction on (a held connection, or a decorator of one). Schema sync asks
 * it before its own BEGIN: that transaction is the caller's boundary, a
 * second BEGIN fails on SQLite, and a ROLLBACK would end it for the caller.
 */
interface ReportsOpenTransactionInterface
{
    public function inTransaction(): bool;
}
