<?php

declare(strict_types=1);

namespace Semitexa\Orm\Adapter;

/**
 * An adapter that runs every statement on one connection it holds, rather
 * than on connections taken from a pool: SQLite's one file handle per worker.
 *
 * A transaction on it is taken on that connection, serialised among the
 * worker's coroutines, and nothing is returned to a pool afterwards. It is
 * opened with the statement the adapter's dialect gives
 * (SqlDialect::beginWriteTransaction()), which is why it must say its
 * dialect: one that did not would be taken for MySQL (review, orm#140). Asked by
 * what the adapter can do, not by which database it is (tk-orm-dialect-layer).
 */
interface HoldsOneConnectionInterface extends DialectAwareInterface
{
    public function getPdo(): \PDO;
}
