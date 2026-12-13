<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Transaction;

use Semitexa\Orm\Adapter\DialectAwareInterface;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Adapter\SqlDialect;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\QueryResult;
use Semitexa\Orm\Adapter\ServerCapability;

/**
 * Routes each query to the current coroutine's transaction connection when a
 * transaction is active on this manager's connection, and to the pooled
 * adapter otherwise.
 *
 * Why: the repository/read path holds the pooled adapter, where every call
 * pops a DIFFERENT connection. Inside TransactionManager::run() that has two
 * failure modes: reads do not see the transaction's own uncommitted writes
 * (validation/uniqueness checks inside a tx observe pre-commit state), and a
 * coroutine holding the transaction connection pops a SECOND one — `size`
 * such coroutines exhaust the pool while each waits for a connection someone
 * else is holding.
 *
 * Both dependencies are resolved lazily per call: OrmManager's pool/adapter
 * self-heal (SingleConnectionPool → ConnectionPool upgrade) rebuilds them, and
 * a captured instance would pin the stale pre-upgrade object.
 *
 * This decorator is not what OrmManager::getAdapter() returns. That was first
 * because consumers (semitexa-update, SyncEngine, TransactionManager itself)
 * branched on `instanceof MysqlAdapter/SqliteAdapter`, which a wrapper would have
 * silently disabled. They ask DialectResolver now, and this decorator answers
 * its dialect (dialect() below), so that reason is gone; returning it from
 * getAdapter() would still be its own change. Repositories and stores' raw SQL
 * get it (OrmManager::getQueryAdapter()).
 */
final class TransactionAwareAdapter implements DialectAwareInterface, DatabaseAdapterInterface
{
    public function dialect(): SqlDialect
    {
        return DialectResolver::for(($this->adapterResolver)());
    }

    /**
     * @param \Closure(): DatabaseAdapterInterface $adapterResolver
     * @param \Closure(): ?TransactionManager $transactionsResolver
     */
    public function __construct(
        private readonly \Closure $adapterResolver,
        private readonly \Closure $transactionsResolver,
    ) {}

    public function supports(ServerCapability $capability): bool
    {
        return ($this->adapterResolver)()->supports($capability);
    }

    public function getServerVersion(): string
    {
        // Always the pooled adapter: it memoizes the version and, when cold,
        // borrows its own connection — routing this through an open transaction
        // would be harmless, but keeping it on one path keeps the tx adapter's
        // lifetime strictly inside TransactionManager::run().
        return ($this->adapterResolver)()->getServerVersion();
    }

    public function execute(string $sql, array $params = []): QueryResult
    {
        return $this->target()->execute($sql, $params);
    }

    public function query(string $sql): QueryResult
    {
        return $this->target()->query($sql);
    }

    public function lastInsertId(): string
    {
        return $this->target()->lastInsertId();
    }

    /**
     * Whether a query through this adapter runs on an open transaction's
     * connection: what a locking read needs to lock anything past itself.
     */
    public function inTransaction(): bool
    {
        return ($this->transactionsResolver)()?->currentAdapter() !== null;
    }

    private function target(): DatabaseAdapterInterface
    {
        $transactions = ($this->transactionsResolver)();

        return $transactions?->currentAdapter() ?? ($this->adapterResolver)();
    }
}
