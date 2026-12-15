<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Persistence;

use Semitexa\Core\Support\Row;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Orm\Domain\Enum\RelationWritePolicy;

use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\ServerCapability;
use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Exception\InvalidRelationWriteException;
use Semitexa\Orm\Exception\TenantScopeViolationException;
use Semitexa\Orm\Domain\Enum\ResourceChangeOperation;
use Semitexa\Orm\Domain\Event\ResourceChangedEvent;
use Semitexa\Orm\Domain\Model\RelationState;
use Semitexa\Orm\Domain\Model\ResourceMetadata;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelHydrator;
use Semitexa\Orm\Application\Service\Mapping\MapperRegistry;
use Semitexa\Orm\Metadata\RelationKind;
use Semitexa\Orm\Metadata\RelationMetadata;
use Semitexa\Orm\Query\DeleteQuery;
use Semitexa\Orm\Query\InsertQuery;
use Semitexa\Orm\Query\OwnerScope;
use Semitexa\Orm\Query\SystemScopeToken;
use Semitexa\Orm\Metadata\ResourceModelMetadata;
use Semitexa\Orm\Metadata\ResourceModelMetadataRegistry;
use Semitexa\Orm\Application\Service\Transaction\TransactionManager;
use Semitexa\Orm\Application\Service\Uuid7;

final class AggregateWriteEngine
{
    /** Max rows per batched pivot INSERT — keeps bound params well under driver limits. */
    private const PIVOT_INSERT_CHUNK = 500;

    /**
     * `$events` accepts a lazy `\Closure(): ?EventDispatcherInterface` besides a
     * concrete dispatcher: engines are memoized (OrmManager, DomainRepository),
     * so a dispatcher captured at construction freezes whatever was resolvable
     * at that moment. In a CLI worker (scheduler:work) the first ORM write is
     * the scheduler's own bookkeeping — long before any job registers the
     * dispatcher resolver — which silently killed auto-publish for every write
     * that followed. A closure re-resolves at each dispatch instead.
     *
     * `$transactions` accepts the same lazy-closure shape for the same reason:
     * the memoized engine must not freeze a TransactionManager built over a
     * pool that OrmManager later self-heals/swaps — resolve per write. When
     * null (hand-built engines in tests), writes run on the bare adapter with
     * NO transaction, i.e. the legacy non-atomic behaviour.
     *
     * @param EventDispatcherInterface|(\Closure(): ?EventDispatcherInterface)|null $events
     * @param TransactionManager|(\Closure(): ?TransactionManager)|null $transactions
     */
    public function __construct(
        private readonly DatabaseAdapterInterface                  $adapter,
        private readonly ResourceModelHydrator                     $hydrator,
        private readonly ?ResourceModelMetadataRegistry            $metadataRegistry = null,
        private readonly EventDispatcherInterface|\Closure|null    $events = null,
        private readonly TransactionManager|\Closure|null          $transactions = null,
    ) {}

    /**
     * Run one aggregate write atomically. The whole statement series (root
     * row + cascade-owned children + pivot sync) either commits or rolls
     * back — a mid-cascade failure can no longer leave partial rows behind.
     *
     * The work receives the TRANSACTION'S adapter: TransactionManager::run
     * binds a dedicated connection, and statements issued on the engine's own
     * pooled adapter would bypass the BEGIN entirely. Nested calls (a caller
     * already inside TransactionManager::run) become savepoints.
     *
     * @template T
     * @param callable(DatabaseAdapterInterface): T $work
     * @return T
     */
    private function atomically(callable $work): mixed
    {
        $transactions = $this->transactions instanceof \Closure ? ($this->transactions)() : $this->transactions;

        if ($transactions === null) {
            return ReplicatedWriteGuard::permit(fn (): mixed => $work($this->adapter));
        }

        return ReplicatedWriteGuard::permit(static fn (): mixed => $transactions->run($work));
    }

    /**
     * @param class-string $resourceModelClass
     */
    public function insert(
        object $domainModel,
        string $resourceModelClass,
        MapperRegistry $mapperRegistry,
        mixed $tenantValue = null,
        ?SystemScopeToken $systemScopeToken = null,
        ?OwnerScope $ownerScope = null,
    ): object
    {
        $rootResourceModel = $mapperRegistry->mapToSourceModel($domainModel, $resourceModelClass);
        $rootResourceModel = $this->write(ResourceChangeOperation::Insert, $rootResourceModel, $tenantValue, $systemScopeToken, $ownerScope);

        return $mapperRegistry->mapToDomain($rootResourceModel, $domainModel::class);
    }

    /**
     * Insert the aggregate, or update the row it collides with on $keyProperties, in one
     * statement, then read it back by the key (orm-gap-1-repository-upsert). What the key
     * must be, what an update keeps and what is refused: {@see AggregateUpsert}.
     *
     * @param class-string $resourceModelClass
     * @param list<string> $keyProperties
     */
    public function upsert(
        object $domainModel,
        string $resourceModelClass,
        MapperRegistry $mapperRegistry,
        array $keyProperties,
        mixed $tenantValue = null,
        ?SystemScopeToken $systemScopeToken = null,
    ): object {
        $resourceModel = $mapperRegistry->mapToSourceModel($domainModel, $resourceModelClass);
        $metadata = $this->metadata($resourceModel::class);
        if ($metadata->ownerPolicy !== null) {
            // The colliding row could be another owner's: its key is not theirs to update.
            throw new \LogicException(sprintf('upsert() on %s: #[OwnerScoped] models are not upserted yet; find the row, then insert() or update().', $metadata->className));
        }
        $scope = TenantWriteScope::from($tenantValue, $systemScopeToken);
        $conflict = AggregateUpsert::conflictColumns($metadata, $keyProperties, $scope->tenantColumn($metadata));
        // Only a transaction undoes a write the read-back refuses; a uuid key is a fresh one (review, orm#110).
        AggregateUpsert::requireTransaction($metadata, $this->transactions instanceof \Closure ? ($this->transactions)() : $this->transactions);
        if (($pk = $metadata->primaryKeyProperty) !== null && $metadata->column($pk)->primaryKeyStrategy === 'uuid') {
            $resourceModel = $this->reconstructWithPropertyOverride($resourceModel, $pk, '');
        }

        $written = $this->atomically(function (DatabaseAdapterInterface $adapter) use ($resourceModel, $metadata, $scope, $conflict): object {
            $resourceModel = $this->applyTenantScope($this->prepareInsertResourceModel($resourceModel), $metadata, $scope);
            $this->validateReferenceOnlyRelations($resourceModel, $metadata);
            $stored = AggregateUpsert::write($adapter, $metadata, $this->hydrator->dehydrate($resourceModel), $conflict);

            return $this->hydrator->hydrate($stored, $metadata->className);
        });
        // Data-less; the database cannot reliably say which path ran, so one Update.
        $this->dispatchResourceChanged($metadata->className, ResourceChangeOperation::Update);

        return $mapperRegistry->mapToDomain($written, $domainModel::class);
    }

    /**
     * @param class-string $resourceModelClass
     */
    public function update(
        object $domainModel,
        string $resourceModelClass,
        MapperRegistry $mapperRegistry,
        mixed $tenantValue = null,
        ?SystemScopeToken $systemScopeToken = null,
        ?OwnerScope $ownerScope = null,
    ): object
    {
        $rootResourceModel = $mapperRegistry->mapToSourceModel($domainModel, $resourceModelClass);
        $updatedResourceModel = $this->write(ResourceChangeOperation::Update, $rootResourceModel, $tenantValue, $systemScopeToken, $ownerScope);

        // On a #[Version] resource the row now carries version+1 — return the
        // BUMPED domain so `update($x); update($x);` keeps working. Returning
        // the input here would self-stale every sequential update. Keyed off
        // metadata, NOT object identity: a non-readonly resource is bumped
        // in place (same instance), which an identity check would miss.
        if ($this->metadata($resourceModelClass)->versionProperty !== null
            || $updatedResourceModel !== $rootResourceModel
        ) {
            return $mapperRegistry->mapToDomain($updatedResourceModel, $domainModel::class);
        }

        return $domainModel;
    }

    /**
     * @param class-string $resourceModelClass
     */
    public function delete(
        object $domainModel,
        string $resourceModelClass,
        MapperRegistry $mapperRegistry,
        mixed $tenantValue = null,
        ?SystemScopeToken $systemScopeToken = null,
        ?OwnerScope $ownerScope = null,
    ): void
    {
        $rootResourceModel = $mapperRegistry->mapToSourceModel($domainModel, $resourceModelClass);
        $this->write(ResourceChangeOperation::Delete, $rootResourceModel, $tenantValue, $systemScopeToken, $ownerScope);
    }

    /**
     * Write one resource model as an aggregate root, atomically, with the
     * same tenant stamping, version check, owned relations, replication
     * capture and change event as insert() / update() / delete() — which map
     * a domain model and come here. A caller that already holds the resource
     * model (a generic CRUD screen over a model it has no domain class for)
     * writes it directly instead of declaring a mapper that copies it.
     *
     * @return object the resource model as persisted (the input on delete)
     */
    public function write(
        ResourceChangeOperation $operation,
        object $resourceModel,
        mixed $tenantValue = null,
        ?SystemScopeToken $systemScopeToken = null,
        ?OwnerScope $ownerScope = null,
    ): object
    {
        $scope = TenantWriteScope::from($tenantValue, $systemScopeToken, $ownerScope);
        $written = $this->atomically(fn (DatabaseAdapterInterface $adapter): object => match ($operation) {
            ResourceChangeOperation::Insert => $this->insertResourceModel($resourceModel, $adapter, $scope),
            ResourceChangeOperation::Update => $this->updateResourceModel($resourceModel, $adapter, $scope),
            ResourceChangeOperation::Delete => $this->deleteResourceModel($resourceModel, $adapter, $scope),
        });

        $this->dispatchResourceChanged($resourceModel::class, $operation);

        return $written;
    }

    /**
     * Emit one data-less, scope-keyed {@see ResourceChangedEvent} per aggregate-root
     * write. This is the single post-write chokepoint: exactly one event per
     * insert/update/delete, keyed by the root resource's `resourceKey` (P1) — the
     * nested owned-relation writes do NOT each fire (one signal per aggregate op).
     *
     * Dispatch is strictly additive and isolated: with no dispatcher bound it is a
     * no-op, and a missing/failing listener must never corrupt or roll back the
     * already-completed write. The invalidation signal is best-effort and
     * lossy-tolerant by design (track-r-design.md §C.3), so a swallowed failure
     * costs at most one missed re-query, repaired by the next mutation's signal.
     *
     * @param class-string $resourceModelClass
     */
    private function dispatchResourceChanged(string $resourceModelClass, ResourceChangeOperation $operation): void
    {
        try {
            $dispatcher = $this->events instanceof \Closure ? ($this->events)() : $this->events;
            if ($dispatcher === null) {
                return;
            }

            $resourceKey = ResourceMetadata::for($resourceModelClass)->getResourceKey();
            $event = new ResourceChangedEvent($resourceKey, $operation);

            // Commit-gate: when this write nested inside a CALLER transaction
            // (our atomically() became a savepoint and has already returned,
            // but the outer tx is still open), an immediate dispatch would let
            // subscribers re-query PRE-COMMIT state — and an outer rollback
            // would have signalled a change that never existed. Buffer on the
            // TransactionManager instead; it flushes after the outer commit
            // and clears on rollback. Late-wire the dispatcher so the flush
            // can actually deliver.
            $transactions = $this->transactions instanceof \Closure ? ($this->transactions)() : $this->transactions;
            if ($transactions !== null && $transactions->isActive()) {
                $transactions->setEventDispatcher($dispatcher);
                $transactions->bufferEvent($event);
                return;
            }

            $dispatcher->dispatch($event);
        } catch (\Throwable) {
            // Intentionally swallowed: the write has already succeeded. Invalidation
            // is a best-effort, data-less signal — never break the write path on it.
        }
    }

    private function insertResourceModel(
        object $resourceModel,
        DatabaseAdapterInterface $adapter,
        TenantWriteScope $scope,
    ): object
    {
        $resourceModel = $this->prepareInsertResourceModel($resourceModel);
        $metadata = $this->metadata($resourceModel::class);
        $resourceModel = $this->applyTenantScope($resourceModel, $metadata, $scope);
        $this->validateReferenceOnlyRelations($resourceModel, $metadata);
        $resourceModel = $this->executeInsert($resourceModel, $metadata, $adapter);
        $this->persistOwnedRelations($resourceModel, $metadata, true, $adapter, $scope);
        $this->captureReplicated($metadata, $resourceModel, ResourceChangeOperation::Insert, null, $adapter);

        return $resourceModel;
    }

    /** @return object the resource model as persisted (version-bumped when #[Version] applies) */
    private function updateResourceModel(
        object $resourceModel,
        DatabaseAdapterInterface $adapter,
        TenantWriteScope $scope,
    ): object
    {
        $metadata = $this->metadata($resourceModel::class);
        $resourceModel = $this->applyTenantScope($resourceModel, $metadata, $scope);
        $this->assertTargetWithinTenantScope($resourceModel, $metadata, $adapter, $scope);
        $this->validateReferenceOnlyRelations($resourceModel, $metadata);
        $before = $this->replicatedRowBefore($metadata, $resourceModel, $adapter);
        $resourceModel = $this->executeUpdate($resourceModel, $metadata, $adapter, $scope);
        $this->persistOwnedRelations($resourceModel, $metadata, false, $adapter, $scope);
        $this->captureReplicated($metadata, $resourceModel, ResourceChangeOperation::Update, $before, $adapter);

        return $resourceModel;
    }

    private function deleteResourceModel(
        object $resourceModel,
        DatabaseAdapterInterface $adapter,
        TenantWriteScope $scope,
    ): object
    {
        $metadata = $this->metadata($resourceModel::class);
        $resourceModel = $this->applyTenantScope($resourceModel, $metadata, $scope);
        $this->assertTargetWithinTenantScope($resourceModel, $metadata, $adapter, $scope);
        $before = $this->replicatedRowBefore($metadata, $resourceModel, $adapter);

        if ($metadata->softDelete !== null) {
            $this->executeSoftDelete($resourceModel, $metadata, $adapter, $scope);
            $this->captureReplicated($metadata, $resourceModel, ResourceChangeOperation::Delete, $before, $adapter);
            return $resourceModel;
        }

        // THE VERSION IS CHECKED BEFORE THE CHILDREN GO. A cascade delete
        // removes owned rows first and guards the root DELETE on #[Version],
        // so a stale root threw AFTER the children were already gone — and
        // without a TransactionManager there is nothing to roll that back.
        // The documented legacy path may be non-atomic; it must not be a way
        // to lose rows a caller never asked to delete.
        $this->assertExpectedVersionStillCurrent($resourceModel, $metadata, $adapter, $scope);

        $this->deleteOwnedRelations($resourceModel, $metadata, $adapter, $scope);
        $this->executeDelete($resourceModel, $metadata, $adapter, $scope);
        $this->captureReplicated($metadata, $resourceModel, ResourceChangeOperation::Delete, $before, $adapter, rowRemoved: true);

        return $resourceModel;
    }

    /**
     * Lock and read a #[Replicated] row before it is written. The lock orders
     * concurrent writers of the row, and so the clocks the capture gives them.
     *
     * @return array<string, mixed>|null null when the row is not replicated (or absent)
     */
    private function replicatedRowBefore(ResourceModelMetadata $metadata, object $resourceModel, DatabaseAdapterInterface $adapter): ?array
    {
        if (ReplicationCapture::active($metadata) === null) {
            return null;
        }

        $primaryKey = $this->requirePrimaryKey($metadata);

        return ReplicationCapture::readRow(
            $metadata,
            $metadata->column($primaryKey)->columnName,
            $this->boundPrimaryKey($resourceModel, $metadata),
            $adapter,
            lock: true,
        );
    }

    /**
     * Hand a #[Replicated] write to the capture on the write's own transaction:
     * the row before it and the row as now stored (null once removed).
     *
     * @param array<string, mixed>|null $before
     */
    private function captureReplicated(
        ResourceModelMetadata $metadata,
        object $resourceModel,
        ResourceChangeOperation $operation,
        ?array $before,
        DatabaseAdapterInterface $adapter,
        bool $rowRemoved = false,
    ): void {
        $capture = ReplicationCapture::active($metadata);
        if ($capture === null) {
            return;
        }

        $primaryKey = $this->requirePrimaryKey($metadata);
        $pkColumn = $metadata->column($primaryKey)->columnName;
        $after = $rowRemoved ? null : ReplicationCapture::readRow($metadata, $pkColumn, $this->boundPrimaryKey($resourceModel, $metadata), $adapter, lock: false);

        if ($before === null && $after === null) {
            return; // nothing was there and nothing is — no change to replicate
        }

        // The key as the model holds it (a UUID's text), which names the row on every node.
        $pkValue = $this->propertyValue($resourceModel, $primaryKey);
        $capture->capture(ReplicationCapture::change($metadata, $pkColumn, $pkValue, $operation, $before, $after), $adapter);
    }

    /**
     * Read the root's current version, and refuse before anything is removed.
     *
     * Inside a transaction this is belt and braces — the guarded DELETE would
     * catch it and the rollback would undo the children. Outside one it is the
     * only thing standing between a stale write and permanently missing rows.
     */
    private function assertExpectedVersionStillCurrent(
        object $resourceModel,
        ResourceModelMetadata $metadata,
        DatabaseAdapterInterface $adapter,
        TenantWriteScope $scope,
    ): void {
        $expectedVersion = $this->expectedVersion($resourceModel, $metadata);
        if ($expectedVersion === null || $metadata->versionProperty === null) {
            return;
        }

        $primaryKey = $this->requirePrimaryKey($metadata);
        $params = [
            '__pk' => $this->boundPrimaryKey($resourceModel, $metadata),
            '__expected_version' => $expectedVersion,
        ];

        $guards = [sprintf('%s = :__expected_version', SqlIdentifier::quote($metadata->column($metadata->versionProperty)->columnName))];

        foreach ($scope->guards($metadata) as [$scopeColumn, $scopeParam, $scopeValue]) {
            $guards[] = sprintf('%s = :%s', SqlIdentifier::quote($scopeColumn->columnName), $scopeParam);
            $params[$scopeParam] = $scopeValue;
        }

        $sql = sprintf(
            'SELECT 1 FROM %s WHERE %s = :__pk AND %s LIMIT 1%s',
            SqlIdentifier::quote($metadata->tableName),
            SqlIdentifier::quote($metadata->column($primaryKey)->columnName),
            implode(' AND ', $guards),
            $adapter->supports(ServerCapability::LockingReads) ? ' FOR UPDATE' : '',
        );

        if ($adapter->execute($sql, $params)->rows === []) {
            throw WriteMiss::stale('deleting', $metadata->tableName, $params['__pk'], $expectedVersion);
        }
    }

    private function executeInsert(object $resourceModel, ResourceModelMetadata $metadata, DatabaseAdapterInterface $adapter): object
    {
        $row = $this->hydrator->dehydrate($resourceModel);

        // An auto key not yet given (null, '' or a non-nullable int's 0) is not sent: as 0, MySQL
        // assigned an id the model never got and SQLite stored 0. lastInsertId fills it.
        $primaryKey = $metadata->primaryKeyProperty;
        $assigned = false;
        if ($primaryKey !== null && $metadata->column($primaryKey)->primaryKeyStrategy === 'auto') {
            $currentValue = $this->propertyValue($resourceModel, $primaryKey);
            if ($currentValue === null || $currentValue === '' || $currentValue === 0) {
                unset($row[$metadata->column($primaryKey)->columnName]);
                $assigned = true;
            }
        }

        $lastInsertId = (new InsertQuery($metadata->tableName, $adapter))->execute($row);

        return $assigned && $primaryKey !== null
            ? $this->withPropertyValue($resourceModel, $primaryKey, (int) $lastInsertId)
            : $resourceModel;
    }

    /** @return object the input model, version-bumped when #[Version] applies */
    private function executeUpdate(
        object $resourceModel,
        ResourceModelMetadata $metadata,
        DatabaseAdapterInterface $adapter,
        TenantWriteScope $scope,
    ): object
    {
        $primaryKey = $this->requirePrimaryKey($metadata);
        $row = $this->hydrator->dehydrate($resourceModel);
        $pkColumn = $metadata->column($primaryKey)->columnName;
        $pkValue = $row[$pkColumn] ?? $this->propertyValue($resourceModel, $primaryKey);
        unset($row[$pkColumn]);

        $scopeGuards = $scope->guards($metadata);
        $tenantGuard = '';
        foreach ($scopeGuards as [$scopeColumn, $scopeParam]) {
            // Tenant and owner identity are immutable on scoped writes. The
            // trusted scope narrows the WHERE clause; domain input can never
            // move a row to another tenant or owner, or target theirs by
            // primary key alone.
            unset($row[$scopeColumn->columnName]);
            $tenantGuard .= sprintf(' AND %s = :%s', SqlIdentifier::quote($scopeColumn->columnName), $scopeParam);
        }

        // Optimistic locking: guard on the #[Version] the caller READ and bump
        // it in the same statement. A concurrent writer that committed first
        // makes the guard miss -> zero affected rows -> StaleAggregateException
        // instead of a silent lost update.
        $versionGuard = '';
        $expectedVersion = null;
        if ($metadata->versionProperty !== null) {
            $versionColumn = $metadata->column($metadata->versionProperty)->columnName;
            $expectedVersion = $row[$versionColumn] ?? null;
            if (!is_numeric($expectedVersion)) {
                throw new \LogicException(sprintf(
                    '#[Version] property %s::$%s must carry the read version (int) on update.',
                    $resourceModel::class,
                    $metadata->versionProperty,
                ));
            }
            $row[$versionColumn] = (int) $expectedVersion + 1;
            $versionGuard = sprintf(' AND %s = :__expected_version', SqlIdentifier::quote($versionColumn));
        }

        $assignments = implode(', ', array_map(
            static fn (string $column): string => sprintf('%s = :%s', SqlIdentifier::quote($column), $column),
            array_keys($row),
        ));

        if ($row === []) {
            // Nothing to write, yet a gone row is still a miss (review, orm#138).
            // A scoped write was already checked: assertTargetWithinTenantScope.
            if ($scopeGuards === []) {
                $found = $adapter->execute(sprintf(
                    'SELECT 1 FROM %s WHERE %s = :__pk LIMIT 1',
                    SqlIdentifier::quote($metadata->tableName),
                    SqlIdentifier::quote($pkColumn),
                ), ['__pk' => $pkValue]);
                WriteMiss::assertMatched(count($found->rows), 'updating', $metadata->tableName, $pkValue, null);
            }

            return $resourceModel;
        }

        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s = :__pk%s%s',
            SqlIdentifier::quote($metadata->tableName),
            $assignments,
            SqlIdentifier::quote($pkColumn),
            $tenantGuard,
            $versionGuard,
        );

        $row['__pk'] = $pkValue;
        foreach ($scopeGuards as [, $scopeParam, $scopeValue]) {
            $row[$scopeParam] = $scopeValue;
        }
        if ($versionGuard !== '') {
            $row['__expected_version'] = (int) $expectedVersion;
        }
        $result = $adapter->execute($sql, $row);

        WriteMiss::assertMatched($result->rowCount, 'updating', $metadata->tableName, $pkValue, $versionGuard !== '' ? (int) $expectedVersion : null);

        if ($metadata->versionProperty !== null) {
            return $this->withPropertyValue($resourceModel, $metadata->versionProperty, (int) $expectedVersion + 1);
        }

        return $resourceModel;
    }

    private function executeSoftDelete(
        object $resourceModel,
        ResourceModelMetadata $metadata,
        DatabaseAdapterInterface $adapter,
        TenantWriteScope $scope,
    ): void
    {
        $softDelete = $metadata->softDelete
            ?? throw new \LogicException('executeSoftDelete() requires soft-delete metadata.');
        $primaryKey = $this->requirePrimaryKey($metadata);
        $pkColumn = $metadata->column($primaryKey)->columnName;
        $params = [
            '__deleted_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
            '__pk' => $this->boundPrimaryKey($resourceModel, $metadata),
        ];
        $assignments = [sprintf('%s = :__deleted_at', SqlIdentifier::quote($softDelete->columnName))];
        $guards = [];

        foreach ($scope->guards($metadata) as [$scopeColumn, $scopeParam, $scopeValue]) {
            $guards[] = sprintf('%s = :%s', SqlIdentifier::quote($scopeColumn->columnName), $scopeParam);
            $params[$scopeParam] = $scopeValue;
        }

        // Both conditions, though expectedVersion() already returns null when
        // there is no version property: the link between the two is a fact
        // about that method's body, not about these types, and spelling it out
        // is what lets the column lookup below take a string.
        $expectedVersion = $this->expectedVersion($resourceModel, $metadata);
        if ($expectedVersion !== null && $metadata->versionProperty !== null) {
            $versionColumn = $metadata->column($metadata->versionProperty)->columnName;
            $assignments[] = sprintf('%s = :__next_version', SqlIdentifier::quote($versionColumn));
            $guards[] = sprintf('%s = :__expected_version', SqlIdentifier::quote($versionColumn));
            $params['__next_version'] = $expectedVersion + 1;
            $params['__expected_version'] = $expectedVersion;
        }

        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s = :__pk%s',
            SqlIdentifier::quote($metadata->tableName),
            implode(', ', $assignments),
            SqlIdentifier::quote($pkColumn),
            $guards === [] ? '' : ' AND ' . implode(' AND ', $guards),
        );
        $result = $adapter->execute($sql, $params);
        WriteMiss::assertMatched($result->rowCount, 'deleting', $metadata->tableName, $params['__pk'], $expectedVersion);
    }

    private function executeDelete(
        object $resourceModel,
        ResourceModelMetadata $metadata,
        DatabaseAdapterInterface $adapter,
        TenantWriteScope $scope,
    ): void
    {
        $primaryKey = $this->requirePrimaryKey($metadata);
        $pkColumn = $metadata->column($primaryKey)->columnName;
        $pkValue = $this->boundPrimaryKey($resourceModel, $metadata);
        $params = ['__pk' => $pkValue];
        $guards = [];

        foreach ($scope->guards($metadata) as [$scopeColumn, $scopeParam, $scopeValue]) {
            $guards[] = sprintf('%s = :%s', SqlIdentifier::quote($scopeColumn->columnName), $scopeParam);
            $params[$scopeParam] = $scopeValue;
        }

        // Both conditions, though expectedVersion() already returns null when
        // there is no version property: the link between the two is a fact
        // about that method's body, not about these types, and spelling it out
        // is what lets the column lookup below take a string.
        $expectedVersion = $this->expectedVersion($resourceModel, $metadata);
        if ($expectedVersion !== null && $metadata->versionProperty !== null) {
            $versionColumn = $metadata->column($metadata->versionProperty)->columnName;
            $guards[] = sprintf('%s = :__expected_version', SqlIdentifier::quote($versionColumn));
            $params['__expected_version'] = $expectedVersion;
        }

        $sql = sprintf(
            'DELETE FROM %s WHERE %s = :__pk%s',
            SqlIdentifier::quote($metadata->tableName),
            SqlIdentifier::quote($pkColumn),
            $guards === [] ? '' : ' AND ' . implode(' AND ', $guards),
        );
        $result = $adapter->execute($sql, $params);
        WriteMiss::assertMatched($result->rowCount, 'deleting', $metadata->tableName, $pkValue, $expectedVersion);
    }

    private function persistOwnedRelations(
        object $resourceModel,
        ResourceModelMetadata $metadata,
        bool $isInsert,
        DatabaseAdapterInterface $adapter,
        TenantWriteScope $scope,
    ): void
    {
        foreach ($metadata->relations() as $relation) {
            $raw = $this->propertyValue($resourceModel, $relation->propertyName);
            // A relation that was never loaded says nothing about the children:
            // a model read without withRelation() and saved back must leave
            // them alone. Treating "not loaded" like "none" deleted every
            // owned child and pivot row of that parent.
            if ($raw instanceof RelationState && !$raw->isLoaded()) {
                continue;
            }
            $value = $this->unwrapRelationValue($raw);

            if ($relation->writePolicy === RelationWritePolicy::CascadeOwned) {
                $this->persistCascadeOwnedRelation($resourceModel, $metadata, $relation, $value, $isInsert, $adapter, $scope);
                continue;
            }

            if ($relation->writePolicy === RelationWritePolicy::SyncPivotOnly) {
                $this->syncPivotRelation($resourceModel, $metadata, $relation, $value, $isInsert, $adapter);
            }
        }
    }

    private function deleteOwnedRelations(
        object $resourceModel,
        ResourceModelMetadata $metadata,
        DatabaseAdapterInterface $adapter,
        TenantWriteScope $scope,
    ): void
    {
        foreach ($metadata->relations() as $relation) {
            if ($relation->writePolicy === RelationWritePolicy::CascadeOwned) {
                $this->deleteCascadeOwnedRelation($resourceModel, $metadata, $relation, $adapter, $scope);
                continue;
            }

            if ($relation->writePolicy === RelationWritePolicy::SyncPivotOnly) {
                $this->syncPivotRelation($resourceModel, $metadata, $relation, [], false, $adapter);
            }
        }
    }

    private function persistCascadeOwnedRelation(
        object                $resourceModel,
        ResourceModelMetadata $metadata,
        RelationMetadata      $relation,
        mixed                 $value,
        bool                  $isInsert,
        DatabaseAdapterInterface $adapter,
        TenantWriteScope $scope,
    ): void {
        // The child gets the key as the model holds it (a UUID's text): its insert casts it, and its
        // ReferenceOnly check against this parent refused the bytes. Only the WHERE binds the column form.
        $parentId = $this->propertyValue($resourceModel, $this->requirePrimaryKey($metadata));
        if (!$isInsert) {
            $this->deleteCascadeOwnedRelation($resourceModel, $metadata, $relation, $adapter, $scope);
        }

        if ($value === null) {
            return;
        }

        if ($relation->kind === RelationKind::OneToOne) {
            if (!is_object($value)) {
                throw new InvalidRelationWriteException(sprintf(
                    'CascadeOwned relation %s expects an object for one-to-one persistence.',
                    $relation->propertyName,
                ));
            }

            $this->insertResourceModel(
                $this->withPropertyValue($value, $relation->foreignKey, $parentId),
                $adapter,
                $scope,
            );
            return;
        }

        foreach ($this->iterableValue($value) as $item) {
            if (!is_object($item)) {
                throw new InvalidRelationWriteException(sprintf(
                    'CascadeOwned relation %s expects resource model objects for cascade persistence.',
                    $relation->propertyName,
                ));
            }

            $this->insertResourceModel(
                $this->withPropertyValue($item, $relation->foreignKey, $parentId),
                $adapter,
                $scope,
            );
        }
    }

    private function deleteCascadeOwnedRelation(
        object                $resourceModel,
        ResourceModelMetadata $metadata,
        RelationMetadata      $relation,
        DatabaseAdapterInterface $adapter,
        TenantWriteScope $scope,
    ): void {
        $targetMetadata = $this->metadata($relation->targetClass);
        $fkColumn = $targetMetadata->column($relation->foreignKey)->columnName;
        // As the CHILD's column stores it: a text foreign key asked for a binary key's bytes matched no row.
        $parentId = $this->hydrator->castColumnValue($targetMetadata->className, $fkColumn, $this->propertyValue($resourceModel, $this->requirePrimaryKey($metadata)));

        $this->deleteRelatedRows($targetMetadata, $fkColumn, $parentId, $adapter, $scope);
    }

    private function syncPivotRelation(
        object                $resourceModel,
        ResourceModelMetadata $metadata,
        RelationMetadata      $relation,
        mixed                 $value,
        bool                  $isInsert,
        DatabaseAdapterInterface $adapter,
    ): void {
        // A SyncPivotOnly relation without a pivot table cannot be written. The
        // hand-built SQL used to interpolate the null into an empty identifier
        // and fail at the driver with an unreadable message; fail here instead,
        // naming the relation that is misdeclared.
        $pivotTable = $relation->pivotTable;
        if ($pivotTable === null) {
            throw new \LogicException(sprintf(
                'Relation %s::$%s declares RelationWritePolicy::SyncPivotOnly but no pivotTable.',
                $resourceModel::class,
                $relation->propertyName,
            ));
        }

        $parentId = $this->boundPrimaryKey($resourceModel, $metadata);
        (new DeleteQuery($pivotTable, $adapter))->execute($relation->foreignKey, $parentId);

        if ($value === null || (!$isInsert && $value === [])) {
            return;
        }

        // The relation is a set: a related key given twice ([1, 1, 2], or one
        // model and its id) is one row, the first kept. Inserted twice, it
        // broke the pivot's UNIQUE(fk, relatedKey) and failed the whole save.
        $rows = [];
        foreach ($this->iterableValue($value) as $item) {
            $relatedId = $this->extractRelatedIdentifier($item, $relation);
            $rows[is_int($relatedId) || is_string($relatedId) ? 'k:' . $relatedId : serialize($relatedId)] ??= [
                $relation->foreignKey => $parentId,
                $relation->relatedKey => $relatedId,
            ];
        }
        $rows = array_values($rows);
        if ($rows === []) {
            return;
        }

        // One multi-row INSERT per chunk instead of one round-trip per related
        // item (M INSERTs → ceil(M / CHUNK)). Chunked so a pathologically large
        // pivot set stays under the driver's bound-parameter limit.
        $insert = new InsertQuery($pivotTable, $adapter);
        foreach (array_chunk($rows, self::PIVOT_INSERT_CHUNK) as $chunk) {
            $insert->executeBatch($chunk);
        }
    }

    private function deleteRelatedRows(
        ResourceModelMetadata $metadata,
        string $foreignKeyColumn,
        mixed $foreignKeyValue,
        DatabaseAdapterInterface $adapter,
        TenantWriteScope $scope,
    ): void {
        $delete = new DeleteQuery($metadata->tableName, $adapter);
        $delete->where($foreignKeyColumn, '=', $foreignKeyValue);

        foreach ($scope->guards($metadata) as [$scopeColumn, , $scopeValue]) {
            $delete->where($scopeColumn->columnName, '=', $scopeValue);
        }

        $delete->executeWhere();
    }

    private function applyTenantScope(
        object $resourceModel,
        ResourceModelMetadata $metadata,
        TenantWriteScope $scope,
    ): object {
        // The property takes the id as the model holds it; dehydration casts it.
        foreach ($scope->guards($metadata) as [$scopeColumn, , , $stampValue]) {
            $resourceModel = $this->withPropertyValue($resourceModel, $scopeColumn->propertyName, $stampValue);
        }

        return $resourceModel;
    }

    /**
     * Verify and lock a scoped update/delete target before relation writes.
     *
     * MySQL uses FOR UPDATE so the root cannot disappear between this check and
     * the child mutations. SQLite rejects that syntax, but its outer write
     * transaction is already serialized by TransactionManager's BEGIN IMMEDIATE
     * path. Hand-built engines without TransactionManager keep their documented
     * legacy non-atomic semantics, while still refusing a cross-tenant target.
     */
    private function assertTargetWithinTenantScope(
        object $resourceModel,
        ResourceModelMetadata $metadata,
        DatabaseAdapterInterface $adapter,
        TenantWriteScope $scope,
    ): void {
        $scopeGuards = $scope->guards($metadata);
        if ($scopeGuards === []) {
            return;
        }

        $primaryKey = $this->requirePrimaryKey($metadata);
        $pkColumn = $metadata->column($primaryKey)->columnName;
        $params = ['__pk' => $this->boundPrimaryKey($resourceModel, $metadata)];
        $guards = [];
        foreach ($scopeGuards as [$scopeColumn, $scopeParam, $scopeValue]) {
            $guards[] = sprintf('%s = :%s', SqlIdentifier::quote($scopeColumn->columnName), $scopeParam);
            $params[$scopeParam] = $scopeValue;
        }
        $sql = sprintf(
            'SELECT 1 FROM %s WHERE %s = :__pk AND %s LIMIT 1%s',
            SqlIdentifier::quote($metadata->tableName),
            SqlIdentifier::quote($pkColumn),
            implode(' AND ', $guards),
            $adapter->supports(ServerCapability::LockingReads) ? ' FOR UPDATE' : '',
        );

        // Another owner's row reads as missing, as another tenant's does.
        if ($adapter->execute($sql, $params)->rows === []) {
            throw TenantScopeViolationException::forWrite($metadata->className);
        }
    }

    private function expectedVersion(object $resourceModel, ResourceModelMetadata $metadata): ?int
    {
        if ($metadata->versionProperty === null) {
            return null;
        }

        $expectedVersion = $this->propertyValue($resourceModel, $metadata->versionProperty);
        if (!is_numeric($expectedVersion)) {
            throw new \LogicException(sprintf(
                '#[Version] property %s::$%s must carry the read version (int) on delete.',
                $resourceModel::class,
                $metadata->versionProperty,
            ));
        }

        return (int) $expectedVersion;
    }

    private function validateReferenceOnlyRelations(object $resourceModel, ResourceModelMetadata $metadata): void
    {
        foreach ($metadata->relations() as $relation) {
            if ($relation->writePolicy !== RelationWritePolicy::ReferenceOnly) {
                continue;
            }

            $value = $this->unwrapRelationValue($this->propertyValue($resourceModel, $relation->propertyName));
            if ($value === null) {
                continue;
            }

            $targetMetadata = $this->metadata($relation->targetClass);
            $targetPrimaryKey = $this->requirePrimaryKey($targetMetadata);
            $relationId = $this->propertyValue($value, $targetPrimaryKey);
            $foreignKeyValue = $this->propertyValue($resourceModel, $relation->foreignKey);

            if ($relationId !== $foreignKeyValue) {
                throw new InvalidRelationWriteException(sprintf(
                    'ReferenceOnly relation %s::$%s points to %s, but foreign key %s is %s.',
                    $resourceModel::class,
                    $relation->propertyName,
                    Row::asString($relationId),
                    $relation->foreignKey,
                    Row::asString($foreignKeyValue),
                ));
            }
        }
    }

    private function extractRelatedIdentifier(mixed $item, RelationMetadata $relation): mixed
    {
        if (is_scalar($item)) {
            return $item;
        }

        if (!is_object($item)) {
            throw new InvalidRelationWriteException(sprintf(
                'SyncPivotOnly relation %s expects scalar identifiers or related resource models.',
                $relation->propertyName,
            ));
        }

        $targetMetadata = $this->metadata($relation->targetClass);
        $targetPrimaryKey = $this->requirePrimaryKey($targetMetadata);

        return $this->propertyValue($item, $targetPrimaryKey);
    }

    private function iterableValue(mixed $value): iterable
    {
        if (is_iterable($value)) {
            return $value;
        }

        throw new InvalidRelationWriteException('Expected iterable relation value for aggregate persistence.');
    }

    private function unwrapRelationValue(mixed $value): mixed
    {
        if ($value instanceof RelationState) {
            return $value->isLoaded() ? $value->valueOrNull() : null;
        }

        return $value;
    }

    /**
     * The primary key as a WHERE binds it: through the column's cast, as an
     * insert and an update write it. The property's own value is a UUID's
     * text, and a BINARY(16) key compared with it matched nothing: a delete
     * failed on its version check, and a cascade deleted no children.
     */
    private function boundPrimaryKey(object $resourceModel, ResourceModelMetadata $metadata): mixed
    {
        return $this->hydrator->dehydrateColumn($resourceModel, $metadata->column($this->requirePrimaryKey($metadata))->columnName);
    }

    private function propertyValue(object $object, string $propertyName): mixed
    {
        $property = new \ReflectionProperty($object, $propertyName);

        return $property->getValue($object);
    }

    private function requirePrimaryKey(ResourceModelMetadata $metadata): string
    {
        return $metadata->primaryKeyProperty
            ?? throw new \LogicException(sprintf('Resource model %s has no primary key metadata.', $metadata->className));
    }

    /**
     * @param class-string $resourceModelClass
     */
    private function metadata(string $resourceModelClass): ResourceModelMetadata
    {
        return ($this->metadataRegistry ?? ResourceModelMetadataRegistry::default())->for($resourceModelClass);
    }

    private function prepareInsertResourceModel(object $resourceModel): object
    {
        $metadata = $this->metadata($resourceModel::class);
        $primaryKey = $metadata->primaryKeyProperty;
        if ($primaryKey === null) {
            return $resourceModel;
        }

        $column = $metadata->column($primaryKey);
        if ($column->primaryKeyStrategy !== 'uuid') {
            return $resourceModel;
        }

        $currentValue = $this->propertyValue($resourceModel, $primaryKey);
        if ($currentValue !== null && $currentValue !== '') {
            return $resourceModel;
        }

        return $this->reconstructWithPropertyOverride(
            $resourceModel,
            $primaryKey,
            Uuid7::generate(),
        );
    }

    private function reconstructWithPropertyOverride(object $resourceModel, string $propertyName, mixed $value): object
    {
        $reflection = new \ReflectionClass($resourceModel);
        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            throw new \LogicException(sprintf(
                'Cannot override property %s::$%s without a constructor-based resource model.',
                $resourceModel::class,
                $propertyName,
            ));
        }

        $arguments = [];
        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            if ($name === $propertyName) {
                $arguments[] = $value;
                continue;
            }

            $property = new \ReflectionProperty($resourceModel, $name);
            $arguments[] = $property->getValue($resourceModel);
        }

        return $reflection->newInstanceArgs($arguments);
    }

    private function withPropertyValue(object $resourceModel, string $propertyName, mixed $value): object
    {
        $reflection = new \ReflectionClass($resourceModel);

        if ($reflection->isReadOnly()) {
            return $this->reconstructWithPropertyOverride($resourceModel, $propertyName, $value);
        }

        $property = new \ReflectionProperty($resourceModel, $propertyName);
        $property->setValue($resourceModel, $value);

        return $resourceModel;
    }
}
