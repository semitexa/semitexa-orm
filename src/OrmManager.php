<?php

declare(strict_types=1);

namespace Semitexa\Orm;

use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Attribute\SelfManagedTable;
use Semitexa\Core\Environment;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Orm\Adapter\ConnectCircuitBreaker;
use Semitexa\Orm\Adapter\ConnectionPool;
use Semitexa\Orm\Adapter\ConnectionPoolInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Adapter\MysqlAdapter;
use Semitexa\Orm\Adapter\QueryRecorder;
use Semitexa\Orm\Adapter\NullConnectionPool;
use Semitexa\Orm\Adapter\SingleConnectionPool;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Application\Service\Schema\SqliteSchemaComparator;
use Semitexa\Orm\Domain\Model\OrmBootstrapReport;
use Semitexa\Orm\Application\Service\OrmBootstrapValidator;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelHydrator;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelRelationLoader;
use Semitexa\Orm\Application\Service\Mapping\MapperRegistry;
use Semitexa\Orm\Metadata\ResourceModelMetadataRegistry;
use Semitexa\Orm\Application\Service\Persistence\AggregateWriteEngine;
use Semitexa\Orm\Query\ResourceModelQuery;
use Semitexa\Orm\Repository\DomainRepository;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Application\Service\Schema\SchemaComparator;
use Semitexa\Orm\Domain\Contract\SchemaComparatorInterface;
use Semitexa\Orm\Application\Service\Sync\AuditLogger;
use Semitexa\Orm\Application\Service\Sync\SeedRunner;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Application\Service\Transaction\TransactionAwareAdapter;
use Semitexa\Orm\Application\Service\Transaction\TransactionManager;

class OrmManager
{
    private ClassDiscovery $classDiscovery;
    private ?ConnectionPoolInterface $pool = null;

    private ?ConnectCircuitBreaker $connectBreaker = null;
    private ?DatabaseAdapterInterface $adapter = null;
    private ?SchemaCollector $schemaCollector = null;
    private ?SchemaComparatorInterface $schemaComparator = null;
    private ?SyncEngine $syncEngine = null;
    private ?TransactionManager $transactionManager = null;
    private ?TransactionAwareAdapter $transactionAwareAdapter = null;
    private ?SeedRunner $seedRunner = null;
    private ?MapperRegistry $mapperRegistry = null;
    private ?ResourceModelMetadataRegistry $resourceModelMetadataRegistry = null;
    private ?ResourceModelHydrator $resourceModelHydrator = null;
    private ?ResourceModelRelationLoader $resourceModelRelationLoader = null;
    private ?AggregateWriteEngine $aggregateWriteEngine = null;
    private ?OrmBootstrapValidator $bootstrapValidator = null;

    /**
     * Lazy resolver for the default EventDispatcher, set once per worker at bootstrap
     * by the framework container (see ContainerFactory). It is invoked lazily — at
     * first write-engine construction — because the dispatcher is a discovered service
     * that only exists after the container is built, whereas the default OrmManager is
     * constructed during bootstrap (before build). This makes EVERY default OrmManager
     * carry the dispatcher: the explicit ConnectionRegistry::manager() instance AND any
     * bare `new OrmManager()` repository fallback — without a compile-time coupling from
     * orm to the core container.
     *
     * @var (\Closure(): ?EventDispatcherInterface)|null
     */
    private static ?\Closure $defaultEventDispatcherResolver = null;

    public function __construct(
        ?ClassDiscovery $classDiscovery = null,
        private readonly ?ConnectionConfig $config = null,
        private readonly string $connectionName = 'default',
        private readonly ?EventDispatcherInterface $events = null,
    ) {
        $this->classDiscovery = $classDiscovery ?? new ClassDiscovery();
    }

    public function getClassDiscovery(): ClassDiscovery
    {
        return $this->classDiscovery;
    }

    /** A manager of its own for the same database, under another connection name: its own pool, its own sessions. */
    public function sibling(string $connectionName): self
    {
        return new self($this->classDiscovery, $this->config, $connectionName, $this->events);
    }

    public function getAdapter(): DatabaseAdapterInterface
    {
        // A request-time getAdapter() may hold an adapter built at bootstrap over a
        // stale SingleConnectionPool. Re-check before handing it out: the upgrade
        // nulls $this->adapter so it rebuilds below over the coroutine-safe pool.
        if ($this->adapter !== null && $this->pool !== null) {
            $this->ensureCoroutineSafePool();
        }

        if ($this->adapter === null) {
            $driver = $this->resolveDriver();

            if ($driver === 'sqlite') {
                $this->adapter = $this->createSqliteAdapter();
            } else {
                $this->adapter = new MysqlAdapter($this->getPool(), $this->connectionName);
            }
        }

        return $this->adapter;
    }

    /**
     * Start recording executed queries, for development tooling.
     *
     * Off by default and never enabled by the framework itself. The recorded log
     * is an unbounded in-memory array, so this is only safe for the span of one
     * request a developer is deliberately inspecting — {@see drainQueryLog()}
     * both reads and clears it.
     *
     * IMPORTANT: an OrmManager lives for the whole worker, and so does this flag.
     * Under concurrent load a trace would therefore also capture queries issued by
     * other coroutines on the same worker. That is acceptable for the one-developer
     * one-request case this exists for, and wrong for anything else — which is why
     * nothing in the framework turns it on.
     */
    public function enableQueryLog(): void
    {
        QueryRecorder::start();
    }

    /**
     * Read and clear the recorded queries. Returns an empty list when recording
     * was never started.
     *
     * @return list<array{sql: string, params: array<mixed>, timeMs: float}>
     */
    public function drainQueryLog(): array
    {
        return QueryRecorder::drain();
    }

    /**
     * Stop recording and drop the wrapper, so the unbounded log cannot keep
     * growing once the request that asked for it has finished.
     */
    public function disableQueryLog(): void
    {
        QueryRecorder::stop();
    }

    public function getPool(): ConnectionPoolInterface
    {
        if ($this->pool === null) {
            $driver = $this->resolveDriver();

            if (!DialectResolver::forDriver($driver)->usesConnectionPool()) {
                throw new \LogicException('getPool() is not applicable for SQLite adapter. Use getAdapter() directly.');
            }

            return $this->pool = $this->createPool();
        }

        $this->ensureCoroutineSafePool();

        return $this->pool ?? throw new \LogicException('The connection pool was dropped while it was being healed.');
    }

    public function getSchemaCollector(): SchemaCollector
    {
        if ($this->schemaCollector === null) {
            $this->schemaCollector = new SchemaCollector(
                $this->classDiscovery,
                $this->resolveDriver(),
                $this->connectionName,
            );
        }

        return $this->schemaCollector;
    }

    public function getSchemaComparator(): SchemaComparatorInterface
    {
        // Like getTransactionManager(): a comparator memoized at bootstrap
        // captured an adapter over a possibly-stale SingleConnectionPool, and
        // the sync/migration path reaches it without ever passing through
        // getPool()/getAdapter() — so re-check here or the self-heal never
        // fires for it. The swap nulls $this->schemaComparator, and the block
        // below rebuilds it over the healed adapter.
        if ($this->schemaComparator !== null && $this->pool !== null) {
            $this->ensureCoroutineSafePool();
        }

        if ($this->schemaComparator === null) {
            if ($this->resolveDriver() === 'sqlite') {
                $this->schemaComparator = new SqliteSchemaComparator(
                    $this->getAdapter(),
                    $this->resolveIgnoreTables(),
                );
            } else {
                $this->schemaComparator = new SchemaComparator(
                    $this->getAdapter(),
                    $this->getDatabaseName(),
                    $this->resolveIgnoreTables(),
                );
            }
        }

        return $this->schemaComparator;
    }

    public function getSyncEngine(): SyncEngine
    {
        // Same self-heal re-check as getTransactionManager(): the sync flows
        // (orm:sync, the update-system migration gateway) reach this engine
        // via getSchemaCollector()/getSchemaComparator() and never touch
        // getPool()/getAdapter() after memoization, so an engine built during
        // bootstrap over a stale SingleConnectionPool would be served into
        // coroutine context unhealed. ensureCoroutineSafePool() nulls
        // $this->syncEngine on a swap; the block below rebuilds it over the
        // healed pool + adapter.
        if ($this->syncEngine !== null && $this->pool !== null) {
            $this->ensureCoroutineSafePool();
        }

        if ($this->syncEngine === null) {
            $historyDir = ProjectRoot::get() . '/var/migrations/history';
            // The pool lets execute() pin ONE dedicated connection for a whole
            // DDL plan (BEGIN/DDL/COMMIT must share a connection; a pooled
            // adapter would spread them and return an open-tx connection to the
            // pool). SQLite has no pool — its adapter already owns a single PDO.
            $this->syncEngine = new SyncEngine(
                $this->getAdapter(), new AuditLogger($historyDir),
                DialectResolver::forDriver($this->resolveDriver())->usesConnectionPool() ? $this->getPool() : null,
                $this->connectionName,
            );
        }

        return $this->syncEngine;
    }

    /**
     * The adapter for the repository READ path: routes queries to the current
     * coroutine's transaction connection when one is active, so reads inside
     * TransactionManager::run() see their own uncommitted writes and never
     * borrow a second pooled connection while holding the first. Resolves the
     * real adapter/manager lazily per call, so pool self-heal is honored.
     * NOT used for getAdapter() consumers — they dialect-branch on the
     * concrete adapter class (see TransactionAwareAdapter docblock).
     */
    public function getQueryAdapter(): TransactionAwareAdapter
    {
        return $this->transactionAwareAdapter ??= new TransactionAwareAdapter(
            fn (): DatabaseAdapterInterface => $this->getAdapter(),
            fn (): TransactionManager => $this->getTransactionManager(),
        );
    }

    public function getTransactionManager(): TransactionManager
    {
        // A memoized TransactionManager may wrap an adapter/pool built at bootstrap
        // over a stale SingleConnectionPool (before Swoole hooks were enabled). Like
        // getPool()/getAdapter(), re-check before handing it out so a request that
        // enters through the transaction path also self-heals onto the
        // coroutine-safe pool. ensureCoroutineSafePool() preserves the
        // active-transaction guard and nulls $this->transactionManager on a swap,
        // so the block below rebuilds it over the fresh pool + adapter.
        if ($this->transactionManager !== null) {
            $this->ensureCoroutineSafePool();
        }

        if ($this->transactionManager === null) {
            $driver = $this->resolveDriver();

            // SQLite: TransactionManager takes a dedicated SQLite code path
            // and does not actually consult the pool — supply a named
            // NullConnectionPool so any accidental pop() throws loudly.
            $pool = DialectResolver::forDriver($driver)->usesConnectionPool()
                ? $this->getPool()
                : new NullConnectionPool();

            $this->transactionManager = new TransactionManager(
                $pool,
                $this->getAdapter(),
                connectionName: $this->connectionName,
            );
        }

        return $this->transactionManager;
    }

    public function getSeedRunner(): SeedRunner
    {
        if ($this->seedRunner === null) {
            $this->seedRunner = new SeedRunner($this->getAdapter(), $this->classDiscovery, $this->connectionName);
        }

        return $this->seedRunner;
    }

    public function getMapperRegistry(): MapperRegistry
    {
        if ($this->mapperRegistry === null) {
            // Build FIRST, memoize LAST. build() walks the classmap through
            // ClassDiscovery, whose autoloads are file IO — a coroutine
            // SUSPENSION point under SWOOLE_HOOK_ALL. Memoizing the empty
            // registry before build() (the old order) let a concurrent
            // coroutine on the same manager observe a half-built registry and
            // die with MissingMapperException — reproduced as intermittent
            // 500s on the first concurrent burst after a worker boot. Losing
            // the ??= race is fine: both registries are complete, the first
            // one wins, the duplicate is GC'd.
            $registry = new MapperRegistry($this->classDiscovery);
            $registry->build();
            $this->mapperRegistry ??= $registry;
        }

        return $this->mapperRegistry;
    }

    public function getResourceModelMetadataRegistry(): ResourceModelMetadataRegistry
    {
        if ($this->resourceModelMetadataRegistry === null) {
            $this->resourceModelMetadataRegistry = new ResourceModelMetadataRegistry();
        }

        return $this->resourceModelMetadataRegistry;
    }

    public function getResourceModelHydrator(): ResourceModelHydrator
    {
        if ($this->resourceModelHydrator === null) {
            $this->resourceModelHydrator = new ResourceModelHydrator(
                metadataRegistry: $this->getResourceModelMetadataRegistry(),
            );
        }

        return $this->resourceModelHydrator;
    }

    public function getResourceModelRelationLoader(): ResourceModelRelationLoader
    {
        if ($this->resourceModelRelationLoader === null) {
            $this->resourceModelRelationLoader = new ResourceModelRelationLoader(
                $this->getQueryAdapter(),
                $this->getResourceModelHydrator(),
                $this->getResourceModelMetadataRegistry(),
            );
        }

        return $this->resourceModelRelationLoader;
    }

    public function getAggregateWriteEngine(): AggregateWriteEngine
    {
        if ($this->aggregateWriteEngine === null) {
            $this->aggregateWriteEngine = new AggregateWriteEngine(
                $this->getAdapter(),
                $this->getResourceModelHydrator(),
                $this->getResourceModelMetadataRegistry(),
                // Lazy on purpose: this engine is memoized, and a dispatcher
                // captured here freezes whatever was resolvable at FIRST write —
                // in CLI workers that is before any bootstrap registered the
                // resolver, silently killing auto-publish for the whole process.
                fn (): ?EventDispatcherInterface => $this->getEventDispatcher(),
                // Lazy for the same reason: getTransactionManager() self-heals
                // onto a fresh pool; a manager captured at first write would
                // pin the stale one.
                fn (): TransactionManager => $this->getTransactionManager(),
            );
        }

        return $this->aggregateWriteEngine;
    }

    /**
     * Register the lazy default EventDispatcher resolver (framework bootstrap only).
     * Invoked once per worker by ContainerFactory once the container can resolve
     * EventDispatcherInterface. Pass null to clear (tests).
     *
     * @param (\Closure(): ?EventDispatcherInterface)|null $resolver
     */
    public static function setDefaultEventDispatcherResolver(?\Closure $resolver): void
    {
        self::$defaultEventDispatcherResolver = $resolver;
    }

    /**
     * Resolve the EventDispatcher this manager dispatches resource-changed events
     * through: an explicitly injected one wins (P2's ctor param / direct tests),
     * otherwise the framework's lazy default resolver (the bootstrap-wired one),
     * otherwise null (no container bootstrapped → dispatch stays a silent no-op,
     * exactly as before this brick).
     */
    public function getEventDispatcher(): ?EventDispatcherInterface
    {
        if ($this->events !== null) {
            return $this->events;
        }

        if (self::$defaultEventDispatcherResolver !== null) {
            return (self::$defaultEventDispatcherResolver)();
        }

        return null;
    }

    public function getBootstrapValidator(): OrmBootstrapValidator
    {
        if ($this->bootstrapValidator === null) {
            $this->bootstrapValidator = new OrmBootstrapValidator(
                classDiscovery: $this->classDiscovery,
                metadataRegistry: $this->getResourceModelMetadataRegistry(),
                mapperRegistry: $this->getMapperRegistry(),
            );
        }

        return $this->bootstrapValidator;
    }

    public function validateBootstrap(): OrmBootstrapReport
    {
        return $this->getBootstrapValidator()->validate();
    }

    /**
     * A query over a resource model alone (a read that projects rows itself, no
     * domain model); state the tenant scope for a tenant-scoped model.
     *
     * @param class-string $resourceModelClass
     */
    public function query(string $resourceModelClass): ResourceModelQuery
    {
        return new ResourceModelQuery(
            $resourceModelClass,
            $this->getQueryAdapter(),
            $this->getResourceModelHydrator(),
            $this->getResourceModelRelationLoader(),
            $this->getResourceModelMetadataRegistry(),
            mapperRegistry: $this->getMapperRegistry(),
        );
    }

    /**
     * @param class-string $resourceModelClass
     * @param class-string $domainModelClass
     *
     * @api
     */
    public function repository(string $resourceModelClass, string $domainModelClass): DomainRepository
    {
        return new DomainRepository(
            resourceModelClass: $resourceModelClass,
            domainModelClass: $domainModelClass,
            adapter: $this->getQueryAdapter(),
            mapperRegistry: $this->getMapperRegistry(),
            hydrator: $this->getResourceModelHydrator(),
            relationLoader: $this->getResourceModelRelationLoader(),
            metadataRegistry: $this->getResourceModelMetadataRegistry(),
            writeEngine: $this->getAggregateWriteEngine(),
        );
    }

    public function getDatabaseName(): string
    {
        if ($this->config !== null) {
            if ($this->config->driver === 'sqlite') {
                return $this->config->sqliteMemory
                    ? ':memory:'
                    : (($this->config->sqlitePath ?? '') !== '' ? (string) $this->config->sqlitePath : ProjectRoot::get() . '/var/database/semitexa.sqlite'); // the adapter's file
            }

            return $this->config->database;
        }

        if ($this->resolveDriver() === 'sqlite') {
            $memory = Environment::getEnvValue('DB_SQLITE_MEMORY');
            if (in_array(strtolower((string) $memory), ['1', 'true', 'yes'], true)) {
                return ':memory:';
            }

            $path = Environment::getEnvValue('DB_SQLITE_PATH'); // as the adapter reads it: unset or empty is the default file
            return $path === null || $path === '' ? ProjectRoot::get() . '/var/database/semitexa.sqlite' : $path;
        }

        return Environment::getEnvValue('DB_DATABASE', 'semitexa') ?? 'semitexa';
    }

    public function shutdown(): void
    {
        $this->pool?->close();
        $this->pool = null;
        $this->adapter = null;
        // An explicit teardown starts over: the next getPool() makes a fresh
        // connect attempt instead of inheriting an open circuit.
        $this->connectBreaker = null;
    }

    /**
     * Destructors run wherever GC happens to fire — mid-container-build, in
     * another coroutine burst's world, or with no coroutine at all — and a
     * Swoole Channel touched from the wrong context raises a C-level
     * "must call constructor first" fatal that BYPASSES try/catch (and,
     * inside a destructor, is uncatchable by any frame). So the destructor
     * only DROPS references: releasing the Channel lets refcounting free the
     * queued PDO connections exactly as a drain would, minus the fatal.
     * Deliberate teardown at a known-safe point stays {@see shutdown()}.
     */
    public function __destruct()
    {
        $this->pool = null;
        $this->adapter = null;
    }

    /**
     * Run a callback with a managed OrmManager instance.
     * shutdown() is guaranteed via finally — even if the callback throws.
     *
     * @template T
     * @param callable(OrmManager): T $callback
     * @return T
     */
    public static function run(callable $callback): mixed
    {
        $orm = new self();
        try {
            return $callback($orm);
        } finally {
            $orm->shutdown();
        }
    }

    /**
     * Tables sync must not consider for dropping.
     *
     * Two sources, merged. `ORM_IGNORE_TABLES` is the operator-level escape
     * hatch for tables belonging to something outside Semitexa. `#[SelfManagedTable]`
     * is the package-level statement of ownership, for tables a Semitexa package
     * creates and migrates itself and which therefore have no `#[FromTable]`
     * resource to claim them.
     *
     * Without the second source, such a table is indistinguishable from one
     * abandoned by a deleted resource, so every sync marks it deprecated and the
     * next destructive run drops it — silently, since the marker is only a
     * comment.
     *
     * @return list<string>
     */
    private function resolveIgnoreTables(): array
    {
        $tables = [];

        $raw = Environment::getEnvValue('ORM_IGNORE_TABLES', '');
        if ($raw !== '') {
            // Filter on emptiness explicitly: a bare array_filter() would also
            // drop a table literally named "0".
            $tables = array_filter(
                array_map('trim', explode(',', $raw)),
                static fn (string $table): bool => $table !== '',
            );
        }

        foreach ($this->discoverSelfManagedTables() as $table) {
            $tables[] = $table;
        }

        return array_values(array_unique(array_filter(
            $tables,
            static fn (string $table): bool => $table !== '',
        )));
    }

    /** @return list<string> */
    private function discoverSelfManagedTables(): array
    {
        $tables = [];

        try {
            // The configured instance, not a fresh default: a caller with custom
            // discovery roots finds its #[FromTable] resources through this one,
            // and ownership declarations must be found the same way or the two
            // views of the codebase disagree — silently re-exposing the bug this
            // attribute exists to fix.
            $classes = $this->classDiscovery->findClassesWithAttribute(SelfManagedTable::class);
        } catch (\Throwable) {
            // Not failing the whole sync: the env list, plus the tables orm owns itself, which a
            // DROP must never reach whatever discovery does (a preview's mark, review orm#157).
            return \Semitexa\Orm\Application\Service\Preview\PreviewDatabase::TABLES;
        }

        foreach ($classes as $class) {
            // class_exists() also narrows string to class-string for static
            // analysis, and skips anything discovery listed that cannot load.
            if (!class_exists($class)) {
                continue;
            }

            foreach ((new \ReflectionClass($class))->getAttributes(SelfManagedTable::class) as $attribute) {
                $table = trim($attribute->newInstance()->table);
                if ($table !== '') {
                    $tables[] = $table;
                }
            }
        }

        return $tables;
    }

    /**
     * PDO options for pooled MySQL connections.
     *
     * ATTR_TIMEOUT is the CONNECT timeout for pdo_mysql: without it a
     * hung/unreachable server parks the connecting coroutine indefinitely
     * while it holds a claimed pool slot (the pop() timeout protects waiters,
     * never the holder).
     *
     * The query ceiling is deliberately NOT here. It cannot ride
     * MYSQL_ATTR_INIT_COMMAND: the session variable's name is flavor-specific,
     * and an init command naming an unknown one fails inside the PDO
     * constructor, so every pooled and warm-up connection would throw. It is
     * applied after connect instead — see {@see applyQueryTimeout()}.
     * $queryTimeout is still accepted so both halves of the timeout contract
     * read as one call signature, and so this docblock is where the next
     * reader looks before re-adding the init command.
     *
     * Residual risk either way: pdo_mysql has no client-side READ timeout, so
     * a network black-hole mid-query is bounded only by TCP keepalive.
     *
     * @param float $queryTimeout Intentionally unused — see above.
     *
     * @return array<int, mixed>
     */
    public static function pdoOptions(float $connectTimeout, float $queryTimeout): array
    {
        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ] + (class_exists(\Pdo\Mysql::class) ? [\Pdo\Mysql::ATTR_FOUND_ROWS => true] : []); // matched rows: UpdateQuery::execute()

        if ($connectTimeout > 0) {
            $options[\PDO::ATTR_TIMEOUT] = max(1, (int) ceil($connectTimeout));
        }

        return $options;
    }

    /**
     * Apply the per-session query ceiling to a freshly opened connection.
     *
     * NOT a MYSQL_ATTR_INIT_COMMAND: the variable's name differs by server
     * flavor, and an init command naming an unknown variable fails INSIDE the
     * PDO constructor — every pooled and warm-up connection would throw, so an
     * opt-in timeout knob would cost a MariaDB deployment all database access.
     * ATTR_SERVER_VERSION comes from the connection handshake, so choosing the
     * statement here costs no extra round trip.
     *
     * MySQL 5.7.8+ : max_execution_time, milliseconds, SELECT-only.
     * MariaDB 10.1+: max_statement_time, SECONDS (fractional allowed).
     *
     * Failure is logged and swallowed: an unusable ceiling is a degraded
     * safeguard, not a reason to refuse the connection.
     */
    public static function applyQueryTimeout(\PDO $pdo, float $queryTimeout): void
    {
        if ($queryTimeout <= 0) {
            return;
        }

        try {
            $rawVersion = $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
        } catch (\Throwable) {
            return;
        }

        if (!is_scalar($rawVersion)) {
            return;
        }

        $version = (string) $rawVersion;

        $isMariaDb = stripos($version, 'mariadb') !== false;

        if ($isMariaDb) {
            $statement = sprintf('SET SESSION max_statement_time=%F', $queryTimeout);
        } else {
            // MySQL below 5.7.8 has no equivalent — leave it unset rather than
            // failing the connection.
            if (version_compare(self::numericServerVersion($version), '5.7.8', '<')) {
                return;
            }

            // Never round down to 0: MySQL reads max_execution_time=0 as
            // "no limit", so a sub-millisecond ceiling would silently mean
            // none at all. Same rule as ATTR_TIMEOUT's max(1, ceil(...)).
            $statement = sprintf('SET SESSION max_execution_time=%d', max(1, (int) round($queryTimeout * 1000)));
        }

        try {
            $pdo->exec($statement);
        } catch (\Throwable $e) {
            StaticLoggerBridge::warning('orm', 'Could not apply the query timeout for this connection.', [
                'server_version' => $version,
                'statement' => $statement,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Leading dotted version from a server version string ("8.0.35-log" -> "8.0.35"). */
    private static function numericServerVersion(string $version): string
    {
        return preg_match('/^(\d+\.\d+\.\d+)/', $version, $m) === 1 ? $m[1] : '0.0.0';
    }

    private function createPool(): ConnectionPoolInterface
    {
        // Ensure Swoole workers/coroutines resolve DB_* values from the project env files.
        if (class_exists(\Swoole\Coroutine::class, false)) {
            ProjectRoot::reset();
            Environment::syncEnvFromFiles();
        }

        if ($this->config !== null) {
            $host = $this->config->cliHost && !$this->isRunningInDocker()
                ? $this->config->cliHost
                : $this->config->host;
            $port = $this->config->cliPort && !$this->isRunningInDocker()
                ? $this->config->cliPort
                : $this->config->port;
            $database = $this->config->database;
            $username = $this->config->username;
            $password = $this->config->password;
            $charset = $this->config->charset;
            $poolSize = $this->config->poolSize;
            $connectTimeout = $this->config->connectTimeout;
            $queryTimeout = $this->config->queryTimeout;
            $connectFailureCooldown = $this->config->connectFailureCooldown;
        } else {
            $host = $this->resolveDbEndpoint('HOST', '127.0.0.1');
            $port = $this->resolveDbEndpoint('PORT', '3306');
            $database = Environment::getEnvValue('DB_DATABASE', 'semitexa');
            $username = Environment::getEnvValue('DB_USERNAME') ?? Environment::getEnvValue('DB_USER', 'root');
            $password = Environment::getEnvValue('DB_PASSWORD', '');
            $charset = Environment::getEnvValue('DB_CHARSET', 'utf8mb4');
            $poolSize = (int) Environment::getEnvValue('DB_POOL_SIZE', '10');
            // Via ConnectionConfig's parser: a present-but-empty
            // DB_CONNECT_TIMEOUT returns '' (so ?? never fires) and casts to
            // 0.0, which PDO reads as "wait forever" — silently restoring the
            // hung-server failure the timeout exists to prevent.
            $connectTimeout = ConnectionConfig::parseTimeoutValue(Environment::getEnvValue('DB_CONNECT_TIMEOUT'), 5.0);
            $queryTimeout = ConnectionConfig::parseTimeoutValue(Environment::getEnvValue('DB_QUERY_TIMEOUT'), 0.0);
            $connectFailureCooldown = ConnectionConfig::parseTimeoutValue(Environment::getEnvValue('DB_CONNECT_FAILURE_COOLDOWN'), 2.0);
        }

        $dsn = "mysql:host={$host};port={$port};dbname={$database};charset={$charset}";

        $options = self::pdoOptions($connectTimeout, $queryTimeout);
        $factory = static function () use ($dsn, $username, $password, $options, $queryTimeout): \PDO {
            $pdo = \Semitexa\Orm\Adapter\MySqlSessionTimeZone::applyTo(new \PDO($dsn, $username, $password, $options));
            self::applyQueryTimeout($pdo, $queryTimeout);

            return $pdo;
        };

        // Fail fast while the database is down instead of paying a full
        // connect (up to DB_CONNECT_TIMEOUT) on every request. Kept on the
        // manager so a pool swap (ensureCoroutineSafePool) keeps its state.
        $this->connectBreaker ??= new ConnectCircuitBreaker(
            $connectFailureCooldown,
            max($connectTimeout, 1.0) + $connectFailureCooldown,
        );
        $factory = $this->connectBreaker->wrap($factory);

        if ($this->shouldUseCoroutinePool()) {
            return new ConnectionPool($poolSize, $factory, $this->connectionName);
        }

        return new SingleConnectionPool($factory, $this->connectionName);
    }

    /**
     * Whether the coroutine-safe ConnectionPool should back this manager.
     *
     * True under a running Swoole server, where PDO sockets are coroutine-hooked
     * (enableCoroutine(SWOOLE_HOOK_ALL) normally runs once in the master before
     * workers fork, so the flag is inherited at WorkerStart). getHookFlags() !== 0
     * is the causally-exact "server present" signal and is independent of the
     * current coroutine id. getCid() >= 0 is the in-coroutine fast-path. True CLI
     * (no server, hooks off, getCid() === -1) falls through to the single shared
     * connection, which is correct there.
     *
     * This is evaluated both at pool construction AND on every subsequent
     * getPool()/getAdapter() (see ensureCoroutineSafePool) so a SingleConnectionPool
     * cached before the runtime came up can still be upgraded once it is live.
     */
    private function shouldUseCoroutinePool(): bool
    {
        return class_exists(\Swoole\Coroutine::class, false)
            && (
                \Swoole\Coroutine::getCid() >= 0
                || (class_exists(\Swoole\Runtime::class, false)
                    && \Swoole\Runtime::getHookFlags() !== 0)
            );
    }

    /**
     * Self-heal a stale pool SELECTION.
     *
     * createPool() may cache the non-coroutine SingleConnectionPool if the very
     * first getPool()/getAdapter() ran before SWOOLE_HOOK_ALL was applied — e.g.
     * master-side warmup before fork, which then inherits the wrong pool into
     * every worker. That choice is otherwise frozen for the worker's life, and
     * SingleConnectionPool gives no true pooling under load. Once the coroutine
     * runtime is live, swap in the real ConnectionPool and drop every memoized
     * service that captured the old pool (directly or via the old adapter) so the
     * next access rebuilds against it.
     *
     * Never runs mid-transaction — yanking the pool out from under an open
     * transaction would orphan its connection.
     */
    private function ensureCoroutineSafePool(): void
    {
        if (! $this->pool instanceof SingleConnectionPool) {
            return;
        }

        if (! $this->shouldUseCoroutinePool()) {
            return;
        }

        // TransactionManager::isActive() is COROUTINE-LOCAL: it answers for
        // the coroutine asking for the swap, not for the worker. Coroutine A
        // can be mid-query on the old pool while coroutine B reaches this
        // getter, sees no transaction of its own, and closes A's connection
        // out from under it. The pool itself is the only worker-wide witness,
        // so ask it whether anyone still holds the connection; the swap is
        // simply deferred to whoever asks next once the pool is quiescent.
        if ($this->transactionManager !== null && $this->transactionManager->isActive()) {
            return;
        }

        if ($this->pool->hasOutstandingBorrow()) {
            return;
        }

        $this->pool->close();
        $this->pool = $this->createPool();

        // Every field below captured the old pool, directly or via the old adapter.
        $this->adapter                      = null;
        $this->schemaComparator             = null;
        $this->syncEngine                   = null;
        $this->transactionManager           = null;
        $this->seedRunner                   = null;
        $this->resourceModelRelationLoader  = null;
        $this->aggregateWriteEngine         = null;
    }

    /** When running on host (CLI), use DB_CLI_* so GUI/CLI connect to host port; inside Docker use DB_HOST/DB_PORT. */
    /** DB_HOST or DB_PORT ($what), or its DB_CLI_ twin outside Docker when that one is set. */
    private function resolveDbEndpoint(string $what, string $default): string
    {
        $cli = $this->isRunningInDocker() ? null : Environment::getEnvValue('DB_CLI_' . $what);

        return $cli !== null && $cli !== '' ? $cli : (string) Environment::getEnvValue('DB_' . $what, $default);
    }

    private function isRunningInDocker(): bool
    {
        return file_exists('/.dockerenv');
    }

    /**
     * Resolve the database driver from environment configuration.
     * Defaults to 'mysql' for backward compatibility.
     */
    /** The resolved database driver for this connection ('mysql' or 'sqlite'). */
    public function getDriver(): string
    {
        return $this->resolveDriver();
    }

    private function resolveDriver(): string
    {
        $driverSource = $this->config !== null
            ? $this->config->driver
            : (Environment::getEnvValue('DB_DRIVER', 'mysql') ?? 'mysql');
        $driver = strtolower($driverSource);

        return match ($driver) {
            'mysql', 'sqlite' => $driver,
            default => throw new \InvalidArgumentException(
                "Unsupported DB driver '{$driver}'. Expected 'mysql' or 'sqlite'.",
            ),
        };
    }

    /**
     * Create a SQLite adapter based on environment configuration.
     *
     * Supports:
     * - DB_SQLITE_PATH: absolute or relative path to SQLite file
     * - DB_SQLITE_MEMORY: if set to "1" or "true", use in-memory database
     */
    private function createSqliteAdapter(): SqliteAdapter
    {
        if ($this->config !== null) {
            if ($this->config->sqliteMemory) {
                return new SqliteAdapter('sqlite::memory:', connectionName: $this->connectionName);
            }

            $path = $this->config->sqlitePath;
            if ($path === null || $path === '') {
                $path = ProjectRoot::get() . '/var/database/semitexa.sqlite';
            }
        } else {
            $memory = Environment::getEnvValue('DB_SQLITE_MEMORY');
            if (in_array(strtolower((string) $memory), ['1', 'true', 'yes'], true)) {
                return new SqliteAdapter('sqlite::memory:', connectionName: $this->connectionName);
            }

            $path = Environment::getEnvValue('DB_SQLITE_PATH');
            if ($path === null || $path === '') {
                $path = ProjectRoot::get() . '/var/database/semitexa.sqlite';
            }
        }

        // Ensure directory exists
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        return new SqliteAdapter("sqlite:{$path}", connectionName: $this->connectionName);
    }
}
