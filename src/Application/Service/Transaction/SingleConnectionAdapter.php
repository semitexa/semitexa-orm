<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Transaction;

use Semitexa\Orm\Adapter\DialectAwareInterface;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Adapter\SqlDialect;
use Semitexa\Orm\Application\Service\Persistence\ReplicatedWriteGuard;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\ReportsOpenTransactionInterface;
use Semitexa\Orm\Adapter\DriverErrorClassifier;
use Semitexa\Orm\Adapter\QueryRecorder;
use Semitexa\Orm\Adapter\SlowQueryLog;
use Semitexa\Orm\Adapter\PreparesCachedStatements;
use Semitexa\Orm\Adapter\QueryResult;
use Semitexa\Orm\Adapter\ServerCapability;

/**
 * Adapter that wraps a single PDO connection (not a pool).
 * Used inside TransactionManager to ensure all operations run on the same connection.
 */
class SingleConnectionAdapter implements DialectAwareInterface, DatabaseAdapterInterface, ReportsOpenTransactionInterface
{
    /** A transaction's own connection: the dialect is its PDO driver's, whatever adapter opened it. */
    public function dialect(): SqlDialect
    {
        return DialectResolver::forDriver($this->driverName());
    }

    use PreparesCachedStatements;

    /**
     * Per-SQL prepared-statement cache. This adapter lives for one
     * transaction on one connection, and aggregate writes repeat the same
     * templated statements (cascade children, pivot chunks) — native
     * prepares (ATTR_EMULATE_PREPARES=false) make each prepare() a server
     * round-trip worth skipping.
     *
     * @var array<string, \PDOStatement>
     */
    private array $statements = [];

    /**
     * @param string $connectionName the connection $connection was taken from (see MysqlAdapter)
     * @param TransactionEnded|null $ended set inside a TransactionManager transaction: a
     *        deadlock or a lost connection recorded there refuses every later statement
     */
    public function __construct(
        private readonly \PDO $connection,
        private readonly string $serverVersion,
        private readonly string $connectionName = ReplicatedWriteGuard::DEFAULT_CONNECTION,
        private readonly ?TransactionEnded $ended = null,
    ) {}

    /**
     * Asked of the held connection's dialect: a SQLite version compared with
     * MySQL's 8.0 thresholds said no to AtomicDdl, and SyncEngine then replaced
     * an index outside a transaction (review, orm#145).
     */
    public function supports(ServerCapability $capability): bool
    {
        return $this->dialect()->supports($capability, $this->serverVersion);
    }

    /** Whether the held connection is inside a transaction its owner opened. */
    public function inTransaction(): bool
    {
        return $this->connection->inTransaction();
    }

    /**
     * The PDO driver under this connection ('sqlite', 'mysql'): a transaction hands the
     * engine this wrapper, which is no SqliteAdapter, so SQL that differs by dialect
     * asks here (orm-gap-1-repository-upsert).
     */
    /**
     * MySQL quoting rules for the recorded text ({@see \Semitexa\Orm\Adapter\SqlLiteralMask}):
     * the dialect that quotes names with backticks reads `"…"` as a string.
     */
    private function quotesLikeMysql(): bool
    {
        return $this->dialect()->identifierQuote() === '`';
    }

    public function driverName(): string
    {
        $driver = $this->connection->getAttribute(\PDO::ATTR_DRIVER_NAME);

        return is_string($driver) ? $driver : '';
    }

    public function getServerVersion(): string
    {
        return $this->serverVersion;
    }

    public function execute(string $sql, array $params = []): QueryResult
    {
        $this->ended?->refuseIfEnded();
        ReplicatedWriteGuard::check($sql, $this->connectionName);

        // Same recording seam as MysqlAdapter: without it, every query run
        // INSIDE a transaction was invisible to traces/profiles — exactly the
        // path you want to see when debugging a slow or deadlocking write.
        if (!QueryRecorder::isRecording() && SlowQueryLog::thresholdMs() <= 0) {
            return $this->executeUnrecorded($sql, $params);
        }

        $start = hrtime(true);
        try {
            return $this->executeUnrecorded($sql, $params);
        } finally {
            $milliseconds = (hrtime(true) - $start) / 1_000_000;
            if (QueryRecorder::isRecording()) {
                QueryRecorder::record($sql, $params, $milliseconds, $this->quotesLikeMysql());
            }
            SlowQueryLog::maybeLog($sql, $milliseconds, $this->quotesLikeMysql());
        }
    }

    /**
     * @param array<mixed> $params
     */
    private function executeUnrecorded(string $sql, array $params = []): QueryResult
    {
        $stmt = $this->statements[$sql] ?? null;
        if ($stmt === null) {
            $stmt = $this->preparedStatement($sql);
        }
        try {
            self::run($stmt, $params);
        } catch (\PDOException $e) {
            // Defensive re-prepare, gated to MySQL 1615 ("statement needs to
            // be re-prepared" — DDL invalidated the cached statement). 1615
            // fails BEFORE any row is touched and does NOT roll back the open
            // transaction, so a re-prepared retry is safe here. NEVER retry
            // other errors: a deadlock (1213) has already rolled the tx back,
            // and a blind re-execute would silently apply a partial write.
            // Recognized driver errors surface as typed exceptions so the
            // caller (TransactionManager::runWithRetry) can replay the WHOLE
            // transaction — the only correct retry unit in here.
            if (($e->errorInfo[1] ?? null) !== 1615) {
                throw $this->typed($e);
            }
            unset($this->statements[$sql]);
            $stmt = $this->preparedStatement($sql);
            try {
                self::run($stmt, $params);
            } catch (\PDOException $again) {
                throw $this->typed($again);
            }
        }

        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $rowCount = $stmt->rowCount();
        $lastInsertId = $this->connection->lastInsertId();
        $stmt->closeCursor();

        return new QueryResult(
            rows: $rows,
            rowCount: $rowCount,
            lastInsertId: $lastInsertId,
        );
    }

    /**
     * A connection that is not in ERRMODE_EXCEPTION answers false where another throws, and this adapter
     * takes any PDO: read as an empty result, a refused write looked like one that was done.
     *
     * @param array<mixed> $params
     */
    private static function run(\PDOStatement $stmt, array $params): void
    {
        if (!$stmt->execute($params)) {
            $error = $stmt->errorInfo();
            $refused = new \PDOException('The statement was refused: ' . implode(' ', array_filter($error, is_scalar(...))));
            $refused->errorInfo = $error;

            throw $refused;
        }
    }

    public function query(string $sql): QueryResult
    {
        $this->ended?->refuseIfEnded();
        ReplicatedWriteGuard::check($sql, $this->connectionName);

        if (!QueryRecorder::isRecording() && SlowQueryLog::thresholdMs() <= 0) {
            return $this->queryUnrecorded($sql);
        }

        $start = hrtime(true);
        try {
            return $this->queryUnrecorded($sql);
        } finally {
            $milliseconds = (hrtime(true) - $start) / 1_000_000;
            if (QueryRecorder::isRecording()) {
                QueryRecorder::record($sql, [], $milliseconds, $this->quotesLikeMysql());
            }
            SlowQueryLog::maybeLog($sql, $milliseconds, $this->quotesLikeMysql());
        }
    }

    private function queryUnrecorded(string $sql): QueryResult
    {
        try {
            $stmt = $this->connection->query($sql);
        } catch (\PDOException $e) {
            throw $this->typed($e);
        }

        // query() returns false instead of throwing when the connection is not
        // in ERRMODE_EXCEPTION; this adapter accepts any PDO, so without the
        // guard the fetchAll() below fatals on a bool. Same guard as
        // MysqlAdapter::queryOnPooledConnection().
        if ($stmt === false) {
            throw new \RuntimeException("Query failed: {$sql}");
        }
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $rowCount = $stmt->rowCount();
        $stmt->closeCursor();

        return new QueryResult(
            rows: $rows,
            rowCount: $rowCount,
            lastInsertId: $this->connection->lastInsertId(),
        );
    }

    /**
     * @deprecated Use QueryResult::$lastInsertId instead.
     */
    public function lastInsertId(): string
    {
        return $this->connection->lastInsertId();
    }

    /** What a nested run() on this connection shares with its outer transaction. */
    public function ended(): ?TransactionEnded
    {
        return $this->ended;
    }

    public function getConnection(): \PDO
    {
        return $this->connection;
    }

    /** The typed error, recorded first if it ended the transaction. */
    private function typed(\PDOException $e): \Throwable
    {
        $error = DriverErrorClassifier::classify($e) ?? $e;
        $this->ended?->record($error);

        return $error;
    }

    private function preparedStatement(string $sql): \PDOStatement
    {
        return $this->prepareIntoCache($this->connection, $sql, $this->statements);
    }
}
