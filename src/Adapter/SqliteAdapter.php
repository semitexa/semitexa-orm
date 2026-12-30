<?php

declare(strict_types=1);

namespace Semitexa\Orm\Adapter;

use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Orm\Application\Service\Persistence\ReplicatedWriteGuard;
use Semitexa\Orm\Application\Service\Transaction\SharedTestTransaction;
use Swoole\Coroutine;
/**
 * SQLite database adapter.
 *
 * Handles connection management, query execution, and capability
 * detection for SQLite databases.
 *
 * Key differences from MySQL:
 * - No connection pooling needed (single file, no network)
 * - Foreign keys must be explicitly enabled per connection
 * - SQLite version detection via sqlite_version()
 * - One writer at a time. The coroutines of a worker take turns ({@see CoroutineTurn}): a plain
 *   write made while another coroutine's transaction was open joined it on the one connection,
 *   and was undone by its rollback after its own caller had been told it was stored. In a
 *   coroutine a transaction on a file has a connection of its own, so plain reads see only what
 *   is committed. An in-memory database has one connection, and there they see it all.
 */
class SqliteAdapter implements DialectAwareInterface, DatabaseAdapterInterface, TakesTurnsToWriteInterface, ReportsOpenTransactionInterface
{
    public function dialect(): SqlDialect
    {
        return new SqliteDialect();
    }

    private string $serverVersion = '';
    private ?\PDO $connection = null;
    private ?\PDO $transactionConnection = null;
    private readonly CoroutineTurn $turn;

    /** The turn is kept for a transaction begun by a BEGIN sent as a statement (inTurn()). */
    private bool $ownBegin = false;

    /** The coroutine at whose end abandonOwnBegin() already runs. */
    private int $deferredIn = 0;

    /**
     * @param string $dsn SQLite DSN (e.g. "sqlite:/path/to/db.sqlite" or "sqlite::memory:")
     * @param array<int, mixed> $options PDO attributes, keyed by PDO::ATTR_* constants
     * @param string $connectionName the connection this adapter serves (see MysqlAdapter)
     */
    public function __construct(
        private readonly string $dsn,
        private readonly array $options = [],
        private readonly string $connectionName = ReplicatedWriteGuard::DEFAULT_CONNECTION,
    ) {
        $this->turn = new CoroutineTurn($connectionName);
    }

    public function writeTurn(): CoroutineTurn
    {
        $this->giveTurnOfEndedBegin();

        return $this->turn;
    }

    /**
     * A coroutine's transaction has a connection of its own to a file, as it has from a pool: what
     * was set on another one (a TEMP table, a PRAGMA, a function) is not there. Make it in run().
     */
    public function transactionPdo(): \PDO
    {
        $shared = SharedTestTransaction::for($this->connectionName, 'sqlite')?->connection;
        if ($shared !== null || !$this->turn->isMine() || $this->isPrivateDatabase()) {
            return $this->getPdo();
        }

        return $this->transactionConnection ??= $this->createConnection();
    }

    /** Whether a second connection would open another, empty database instead of this one. */
    private function isPrivateDatabase(): bool
    {
        return preg_match('/^sqlite:(?:$|:memory:|file::memory:|file:[^?#]*\?(?:[^#]*&)?mode=memory(?:[&#]|$))/', $this->dsn) === 1;
    }

    /**
     * Run one statement in its turn. A read waits for nobody, and neither does the holder.
     * A BEGIN sent as a statement keeps the turn until its transaction is over: given back after
     * each statement, the next in line wrote inside it, and lost that to its ROLLBACK.
     *
     * @param callable(): QueryResult $statement
     */
    private function inTurn(string $sql, callable $statement): QueryResult
    {
        if ($this->turn->isMine()) {
            try {
                return $statement();
            } finally {
                $this->giveTurnOfEndedBegin();
            }
        }
        if (self::onlyReads($sql)) {
            return $statement();
        }
        $this->giveTurnOfEndedBegin();
        $this->turn->take();
        // One open already (a test's, shared) is not this statement's.
        $openBefore = true;
        try {
            $openBefore = $this->getConnection()->inTransaction();

            return $statement();
        } finally {
            if ($openBefore || !$this->keepsTurnForItsBegin()) {
                $this->turn->give();
            }
        }
    }

    private function keepsTurnForItsBegin(): bool
    {
        if (!$this->turn->isMine() || !$this->getConnection()->inTransaction()) {
            return false;
        }
        $this->ownBegin = true;
        $cid = Coroutine::getCid();
        if (is_int($cid) && $this->deferredIn !== $cid) {
            $this->deferredIn = $cid;
            // Weakly: a coroutine that lives on must not keep an adapter shut down since open.
            $adapter = \WeakReference::create($this);
            Coroutine::defer(static function () use ($adapter): void {
                $adapter->get()?->abandonOwnBegin();
            });
        }

        return true;
    }

    /**
     * Ended through the adapter, or on getPdo() where no statement here saw it: then the next
     * coroutine to ask gives the turn back. One already waiting is not woken by that.
     */
    private function giveTurnOfEndedBegin(): void
    {
        if ($this->ownBegin && !$this->getConnection()->inTransaction()) {
            $this->ownBegin = false;
            $this->turn->end();
        }
    }

    /**
     * A coroutine that ends without ending its transaction would keep every writer waiting.
     * Runs in a defer, where a throw would end the worker.
     */
    private function abandonOwnBegin(): void
    {
        if (!$this->ownBegin || !$this->turn->isMine()) {
            return;
        }
        try {
            if ($this->getConnection()->inTransaction()) {
                $this->getConnection()->rollBack();
            }
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('A SQLite transaction its coroutine left open could not be rolled back', ['error' => $e->getMessage()]);
        } finally {
            $this->ownBegin = false;
            $this->turn->give();
        }
    }

    /**
     * A WITH reads unless it names a write anywhere: which statement follows its CTEs is not parsed,
     * so one that only mentions `delete` waits its turn, and no write is taken for a read. Of the
     * PRAGMAs only those that describe the schema read for certain.
     */
    private static function onlyReads(string $sql): bool
    {
        $statement = preg_replace('~^(?:\s+|/\*.*?\*/|--[^\n]*(?:\n|$))+~s', '', $sql) ?? $sql;

        return preg_match('/^(?:(?:SELECT|EXPLAIN)\b|PRAGMA\s+(?:\w+\.)?(?:table_x?info|index_x?info|index_list|foreign_key_list)\s*\()/i', $statement) === 1
            || (preg_match('/^WITH\b/i', $statement) === 1 && preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE(?!\s*\())\b/i', $statement) !== 1);
    }

    public function supports(ServerCapability $capability): bool
    {
        return $capability->isSupportedBySqlite();
    }

    public function getServerVersion(): string
    {
        if ($this->serverVersion === '') {
            $this->detectVersion();
        }

        return $this->serverVersion;
    }

    public function execute(string $sql, array $params = []): QueryResult
    {
        ReplicatedWriteGuard::check($sql, $this->connectionName);

        // Two boolean checks when nothing observes, which is every production
        // process with slow-query logging off. The measurement wraps the call
        // rather than living inside it so the original body keeps its own
        // early returns.
        if (!QueryRecorder::isRecording() && SlowQueryLog::thresholdMs() <= 0) {
            return $this->classified(fn (): QueryResult => $this->inTurn($sql, fn (): QueryResult => $this->executeRecorded($sql, $params)));
        }

        $start = hrtime(true);
        try {
            return $this->classified(fn (): QueryResult => $this->inTurn($sql, fn (): QueryResult => $this->executeRecorded($sql, $params)));
        } finally {
            $milliseconds = (hrtime(true) - $start) / 1_000_000;
            if (QueryRecorder::isRecording()) {
                QueryRecorder::record($sql, $params, $milliseconds);
            }
            SlowQueryLog::maybeLog($sql, $milliseconds);
        }
    }

    public function query(string $sql): QueryResult
    {
        ReplicatedWriteGuard::check($sql, $this->connectionName);

        if (!QueryRecorder::isRecording() && SlowQueryLog::thresholdMs() <= 0) {
            return $this->classified(fn (): QueryResult => $this->inTurn($sql, fn (): QueryResult => $this->queryRecorded($sql)));
        }

        $start = hrtime(true);
        try {
            return $this->classified(fn (): QueryResult => $this->inTurn($sql, fn (): QueryResult => $this->queryRecorded($sql)));
        } finally {
            $milliseconds = (hrtime(true) - $start) / 1_000_000;
            if (QueryRecorder::isRecording()) {
                QueryRecorder::record($sql, [], $milliseconds);
            }
            SlowQueryLog::maybeLog($sql, $milliseconds);
        }
    }

    /**
     * Map driver failures onto the typed hierarchy, so a SQLite write that
     * violates a constraint surfaces as ConstraintViolationException exactly
     * like the MySQL path — the behavior change is package-wide, not
     * MySQL-only. Unrecognized errors keep their original PDOException.
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function classified(callable $call): mixed
    {
        try {
            return $call();
        } catch (\PDOException $e) {
            throw DriverErrorClassifier::classify($e) ?? $e;
        }
    }

    /**
     * @param array<mixed> $params
     */
    private function executeRecorded(string $sql, array $params = []): QueryResult
    {
        $pdo = $this->getConnection();

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $rowCount = $stmt->rowCount();
        $lastInsertId = $pdo->lastInsertId() ?: '0';
        $stmt->closeCursor();

        return new QueryResult(
            rows: $rows,
            rowCount: $rowCount,
            lastInsertId: $lastInsertId,
        );
    }

    private function queryRecorded(string $sql): QueryResult
    {
        $pdo = $this->getConnection();

        $stmt = $pdo->query($sql);
        if ($stmt === false) {
            throw new \RuntimeException("Query failed: {$sql}");
        }
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $rowCount = $stmt->rowCount();
        $lastInsertId = $pdo->lastInsertId() ?: '0';
        $stmt->closeCursor();

        return new QueryResult(
            rows: $rows,
            rowCount: $rowCount,
            lastInsertId: $lastInsertId,
        );
    }

    /**
     * @deprecated Use QueryResult::$lastInsertId instead.
     */
    public function lastInsertId(): string
    {
        return '0';
    }

    /**
     * Whether the caller is inside a transaction (pdo_sqlite also reports a raw BEGIN). One another
     * coroutine began on this connection is not the caller's: SyncEngine took it for its own
     * boundary, waited for its end and then ran its DDL in none.
     */
    public function inTransaction(): bool
    {
        if ($this->turn->isAnothers() && SharedTestTransaction::for($this->connectionName, 'sqlite') === null) {
            return false;
        }

        return $this->getConnection()->inTransaction();
    }

    /**
     * Get the underlying PDO connection (useful for transactions).
     *
     * It takes no turn: a write on it beside another coroutine's transaction waits for the file's
     * lock with the whole worker. Write through execute() or TransactionManager::run().
     */
    public function getPdo(): \PDO
    {
        return $this->getConnection();
    }

    private function getConnection(): \PDO
    {
        // A test holds a transaction on this connection name: run on its
        // connection, never cache it (see SharedTestTransaction).
        $shared = SharedTestTransaction::for($this->connectionName, 'sqlite')?->connection;
        if ($shared !== null) {
            return $shared;
        }

        // Work that asks the adapter itself inside its own transaction stays in it.
        if ($this->transactionConnection !== null && $this->turn->isMine() && $this->transactionConnection->inTransaction()) {
            return $this->transactionConnection;
        }

        if ($this->connection === null) {
            $this->connection = $this->createConnection();
        }

        return $this->connection;
    }

    private function createConnection(): \PDO
    {
        $defaultOptions = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ];

        // PDO::connect(), not `new PDO`: it returns the driver subclass
        // (Pdo\Sqlite), whose createFunction() is the supported way to add a
        // SQL function. On a plain PDO the old sqliteCreateFunction() is a
        // magic driver method that some PHP 8.4 builds no longer expose.
        $pdo = \PDO::connect(
            $this->dsn,
            null,
            null,
            // `+`, not array_merge(): PDO attributes are integer keys, and
            // array_merge renumbered them 0, 1, 2 — so ERRMODE_EXCEPTION and
            // FETCH_ASSOC were never set and ATTR_TIMEOUT (2) became false: a
            // zero lock wait, "database is locked" at once (found 2026-10-02).
            $this->options + $defaultOptions,
        );

        SqliteText::register($pdo);

        // Enable foreign key constraints (disabled by default in SQLite)
        $pdo->exec('PRAGMA foreign_keys = ON');

        // Wait for a lock instead of failing at once. Set before anything that
        // can need one — unless the caller chose its own wait (PDO::ATTR_TIMEOUT
        // sets the same busy handler, and this would silently replace it).
        if (!array_key_exists(\PDO::ATTR_TIMEOUT, $this->options)) {
            $pdo->exec('PRAGMA busy_timeout = 10000');
        }

        // Enable WAL mode for better concurrent read/write performance. Only
        // when it is not WAL already: switching the journal mode takes a lock
        // of its own, and opening a connection while another process wrote
        // failed right here with "database is locked" (measured 2026-10-02,
        // parallel project-graph refreshes). WAL is persistent in the file.
        $mode = $pdo->query('PRAGMA journal_mode');
        $current = $mode === false ? '' : strtolower((string) $mode->fetchColumn());
        // An open cursor is an open read transaction: "cannot change into wal
        // mode from within a transaction" on every fresh file.
        if ($mode !== false) {
            $mode->closeCursor();
        }
        if ($current !== 'wal' && $current !== 'memory') {
            try {
                $pdo->exec('PRAGMA journal_mode = WAL');
            } catch (\PDOException $e) {
                // Another connection holds a lock on a rollback-journal file:
                // the switch fails with SQLITE_BUSY (5) / SQLITE_LOCKED (6) at
                // once, and the connection is still usable in its current mode.
                // WAL is an optimisation — the next connection switches.
                $driverCode = $e->errorInfo[1] ?? null;
                if ($driverCode !== 5 && $driverCode !== 6) {
                    throw $e;
                }
            }
        }

        return $pdo;
    }

    private function detectVersion(): void
    {
        $result = $this->query('SELECT sqlite_version()');
        $raw = $result->rows[0]['sqlite_version()'] ?? null;
        $rawString = is_scalar($raw) ? (string) $raw : '';

        if (preg_match('/^(\d+\.\d+\.\d+)/', $rawString, $matches) !== 1) {
            throw new \RuntimeException("Unable to parse SQLite server version from: {$rawString}");
        }
        // Checked before it is kept: kept first, a refused version was the
        // answer to every later call, which then refused nothing.
        self::assertSupportedVersion($matches[1]);
        $this->serverVersion = $matches[1];
    }

    /**
     * 3.41 and later: UNHEX() is built in there, and the database queue
     * transport claims with it. The image ships 3.53. Taking 3.38 meant a PHP
     * stand-in for UNHEX on 3.38-3.40 that answered TEXT where the built-in
     * answers a BLOB, so rows written on one side never matched on the other;
     * the runtime we ship never needed it.
     */
    private static function assertSupportedVersion(string $version): void
    {
        if (version_compare($version, '3.41.0', '<')) {
            throw new \RuntimeException("Semitexa ORM requires SQLite 3.41.0+ (built-in UNHEX), got {$version}.");
        }
    }
}
