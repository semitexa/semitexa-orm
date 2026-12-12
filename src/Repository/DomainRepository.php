<?php

declare(strict_types=1);

namespace Semitexa\Orm\Repository;

use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Exception\NotFoundException;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Exception\InvalidResourceModelException;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelHydrator;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelRelationLoader;
use Semitexa\Orm\Application\Service\Mapping\MapperRegistry;
use Semitexa\Orm\Metadata\ColumnRef;
use Semitexa\Orm\Metadata\RelationRef;
use Semitexa\Orm\Metadata\ResourceModelMetadata;
use Semitexa\Orm\Metadata\ResourceModelMetadataRegistry;
use Semitexa\Orm\Application\Service\Persistence\AggregateWriteEngine;
use Semitexa\Orm\Application\Service\Persistence\BulkResourceDelete;
use Semitexa\Orm\Application\Service\Transaction\TransactionManager;
use Semitexa\Orm\Query\Direction;
use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\Query\SystemScopeToken;
use Semitexa\Orm\Query\OwnerScope;
use Semitexa\Orm\Query\ResourceModelQuery;

/**
 * Domain-facing repository: crosses the ResourceModel ↔ DomainModel boundary.
 *
 * Build queries with {@see query()} (typed, fluent) or use the convenience
 * {@see findById}, {@see findBy}, {@see count}, {@see paginate} helpers.
 * All read and write methods respect the tenant scope set by {@see forTenant}
 * / {@see withoutTenantScope}. Tenant-scoped writes fail closed when neither
 * has been selected.
 */
final class DomainRepository
{
    private readonly ResourceModelHydrator $hydrator;
    private readonly ResourceModelRelationLoader $relationLoader;
    private readonly AggregateWriteEngine $writeEngine;
    private readonly BulkResourceDelete $bulkDelete;

    private mixed $tenantValue = null;
    private ?SystemScopeToken $systemScopeToken = null;
    /** For an #[OwnerScoped] model: a named account, or every owner; neither = the signed-in account. */
    private ?string $ownerId = null;
    private ?SystemScopeToken $acrossOwners = null;

    /**
     * @param class-string $resourceModelClass
     * @param class-string $domainModelClass
     * @param EventDispatcherInterface|(\Closure(): ?EventDispatcherInterface)|null $events
     * @param TransactionManager|(\Closure(): ?TransactionManager)|null $transactions
     */
    public function __construct(
        private readonly string                         $resourceModelClass,
        private readonly string                         $domainModelClass,
        private readonly DatabaseAdapterInterface       $adapter,
        private readonly MapperRegistry                 $mapperRegistry,
        ?ResourceModelHydrator                          $hydrator = null,
        ?ResourceModelRelationLoader                    $relationLoader = null,
        private readonly ?ResourceModelMetadataRegistry $metadataRegistry = null,
        ?AggregateWriteEngine                           $writeEngine = null,
        EventDispatcherInterface|\Closure|null          $events = null,
        TransactionManager|\Closure|null                $transactions = null,
    ) {
        $this->hydrator = $hydrator ?? new ResourceModelHydrator(metadataRegistry: $metadataRegistry);
        $this->relationLoader = $relationLoader ?? new ResourceModelRelationLoader(
            $adapter,
            $this->hydrator,
            $metadataRegistry,
        );
        $this->writeEngine = $writeEngine ?? new AggregateWriteEngine(
            $adapter,
            $this->hydrator,
            $metadataRegistry,
            $events,
            $transactions,
        );
        $this->bulkDelete = new BulkResourceDelete($adapter, $events, $transactions);
    }

    /** @api */
    public function forTenant(mixed $tenantValue): self
    {
        $clone = clone $this;
        $clone->tenantValue = $tenantValue;
        $clone->systemScopeToken = null;

        return $clone;
    }

    /** @api */
    public function withoutTenantScope(SystemScopeToken $token): self
    {
        $clone = clone $this;
        $clone->systemScopeToken = $token;
        $clone->tenantValue = null;

        return $clone;
    }

    /**
     * The rows of this account, for an #[OwnerScoped] model; a job or a
     * command names the account it acts for. Other models ignore it.
     *
     * @api
     */
    public function forOwner(string $ownerId): self
    {
        OwnerScope::of($ownerId);
        $clone = clone $this;
        $clone->ownerId = $ownerId;
        $clone->acrossOwners = null;

        return $clone;
    }

    /**
     * Every owner's rows: operator code, erasure, export. `orm:owner-escapes`
     * lists every call.
     *
     * @api
     */
    public function acrossOwners(SystemScopeToken $token): self
    {
        $clone = clone $this;
        $clone->acrossOwners = $token;
        $clone->ownerId = null;

        return $clone;
    }

    /** @api */
    public function query(): ResourceModelQuery
    {
        $query = new ResourceModelQuery(
            $this->resourceModelClass,
            $this->adapter,
            $this->hydrator,
            $this->relationLoader,
            $this->metadataRegistry,
            mapperRegistry: $this->mapperRegistry,
        );

        if ($this->systemScopeToken !== null) {
            $query->withoutTenantScope($this->systemScopeToken);
        } elseif ($this->tenantValue !== null) {
            $query->forTenant($this->tenantValue);
        }
        $query->withOwnerScope($this->ownerScope());

        return $query;
    }

    /** @api */
    public function findById(int|string $id): ?object
    {
        return $this->query()
            ->where(ColumnRef::for($this->resourceModelClass, $this->requirePrimaryKey()), Operator::Equals, $id)
            ->fetchOneAs($this->domainModelClass, $this->mapperRegistry);
    }

    /**
     * @throws \RuntimeException when the id is not found
     *
     * @api
     */
    public function findByIdOrFail(int|string $id): object
    {
        $entity = $this->findById($id);
        if ($entity === null) {
            // A typed NotFoundException maps to HTTP 404 (getStatusCode) instead
            // of the generic 500 a bare RuntimeException produced. Still a
            // RuntimeException (DomainException extends it), so existing broad
            // catches keep working.
            throw new NotFoundException($this->domainModelClass, $id);
        }

        return $entity;
    }

    /**
     * The bound applied when a caller does not choose one.
     *
     * Keeps an unsuspecting caller from loading a whole table into memory. The
     * bound is deliberate; what was wrong was applying it in silence.
     */
    public const DEFAULT_LIMIT = 1000;

    /**
     * Distinguishes "did not ask for a limit" from "asked for exactly this
     * many".
     *
     * The distinction decides who gets warned. A caller who passes a limit
     * knows one exists and expects to receive it — a paginated screen asking
     * for 50 and getting 50 is working correctly, and warning about it would
     * be noise that eventually gets the warning ignored. The caller who never
     * passed one is the one who does not know their results were cut.
     *
     * Any negative value reads as unspecified, so an explicit -1 behaves the
     * same rather than producing a nonsensical query.
     */
    private const LIMIT_UNSPECIFIED = -1;

    /**
     * Fetch every row (subject to $limit). Pass null for unbounded fetches
     * — use with care on large tables.
     *
     * @return list<object>
     *
     * @api
     */
    public function findAll(?int $limit = self::LIMIT_UNSPECIFIED): array
    {
        return $this->fetchBounded($this->query(), $limit, 'findAll');
    }

    /**
     * Fetch rows matching $criteria, bounded to $limit (default 1000, matching
     * {@see findAll()}). Pass null for an unbounded fetch — use with care on
     * large tables. The old null default meant a caller omitting $limit loaded
     * the entire matching set into memory; the bounded default prevents that
     * accidental whole-table load while keeping unbounded an explicit opt-in.
     *
     * @param array<string, mixed> $criteria property name → value (null → IS NULL)
     * @param list<RelationRef> $relations
     * @return list<object>
     *
     * @api
     */
    public function findBy(array $criteria, array $relations = [], ?int $limit = self::LIMIT_UNSPECIFIED): array
    {
        return $this->fetchBounded(
            $this->applyCriteria($this->query(), $criteria, $relations),
            $limit,
            'findBy',
        );
    }

    /**
     * Run a bounded fetch and say so when the bound was probably reached.
     *
     * A result whose size exactly equals a limit the caller never asked for is
     * almost certainly a truncated one. It cannot be told apart from a complete
     * result by looking at it, which is how a silently cut list becomes wrong
     * data on a screen rather than an error anybody sees.
     *
     * Detecting it costs a comparison. The one imprecision — a set that happens
     * to hold exactly DEFAULT_LIMIT rows — reports a truncation that did not
     * occur, and that is the right way round: the message says how to check and
     * how to opt out, whereas silence offers nothing.
     *
     * @return list<object>
     */
    private function fetchBounded(ResourceModelQuery $query, ?int $limit, string $method): array
    {
        // The sentinel exactly, not "any negative". Treating every negative as
        // omission meant findAll(-2) silently became the default bound and could
        // then log that no limit was passed — a warning stating something the
        // caller can see is untrue, which is how a channel stops being read.
        // Any other negative falls through to ResourceModelQuery::limit(), which
        // already rejects it by name.
        $unspecified = $limit === self::LIMIT_UNSPECIFIED;
        $effective = $unspecified ? self::DEFAULT_LIMIT : $limit;

        if ($effective !== null) {
            $query->limit($effective);
        }

        /** @var list<object> $rows */
        $rows = $query->fetchAllAs($this->domainModelClass, $this->mapperRegistry);

        if ($unspecified && count($rows) === self::DEFAULT_LIMIT) {
            StaticLoggerBridge::warning('orm', 'Result reached the default limit and was probably truncated', [
                'model' => $this->domainModelClass,
                'method' => $method,
                'limit' => self::DEFAULT_LIMIT,
                'note' => 'no limit was passed, so this bound is the default. '
                    . 'Pass an explicit limit to accept it silently, or null for an unbounded fetch.',
            ]);
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $criteria
     * @param list<RelationRef> $relations
     *
     * @api
     */
    public function findOneBy(array $criteria, array $relations = []): ?object
    {
        return $this->applyCriteria($this->query(), $criteria, $relations)
            ->fetchOneAs($this->domainModelClass, $this->mapperRegistry);
    }

    /**
     * @param array<string, mixed> $criteria
     *
     * @api
     */
    public function count(array $criteria = []): int
    {
        return $this->applyCriteria($this->query(), $criteria)->count();
    }

    /**
     * @param array<string, mixed> $criteria
     *
     * @api
     */
    public function exists(array $criteria = []): bool
    {
        return $this->applyCriteria($this->query(), $criteria)->exists();
    }

    /**
     * Paginate and return domain models.
     *
     * @param array<string, mixed> $criteria
     * @param list<RelationRef> $relations
     * @return PaginatedResult<object>
     *
     * @api
     */
    public function paginate(int $page, int $perPage, array $criteria = [], array $relations = []): PaginatedResult
    {
        $query = $this->applyCriteria($this->query(), $criteria, $relations);

        return $query->paginateAs($page, $perPage, $this->domainModelClass, $this->mapperRegistry);
    }

    /** @api */
    public function insert(object $domainModel): object
    {
        return $this->writeEngine->insert(
            $domainModel,
            $this->resourceModelClass,
            $this->mapperRegistry,
            $this->tenantValue,
            $this->systemScopeToken,
            $this->ownerScope(),
        );
    }

    /**
     * Insert the model, or update the row that already holds its key: one statement,
     * the stored row returned. The key must be a declared #[Index(unique: true)]
     * (the tenant column joins it on a tenant-scoped repository), e.g.
     * `$settings->upsert($setting, SettingResource::column('name'))`.
     *
     * @api
     */
    public function upsert(object $domainModel, ColumnRef $key, ColumnRef ...$more): object
    {
        $keys = [];
        foreach ([$key, ...$more] as $column) {
            if ($column->resourceModelClass !== $this->resourceModelClass) {
                throw new \InvalidArgumentException(sprintf(
                    'upsert() key %s belongs to %s, not %s.',
                    $column->propertyName,
                    $column->resourceModelClass,
                    $this->resourceModelClass,
                ));
            }
            $keys[] = $column->propertyName;
        }

        return $this->writeEngine->upsert(
            $domainModel,
            $this->resourceModelClass,
            $this->mapperRegistry,
            $keys,
            $this->tenantValue,
            $this->systemScopeToken,
        );
    }

    /**
     * @api
     * @throws \Semitexa\Orm\Exception\StaleAggregateException when the row's #[Version] moved since it was read
     * @throws \Semitexa\Orm\Exception\RowNotFoundException (a StaleAggregateException) when no row has that id (deleted or never written)
     * @throws \Semitexa\Orm\Exception\TenantScopeViolationException instead, for a tenant-scoped resource: missing and another tenant's read the same
     */
    public function update(object $domainModel): object
    {
        return $this->writeEngine->update(
            $domainModel,
            $this->resourceModelClass,
            $this->mapperRegistry,
            $this->tenantValue,
            $this->systemScopeToken,
            $this->ownerScope(),
        );
    }

    /**
     * @api
     * @throws \Semitexa\Orm\Exception\StaleAggregateException when the row's #[Version] moved since it was read
     * @throws \Semitexa\Orm\Exception\RowNotFoundException (a StaleAggregateException) when no row has that id (deleted or never written)
     * @throws \Semitexa\Orm\Exception\TenantScopeViolationException instead, for a tenant-scoped resource: missing and another tenant's read the same
     */
    public function delete(object $domainModel): void
    {
        $this->writeEngine->delete(
            $domainModel,
            $this->resourceModelClass,
            $this->mapperRegistry,
            $this->tenantValue,
            $this->systemScopeToken,
            $this->ownerScope(),
        );
    }

    /**
     * Delete every row the criteria select, in one statement, within this
     * repository's tenant scope; a soft-delete model is soft-deleted. The
     * criteria shape this repository's own query(), so its scope is the one
     * that applies:
     *
     *     $repo->deleteWhere(fn (ResourceModelQuery $q) => $q
     *         ->where(Session::column('expires_at'), Operator::LessThan, $now)
     *         ->limit(500));
     *
     * limit() makes it a batch: which rows of the match go first is the
     * database's choice. A batch whose rows changed under it comes back short,
     * even empty while other rows still match, so 0 alone does not mean done:
     * repeat until it returns 0 and the same criteria on query()->exists()
     * answer false. What a
     * single statement cannot do the way delete() does is refused: see
     * {@see BulkResourceDelete}. A whereRaw() subquery on this same table fails
     * on MySQL (error 1093).
     *
     * @api
     * @param \Closure(ResourceModelQuery): mixed $criteria
     * @return int the rows deleted, as the database reports them
     */
    public function deleteWhere(\Closure $criteria): int
    {
        $query = $this->query();
        $criteria($query);

        return $this->bulkDelete->run($query);
    }

    /**
     * @deprecated Use $repository->query()->orderBy($column, $direction) directly — clearer fluent chain.
     */
    public function orderBy(ResourceModelQuery $query, ColumnRef $column, Direction $direction): ResourceModelQuery
    {
        return $query->orderBy($column, $direction);
    }

    /**
     * @param array<string, mixed> $criteria
     * @param list<RelationRef> $relations
     */
    private function applyCriteria(ResourceModelQuery $query, array $criteria, array $relations = []): ResourceModelQuery
    {
        foreach ($criteria as $propertyName => $value) {
            $column = ColumnRef::for($this->resourceModelClass, $propertyName);
            if ($value === null) {
                $query->whereNull($column);
                continue;
            }
            if (is_array($value) && array_is_list($value)) {
                /** @var list<mixed> $value */
                $query->whereIn($column, $value);
                continue;
            }

            $query->where($column, Operator::Equals, $value);
        }

        foreach ($relations as $relation) {
            $query->withRelation($relation);
        }

        return $query;
    }

    private function ownerScope(): OwnerScope
    {
        return match (true) {
            $this->acrossOwners !== null => OwnerScope::across($this->acrossOwners),
            $this->ownerId !== null => OwnerScope::of($this->ownerId),
            default => OwnerScope::ambient(),
        };
    }

    private function metadata(): ResourceModelMetadata
    {
        return ($this->metadataRegistry ?? ResourceModelMetadataRegistry::default())->for($this->resourceModelClass);
    }

    private function requirePrimaryKey(): string
    {
        $primaryKey = $this->metadata()->primaryKeyProperty;
        if ($primaryKey === null) {
            throw new InvalidResourceModelException(sprintf(
                'Resource model %s has no primary key metadata.',
                $this->resourceModelClass,
            ));
        }

        return $primaryKey;
    }
}
