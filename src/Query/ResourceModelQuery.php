<?php

declare(strict_types=1);

namespace Semitexa\Orm\Query;

use Semitexa\Core\Support\Row;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelHydrator;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelRelationLoader;
use Semitexa\Orm\Application\Service\Hydration\TypeCaster;
use Semitexa\Orm\Application\Service\Mapping\MapperRegistry;
use Semitexa\Orm\Metadata\ColumnRef;
use Semitexa\Orm\Metadata\ColumnMetadata;
use Semitexa\Orm\Metadata\RelationRef;
use Semitexa\Orm\Metadata\ResourceModelMetadata;
use Semitexa\Orm\Metadata\ResourceModelMetadataRegistry;
use Semitexa\Orm\Repository\PaginatedResult;
use Semitexa\Orm\Domain\Model\ColumnDefinition;

/**
 * Typed, composable query builder for a ResourceModel.
 *
 * Uses {@see ColumnRef} / {@see RelationRef} for compile-time-ish safety:
 * columns/relations from a different ResourceModel are rejected, and all
 * values are type-cast through {@see TypeCaster} before binding.
 *
 * All where*() methods return $this (fluent chain) and join conditions
 * with the implicit tenant-scope / soft-delete gates. Use {@see orWhere}
 * to build OR branches.
 *
 * The builder is designed to be cheap to clone — callers that need to
 * branch can clone ResourceModelQuery and adjust limit/offset on the clone.
 *
 * @phpstan-type SqlCondition array{connector: 'AND'|'OR', sql: string}
 * @phpstan-type WhereComparison array{kind: 'comparison', connector: 'AND'|'OR', column: ColumnRef, operator: Operator, param: string, value: mixed, escape?: true}
 * @phpstan-type WhereNull array{kind: 'null', connector: 'AND'|'OR', column: ColumnRef, negated: bool}
 * @phpstan-type WhereIn array{kind: 'in', connector: 'AND'|'OR', column: ColumnRef, negated: bool, params: list<string>, values: list<mixed>}
 * @phpstan-type WhereBetween array{kind: 'between', connector: 'AND'|'OR', column: ColumnRef, fromParam: string, toParam: string, from: mixed, to: mixed}
 * @phpstan-type WhereRaw array{kind: 'raw', connector: 'AND'|'OR', sql: string, params: array<string, mixed>}
 * @phpstan-type WhereGroupMember array{column: ColumnRef, param: string, value: mixed}
 * @phpstan-type WhereGroup array{kind: 'group', connector: 'AND'|'OR', operator: Operator, members: list<WhereGroupMember>, escape?: true}
 * @phpstan-type WhereClause WhereComparison|WhereNull|WhereIn|WhereBetween|WhereRaw|WhereGroup
 */
final class ResourceModelQuery
{
    /** @var list<WhereClause> */
    private array $wheres = [];

    /** @var list<RelationRef> */
    private array $relations = [];

    /** @var list<array{column: ColumnRef, direction: Direction, places?: list<array<string, mixed>>}> */
    private array $orderBys = [];

    private bool $forUpdate = false;
    private ?int $limitValue = null;
    private ?int $offsetValue = null;
    private mixed $tenantValue = null;
    private bool $includeSoftDeleted = false;
    private bool $onlySoftDeleted = false;
    private ?SystemScopeToken $systemScopeToken = null;
    private int $paramCounter = 0;

    /**
     * @param class-string $resourceModelClass
     */
    public function __construct(
        private readonly string                         $resourceModelClass,
        private readonly DatabaseAdapterInterface       $adapter,
        private readonly ResourceModelHydrator          $hydrator,
        private readonly ResourceModelRelationLoader    $relationLoader,
        private readonly ?ResourceModelMetadataRegistry $metadataRegistry = null,
        private readonly ?TypeCaster                    $typeCaster = null,
        /**
         * The owning mapper registry. When present (queries built through
         * DomainRepository::query() always supply it), fetch*As() default to it,
         * so callers no longer thread getMapperRegistry() into every fetch.
         */
        private readonly ?MapperRegistry                $mapperRegistry = null,
    ) {}

    private function resolveMapperRegistry(?MapperRegistry $explicit): MapperRegistry
    {
        return $explicit ?? $this->mapperRegistry ?? throw new \LogicException(
            'fetch*As() needs a MapperRegistry: this ResourceModelQuery was built without one, '
            . 'so pass it explicitly (or build the query via DomainRepository::query(), which supplies it).',
        );
    }

    // ------------------------------------------------------------------
    // WHERE predicates
    // ------------------------------------------------------------------

    /** @api */
    public function where(ColumnRef $column, Operator $operator, mixed $value): self
    {
        $this->assertColumnBelongsToCurrentResourceModel($column);
        $param = $this->nextParam();
        $this->wheres[] = [
            'kind' => 'comparison',
            'connector' => 'AND',
            'column' => $column,
            'operator' => $operator,
            'param' => $param,
            'value' => $this->normalizeComparisonValue($column, NullComparison::refuse($column->propertyName, $value)),
        ];

        return $this;
    }

    /** @api */
    public function orWhere(ColumnRef $column, Operator $operator, mixed $value): self
    {
        $this->assertColumnBelongsToCurrentResourceModel($column);
        $param = $this->nextParam();
        $this->wheres[] = [
            'kind' => 'comparison',
            'connector' => 'OR',
            'column' => $column,
            'operator' => $operator,
            'param' => $param,
            'value' => $this->normalizeComparisonValue($column, NullComparison::refuse($column->propertyName, $value)),
        ];

        return $this;
    }

    /** @api */
    public function whereNull(ColumnRef $column): self
    {
        return $this->addNull($column, negated: false, connector: 'AND');
    }

    /** @api */
    public function whereNotNull(ColumnRef $column): self
    {
        return $this->addNull($column, negated: true, connector: 'AND');
    }

    /** @api */
    public function orWhereNull(ColumnRef $column): self
    {
        return $this->addNull($column, negated: false, connector: 'OR');
    }

    /** @api */
    public function orWhereNotNull(ColumnRef $column): self
    {
        return $this->addNull($column, negated: true, connector: 'OR');
    }

    /**
     * @param list<mixed> $values
     *
     * @api
     */
    public function whereIn(ColumnRef $column, array $values): self
    {
        return $this->addIn($column, $values, negated: false, connector: 'AND');
    }

    /**
     * @param list<mixed> $values
     *
     * @api
     */
    public function whereNotIn(ColumnRef $column, array $values): self
    {
        return $this->addIn($column, $values, negated: true, connector: 'AND');
    }

    /** @api */
    public function whereBetween(ColumnRef $column, mixed $from, mixed $to): self
    {
        $this->assertColumnBelongsToCurrentResourceModel($column);
        $fromParam = $this->nextParam();
        $toParam = $this->nextParam();
        $this->wheres[] = [
            'kind' => 'between',
            'connector' => 'AND',
            'column' => $column,
            'fromParam' => $fromParam,
            'toParam' => $toParam,
            'from' => $this->normalizeComparisonValue($column, $from),
            'to' => $this->normalizeComparisonValue($column, $to),
        ];

        return $this;
    }

    /** @api A LikePattern matches its term literally (ESCAPE '!'); a string is sent as written. */
    public function whereLike(ColumnRef $column, string|LikePattern $pattern): self
    {
        return $this->likeComparison($column, Operator::Like, $pattern);
    }

    /**
     * One Way Phase 2: the single OR-group capability — match when ANY
     * of the given columns LIKEs the pattern, joined to its sibling
     * predicates with AND:
     *
     *     ... AND (`a` LIKE :g0 OR `b` LIKE :g1)
     *
     * This exists for free-text collection search pushed down to SQL
     * (one term over N declared fields). It is deliberately ONE flat
     * grouping — not a nested boolean builder: members are always
     * LIKE comparisons, always OR-joined inside, always AND-joined
     * outside. Patterns are bound as parameters; a LikePattern matches its
     * term literally, a string is sent as written.
     *
     * @param list<ColumnRef> $columns at least one; an empty list is refused
     *
     * @api
     */
    public function whereAnyLike(array $columns, string|LikePattern $pattern): self
    {
        $value = $pattern instanceof LikePattern ? $pattern->pattern : $pattern;
        if ($columns === []) {
            throw new \InvalidArgumentException('whereAnyLike() expects at least one column.');
        }

        $members = [];
        foreach ($columns as $column) {
            $this->assertColumnBelongsToCurrentResourceModel($column);
            $members[] = [
                'column' => $column,
                'param'  => $this->nextParam('g'),
                'value'  => $this->normalizeComparisonValue($column, $value),
            ];
        }

        $this->wheres[] = [
            'kind' => 'group',
            'connector' => 'AND',
            'operator' => Operator::Like,
            'members' => $members,
        ] + ($pattern instanceof LikePattern ? ['escape' => true] : []);

        return $this;
    }

    /** @api A LikePattern matches its term literally (ESCAPE '!'); a string is sent as written. */
    public function whereNotLike(ColumnRef $column, string|LikePattern $pattern): self
    {
        return $this->likeComparison($column, Operator::NotLike, $pattern);
    }

    private function likeComparison(ColumnRef $column, Operator $operator, string|LikePattern $pattern): self
    {
        $this->where($column, $operator, $pattern instanceof LikePattern ? $pattern->pattern : $pattern);
        if ($pattern instanceof LikePattern) {
            $this->wheres[array_key_last($this->wheres)]['escape'] = true;
        }

        return $this;
    }

    /**
     * Append a raw SQL fragment to the WHERE clause.
     *
     * Values are bound as named parameters. Use `?` for each binding.
     * Intended as an escape hatch — prefer the typed helpers.
     *
     * THE FRAGMENT IS TRUSTED VERBATIM, AND THAT IS THE WHOLE CONTRACT. The
     * BINDINGS are safe — they are bound, never interpolated — but $sql is
     * concatenated into the statement exactly as given. So this method is the
     * one door in the ORM through which SQL injection can still arrive, and it
     * arrives from the CALLER:
     *
     *     ->whereRaw('`status` = ? AND `score` > ?', [$status, $score])   // fine
     *     ->whereRaw('`name` = ' . $request->get('q'))                    // INJECTION
     *
     * Every VALUE belongs in a `?`. Every IDENTIFIER that is not written out
     * by hand belongs in {@see SqlIdentifier}. A fragment
     * assembled from request data is an injection the ORM cannot see, cannot
     * bind and cannot refuse — the name reads as "advanced", and this is what
     * advanced means here.
     *
     * @param array<int, mixed> $bindings
     */
    public function whereRaw(string $sql, array $bindings = []): self
    {
        $offsets = RawSqlScanner::placeholderOffsets($sql);
        if (!array_is_list($bindings)) {
            $bindings = array_values($bindings);
        }
        if (count($offsets) !== count($bindings)) {
            throw new \InvalidArgumentException(sprintf(
                'whereRaw() expects exactly %d binding(s), got %d.',
                count($offsets),
                count($bindings),
            ));
        }

        $params = [];
        $names = [];
        foreach ($bindings as $value) {
            $name = $this->nextParam('raw');
            $names[] = $name;
            $params[$name] = $value instanceof \BackedEnum ? $value->value : $value;
        }

        // Replace right-to-left so earlier offsets remain valid as the
        // string grows.
        for ($i = count($offsets) - 1; $i >= 0; $i--) {
            $sql = substr_replace($sql, ':' . $names[$i], $offsets[$i], 1);
        }

        $this->wheres[] = [
            'kind' => 'raw',
            'connector' => 'AND',
            'sql' => $sql,
            'params' => $params,
        ];

        return $this;
    }

    // ------------------------------------------------------------------
    // Relation eager-loading
    // ------------------------------------------------------------------

    /** @api */
    public function withRelation(RelationRef $relation): self
    {
        $this->assertRelationBelongsToCurrentResourceModel($relation);
        $this->relations[] = $relation;

        return $this;
    }

    /** @api */
    public function orderBy(ColumnRef $column, Direction $direction): self
    {
        $this->assertColumnBelongsToCurrentResourceModel($column);
        $this->orderBys[] = [
            'column' => $column,
            'direction' => $direction,
        ];

        return $this;
    }

    /**
     * Rows ordered by where a column's value stands in a list: the first
     * place's rows first, rows with an unlisted value after every place
     * (Direction::Desc reverses both). A place is a value or a list of values
     * that share it, and orderBy() after it breaks the ties:
     * `->orderByValues($status, ['new', ['contacted', 'called']], Direction::Asc)
     *  ->orderBy($createdAt, Direction::Desc)` is "un-worked first, then newest".
     * Bound like a where's values (ORDER BY CASE … END, see ValueRankOrdering);
     * count(), exists() and the aggregates leave it out. Refuses an empty list
     * and a NULL value, which CASE never matches.
     *
     * @param array<mixed> $values
     *
     * @api
     */
    public function orderByValues(ColumnRef $column, array $values, Direction $direction): self
    {
        $this->assertColumnBelongsToCurrentResourceModel($column);
        $places = [];
        foreach (ValueRankOrdering::places($values) as $place) {
            $bound = [];
            foreach ($place as $value) {
                $bound[$this->nextParam('o')] = $this->normalizeComparisonValue($column, $value);
            }
            $places[] = $bound;
        }
        $this->orderBys[] = ['column' => $column, 'direction' => $direction, 'places' => $places];

        return $this;
    }

    /**
     * Grouped and distinct reads (sumBy, maxBy, distinctValues) over the rows
     * this query matches, as its WHERE, tenant and soft-delete state stands now.
     *
     * @api
     */
    public function aggregate(): ResourceModelAggregate
    {
        if ($this->forUpdate) {
            LockingRead::refuse('aggregate()');
        }
        [$whereSql, $params] = $this->buildWhereAndParams();

        return new ResourceModelAggregate($this->adapter, $this->resourceModelClass, $this->metadata()->tableName, $whereSql, $params);
    }

    /**
     * A locking read: the rows stay locked until the transaction ends. Only
     * inside TransactionManager::run(); see LockingRead for what it refuses.
     *
     * @api
     */
    public function forUpdate(): self
    {
        $this->forUpdate = true;

        return $this;
    }

    /** @api */
    public function limit(int $limit): self
    {
        if ($limit < 0) {
            throw new \InvalidArgumentException('limit() expects a non-negative integer.');
        }
        $this->limitValue = $limit;
        return $this;
    }

    /** @api */
    public function offset(int $offset): self
    {
        if ($offset < 0) {
            throw new \InvalidArgumentException('offset() expects a non-negative integer.');
        }
        $this->offsetValue = $offset;
        return $this;
    }

    /**
     * Retracts an earlier system bypass: the two authorities are exclusive,
     * as they are on {@see \Semitexa\Orm\Repository\DomainRepository}.
     *
     * @api
     */
    public function forTenant(mixed $tenantValue): self
    {
        $this->tenantValue = $tenantValue;
        $this->systemScopeToken = null;

        return $this;
    }

    /** @api */
    public function includeSoftDeleted(): self
    {
        $this->includeSoftDeleted = true;
        $this->onlySoftDeleted = false;

        return $this;
    }

    /** @api */
    public function onlySoftDeleted(): self
    {
        $this->includeSoftDeleted = false;
        $this->onlySoftDeleted = true;

        return $this;
    }

    /**
     * Retracts an earlier forTenant(): a bypass reads across every tenant, so
     * leaving a tenant value behind would only describe the read inaccurately.
     *
     * @api
     */
    public function withoutTenantScope(SystemScopeToken $token): self
    {
        $this->systemScopeToken = $token;
        $this->tenantValue = null;

        return $this;
    }

    // ------------------------------------------------------------------
    // Execution
    // ------------------------------------------------------------------

    /**
     * @return list<object>
     *
     * @api
     */
    public function fetchAll(): array
    {
        $scope = $this->tenantScope();
        if ($this->forUpdate) {
            LockingRead::assertHolds($this->adapter);
        }
        $result = $this->adapter->execute($this->buildSql(), $this->buildParams());
        $items = array_map(
            fn (array $row): object => $this->hydrator->hydrate($row, $this->resourceModelClass),
            $result->rows,
        );

        if ($items !== [] && $this->relations !== []) {
            $this->relationLoader->loadRelations(
                $items,
                $this->resourceModelClass,
                array_map(static fn (RelationRef $relation): string => $relation->propertyName, $this->relations),
                $scope,
            );
        }

        return array_values($items);
    }

    /**
     * Fetch the first matching row or null.
     *
     * Unlike the previous implementation this does not mutate the builder —
     * a shallow clone with LIMIT 1 is used so the caller can re-run the
     * query afterwards without surprise.
     *
     * @api
     */
    public function fetchOne(): ?object
    {
        $clone = clone $this;
        $clone->limitValue = 1;
        $clone->offsetValue = $this->offsetValue;
        $items = $clone->fetchAll();

        return $items[0] ?? null;
    }

    /**
     * @return list<object>
     *
     * @api
     */
    public function fetchAllAs(string $domainModelClass, ?MapperRegistry $mapperRegistry = null): array
    {
        $registry = $this->resolveMapperRegistry($mapperRegistry);

        return array_map(
            fn (object $resourceModel): object => $registry->mapToDomain($resourceModel, $domainModelClass),
            $this->fetchAll(),
        );
    }

    /** @api */
    public function fetchOneAs(string $domainModelClass, ?MapperRegistry $mapperRegistry = null): ?object
    {
        $item = $this->fetchOne();

        if ($item === null) {
            return null;
        }

        return $this->resolveMapperRegistry($mapperRegistry)->mapToDomain($item, $domainModelClass);
    }

    /**
     * Total matching rows, ignoring LIMIT/OFFSET/ORDER BY.
     *
     * Uses the current WHERE / tenant / soft-delete state so the result
     * reflects what fetchAll() would return if LIMIT were removed.
     *
     * @api
     */
    public function count(): int
    {
        if ($this->forUpdate) {
            LockingRead::refuse('count()');
        }
        [$whereSql, $params] = $this->buildWhereAndParams();
        $metadata = $this->metadata();
        $sql = sprintf('SELECT COUNT(*) AS __c FROM %s%s', SqlIdentifier::quote($metadata->tableName), $whereSql);
        $result = $this->adapter->execute($sql, $params);
        $column = $result->fetchColumn();

        return is_numeric($column) ? (int) $column : 0;
    }

    /**
     * SUM over one column of the matching rows (0 when nothing matches).
     * Same WHERE / tenant / soft-delete state as fetchAll().
     *
     * @api
     */
    public function sum(ColumnRef $column): int|float
    {
        $value = $this->scalarAggregate('SUM', $column);
        if ($value === null) {
            return 0;
        }

        return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1)
            ? Row::asInt($value)
            : Row::asFloat($value);
    }

    /**
     * AVG over one column of the matching rows; null when nothing matches.
     *
     * @api
     */
    public function avg(ColumnRef $column): ?float
    {
        $value = $this->scalarAggregate('AVG', $column);

        return $value === null ? null : Row::asFloat($value);
    }

    /**
     * MIN of one column of the matching rows; null when nothing matches.
     * Returned as the driver's raw value (string/int) — cast at the call
     * site, the column's PHP type is the caller's context.
     *
     * @api
     */
    public function min(ColumnRef $column): mixed
    {
        return $this->scalarAggregate('MIN', $column);
    }

    /**
     * MAX of one column of the matching rows; null when nothing matches.
     *
     * @api
     */
    public function max(ColumnRef $column): mixed
    {
        return $this->scalarAggregate('MAX', $column);
    }

    /**
     * Row counts grouped by one column — the reporting workhorse:
     * `$q->countBy(ColumnRef::for(Task::class, 'status'))` →
     * `['open' => 12, 'done' => 30]`. Same WHERE / tenant / soft-delete
     * state as fetchAll(); groups ordered by count descending. NOTE: a SQL
     * NULL group surfaces under the '' array key (PHP null-key coercion) —
     * filter nulls in WHERE when that distinction matters.
     *
     * @return array<int|string, int>
     *
     * @api
     */
    public function countBy(ColumnRef $group): array
    {
        if ($this->forUpdate) {
            LockingRead::refuse('countBy()');
        }
        $this->assertColumnBelongsToCurrentResourceModel($group);
        [$whereSql, $params] = $this->buildWhereAndParams();
        $metadata = $this->metadata();
        $sql = sprintf(
            // Secondary sort on the group value: equal counts would otherwise
            // come back in a driver-dependent order.
            'SELECT %1$s AS __g, COUNT(*) AS __c FROM %2$s%3$s GROUP BY %1$s ORDER BY __c DESC, %1$s ASC',
            SqlIdentifier::quote($group->columnName),
            SqlIdentifier::quote($metadata->tableName),
            $whereSql,
        );

        $out = [];
        foreach ($this->adapter->execute($sql, $params)->rows as $row) {
            $group = Row::of($row);
            $out[$group->string('__g')] = $group->int('__c');
        }

        return $out;
    }

    /**
     * Matching rows per calendar day of a moment column, in one query:
     * `['2026-10-05' => 3, '2026-10-06' => 7]`, oldest first, days with no
     * row left out. Moments are stored in UTC, so these are UTC days. A
     * dashboard trend used to need one COUNT per day.
     *
     * @return array<string, int>
     *
     * @api
     */
    public function countByDay(ColumnRef $moment): array
    {
        if ($this->forUpdate) {
            LockingRead::refuse('countByDay()');
        }
        $this->assertColumnBelongsToCurrentResourceModel($moment);
        [$whereSql, $params] = $this->buildWhereAndParams();
        $sql = sprintf(
            'SELECT DATE(%1$s) AS __d, COUNT(*) AS __c FROM %2$s%3$s GROUP BY DATE(%1$s) ORDER BY __d ASC',
            SqlIdentifier::quote($moment->columnName),
            SqlIdentifier::quote($this->metadata()->tableName),
            $whereSql,
        );

        $out = [];
        foreach ($this->adapter->execute($sql, $params)->rows as $row) {
            $day = Row::of($row);
            if ($day->string('__d') !== '') {
                $out[substr($day->string('__d'), 0, 10)] = $day->int('__c');
            }
        }

        return $out;
    }

    private function scalarAggregate(string $function, ColumnRef $column): mixed
    {
        if ($this->forUpdate) {
            LockingRead::refuse(strtolower($function) . '()');
        }
        $this->assertColumnBelongsToCurrentResourceModel($column);
        [$whereSql, $params] = $this->buildWhereAndParams();
        $metadata = $this->metadata();
        $sql = sprintf(
            'SELECT %s(%s) AS __a FROM %s%s',
            $function,
            SqlIdentifier::quote($column->columnName),
            SqlIdentifier::quote($metadata->tableName),
            $whereSql,
        );

        $value = $this->adapter->execute($sql, $params)->fetchColumn();

        // fetchColumn() signals "no row / no column" as false; the SQL
        // aggregate itself signals "no matching rows" as NULL — normalize
        // both to null so callers see one empty-set shape.
        return $value === false ? null : $value;
    }

    /**
     * Whether at least one row matches — implemented as a cheap `LIMIT 1` probe.
     *
     * @api
     */
    public function exists(): bool
    {
        [$whereSql, $params] = $this->buildWhereAndParams();
        $metadata = $this->metadata();
        if ($this->forUpdate) {
            LockingRead::assertHolds($this->adapter);
        }
        $lock = $this->forUpdate ? LockingRead::clause($this->adapter) : '';
        $sql = sprintf('SELECT 1 FROM %s%s LIMIT 1%s', SqlIdentifier::quote($metadata->tableName), $whereSql, $lock);
        $result = $this->adapter->execute($sql, $params);

        return $result->rows !== [];
    }

    /**
     * Paginate the query (1-indexed pages).
     *
     * Executes one COUNT(*) query and one SELECT with LIMIT/OFFSET applied.
     * The returned `items` are resource-model instances; map them to
     * domain models via {@see PaginatedResult::map()} if needed.
     *
     * @return PaginatedResult<object>
     *
     * @api
     */
    public function paginate(int $page, int $perPage): PaginatedResult
    {
        if ($page < 1) {
            throw new \InvalidArgumentException('paginate() expects page >= 1.');
        }
        if ($perPage < 1) {
            throw new \InvalidArgumentException('paginate() expects perPage >= 1.');
        }

        $total = $this->count();

        // A page past the last one has no rows by definition — skip the
        // SELECT. This also keeps the offset below $total, so a hostile
        // ?page= value cannot overflow ($page - 1) * $perPage into a float.
        if ($total === 0 || $page - 1 > intdiv($total - 1, $perPage)) {
            $items = [];
        } else {
            $pageClone = clone $this;
            $pageClone->limitValue = $perPage;
            $pageClone->offsetValue = ($page - 1) * $perPage;
            $items = $pageClone->fetchAll();
        }

        return new PaginatedResult(
            items: $items,
            total: $total,
            page: $page,
            perPage: $perPage,
        );
    }

    /**
     * Paginate and map to a domain model.
     *
     * @return PaginatedResult<object>
     *
     * @api
     */
    public function paginateAs(int $page, int $perPage, string $domainModelClass, ?MapperRegistry $mapperRegistry = null): PaginatedResult
    {
        $raw = $this->paginate($page, $perPage);
        $registry = $this->resolveMapperRegistry($mapperRegistry);

        return $raw->map(
            static fn (object $rm): object => $registry->mapToDomain($rm, $domainModelClass),
        );
    }

    // ------------------------------------------------------------------
    // Introspection / debug
    // ------------------------------------------------------------------

    /**
     * The ResourceModel class this query reads — lets external query
     * machinery (e.g. the collection criteria compiler) mint
     * {@see ColumnRef}s for the right model without carrying the class
     * separately. Pure introspection; no effect on SQL assembly.
     *
     * @return class-string
     */
    public function resourceModelClass(): string
    {
        return $this->resourceModelClass;
    }

    public function toSql(): string
    {
        return $this->buildSql();
    }

    /**
     * @return array<string, mixed>
     */
    public function toParams(): array
    {
        return $this->buildParams();
    }

    /**
     * Produce a SQL string with parameter values interpolated — for logs
     * and debug output only. Not safe for execution.
     */
    public function toDebugSql(): string
    {
        return DebugSql::interpolate($this->buildSql(), $this->buildParams());
    }

    /**
     * What a bulk delete of this query's rows needs: its conditions as a read
     * would apply them, and the parts of a read a delete must refuse. Only for
     * {@see \Semitexa\Orm\Application\Service\Persistence\BulkResourceDelete}.
     *
     * @internal
     * @return array{metadata: ResourceModelMetadata, where: string, params: array<string, mixed>, ownConditions: int, matchesEveryRow: bool, limit: ?int, readOnlyParts: list<string>, onlySoftDeleted: bool, includeSoftDeleted: bool}
     */
    public function deletion(): array
    {
        [$where, $params] = $this->buildWhereAndParams();
        $readOnlyParts = array_keys(array_filter([
            'orderBy()' => $this->orderBys !== [],
            'offset()' => $this->offsetValue !== null,
            'withRelation()' => $this->relations !== [],
            'forUpdate()' => $this->forUpdate,
        ]));

        return [
            'metadata' => $this->metadata(),
            'where' => $where,
            'params' => $params,
            'ownConditions' => count($this->wheres),
            'matchesEveryRow' => WhereBranches::oneMatchesEveryRow(array_map(
                static fn (array $where): array => [$where['connector'], $where['kind'] === 'in' && $where['negated'] && $where['params'] === []],
                $this->wheres,
            )),
            'limit' => $this->limitValue,
            'readOnlyParts' => $readOnlyParts,
            'onlySoftDeleted' => $this->onlySoftDeleted,
            'includeSoftDeleted' => $this->includeSoftDeleted,
        ];
    }

    // ------------------------------------------------------------------
    // SQL assembly
    // ------------------------------------------------------------------

    private function buildSql(): string
    {
        $metadata = $this->metadata();
        [$whereSql, ] = $this->buildWhereAndParams();
        $sql = sprintf('SELECT * FROM %s%s', SqlIdentifier::quote($metadata->tableName), $whereSql);

        if ($this->orderBys !== []) {
            $parts = [];
            foreach ($this->orderBys as $orderBy) {
                $quoted = SqlIdentifier::quote($orderBy['column']->columnName);
                $parts[] = sprintf(
                    '%s %s',
                    isset($orderBy['places']) ? ValueRankOrdering::sql($quoted, $orderBy['places']) : $quoted,
                    $orderBy['direction']->value,
                );
            }
            $sql .= ' ORDER BY ' . implode(', ', $parts);
        }

        // MySQL rejects OFFSET without LIMIT. Emit a sentinel LIMIT that
        // covers any realistic result set when OFFSET is used without an
        // explicit LIMIT, preserving caller intent.
        if ($this->limitValue !== null) {
            $sql .= sprintf(' LIMIT %d', $this->limitValue);
            if ($this->offsetValue !== null) {
                $sql .= sprintf(' OFFSET %d', $this->offsetValue);
            }
        } elseif ($this->offsetValue !== null) {
            $sql .= sprintf(' LIMIT %d OFFSET %d', PHP_INT_MAX, $this->offsetValue);
        }

        return $sql . ($this->forUpdate ? LockingRead::clause($this->adapter) : '');
    }

    /**
     * @return array<string, mixed>
     */
    private function buildParams(): array
    {
        [, $params] = $this->buildWhereAndParams();
        foreach ($this->orderBys as $orderBy) {
            foreach ($orderBy['places'] ?? [] as $bound) {
                $params += $bound;
            }
        }

        return $params;
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildWhereAndParams(): array
    {
        $metadata = $this->metadata();
        /** @var list<SqlCondition> $policyConditions */
        $policyConditions = [];
        /** @var list<SqlCondition> $userConditions */
        $userConditions = [];
        [$tenantCondition, $params] = $this->tenantScope()->conditionFor($metadata);

        if ($tenantCondition !== null) {
            $policyConditions[] = [
                'connector' => 'AND',
                'sql' => $tenantCondition,
            ];
        }

        if ($metadata->softDelete !== null) {
            if ($this->onlySoftDeleted) {
                $policyConditions[] = [
                    'connector' => 'AND',
                    'sql' => sprintf('%s IS NOT NULL', SqlIdentifier::quote($metadata->softDelete->columnName)),
                ];
            } elseif (!$this->includeSoftDeleted) {
                $policyConditions[] = [
                    'connector' => 'AND',
                    'sql' => sprintf('%s IS NULL', SqlIdentifier::quote($metadata->softDelete->columnName)),
                ];
            }
        }

        foreach ($this->wheres as $where) {
            [$fragment, $wParams] = $this->renderWhere($where);
            $userConditions[] = [
                'connector' => $where['connector'],
                'sql' => $fragment,
            ];
            foreach ($wParams as $key => $value) {
                $params[$key] = $value;
            }
        }

        $conditions = $policyConditions;
        if ($userConditions !== []) {
            $userSql = '';
            $hasOrConnector = false;
            foreach ($userConditions as $index => $condition) {
                if ($index === 0) {
                    $userSql .= $condition['sql'];
                    continue;
                }

                if ($condition['connector'] === 'OR') {
                    $hasOrConnector = true;
                }
                $userSql .= ' ' . $condition['connector'] . ' ' . $condition['sql'];
            }

            $conditions[] = [
                'connector' => 'AND',
                'sql' => $hasOrConnector ? '(' . $userSql . ')' : $userSql,
            ];
        }

        if ($conditions === []) {
            return ['', $params];
        }

        $sql = ' WHERE ';
        foreach ($conditions as $index => $condition) {
            if ($index === 0) {
                $sql .= $condition['sql'];
                continue;
            }
            $sql .= ' ' . $condition['connector'] . ' ' . $condition['sql'];
        }

        return [$sql, $params];
    }

    /**
     * @param WhereClause $where
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function renderWhere(array $where): array
    {
        return match ($where['kind']) {
            'comparison' => [
                sprintf(
                    '%s %s :%s%s',
                    SqlIdentifier::quote($where['column']->columnName),
                    $where['operator']->value,
                    $where['param'],
                    isset($where['escape']) ? " ESCAPE '" . LikePattern::ESCAPE . "'" : '',
                ),
                [$where['param'] => $where['value']],
            ],
            'null' => [
                sprintf(
                    '%s IS %sNULL',
                    SqlIdentifier::quote($where['column']->columnName),
                    $where['negated'] ? 'NOT ' : '',
                ),
                [],
            ],
            // `x IN ()` is invalid SQL: an empty list renders as a
            // guaranteed-false (IN) or guaranteed-true (NOT IN) predicate, and
            // stays an 'in' so a write can tell it from a stated whereRaw().
            'in' => $where['params'] === [] ? [$where['negated'] ? '1 = 1' : '1 = 0', []] : [
                sprintf(
                    '%s %s (%s)',
                    SqlIdentifier::quote($where['column']->columnName),
                    $where['negated'] ? 'NOT IN' : 'IN',
                    implode(', ', array_map(static fn (string $name): string => ':' . $name, $where['params'])),
                ),
                array_combine($where['params'], $where['values']),
            ],
            'between' => [
                sprintf(
                    '%s BETWEEN :%s AND :%s',
                    SqlIdentifier::quote($where['column']->columnName),
                    $where['fromParam'],
                    $where['toParam'],
                ),
                [
                    $where['fromParam'] => $where['from'],
                    $where['toParam'] => $where['to'],
                ],
            ],
            'raw' => [
                '(' . $where['sql'] . ')',
                $where['params'],
            ],
            'group' => (function () use ($where): array {
                $fragments = [];
                $params = [];
                foreach ($where['members'] as $member) {
                    $fragments[] = sprintf(
                        '%s %s :%s%s',
                        SqlIdentifier::quote($member['column']->columnName),
                        $where['operator']->value,
                        $member['param'],
                        isset($where['escape']) ? " ESCAPE '" . LikePattern::ESCAPE . "'" : '',
                    );
                    $params[$member['param']] = $member['value'];
                }

                return ['(' . implode(' OR ', $fragments) . ')', $params];
            })(),
        };
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @param 'AND'|'OR' $connector
     */
    private function addNull(ColumnRef $column, bool $negated, string $connector): self
    {
        $this->assertColumnBelongsToCurrentResourceModel($column);
        $this->wheres[] = [
            'kind' => 'null',
            'connector' => $connector,
            'column' => $column,
            'negated' => $negated,
        ];

        return $this;
    }

    /**
     * @param list<mixed> $values
     * @param 'AND'|'OR' $connector
     */
    private function addIn(ColumnRef $column, array $values, bool $negated, string $connector): self
    {
        $this->assertColumnBelongsToCurrentResourceModel($column);

        $params = [];
        $casted = [];
        foreach ($values as $value) {
            $name = $this->nextParam('in');
            $params[] = $name;
            $casted[] = $this->normalizeComparisonValue($column, $value);
        }

        $this->wheres[] = [
            'kind' => 'in',
            'connector' => $connector,
            'column' => $column,
            'negated' => $negated,
            'params' => $params,
            'values' => $casted,
        ];

        return $this;
    }

    private function nextParam(string $hint = 'w'): string
    {
        return sprintf('%s%d', $hint, $this->paramCounter++);
    }

    private function metadata(): ResourceModelMetadata
    {
        return ($this->metadataRegistry ?? ResourceModelMetadataRegistry::default())->for($this->resourceModelClass);
    }

    private function tenantScope(): TenantReadScope
    {
        return TenantReadScope::from($this->tenantValue, $this->systemScopeToken);
    }

    private function assertColumnBelongsToCurrentResourceModel(ColumnRef $column): void
    {
        if ($column->resourceModelClass !== $this->resourceModelClass) {
            throw new \InvalidArgumentException(sprintf(
                'ColumnRef for %s cannot be used in query for %s.',
                $column->resourceModelClass,
                $this->resourceModelClass,
            ));
        }
    }

    private function assertRelationBelongsToCurrentResourceModel(RelationRef $relation): void
    {
        if ($relation->resourceModelClass !== $this->resourceModelClass) {
            throw new \InvalidArgumentException(sprintf(
                'RelationRef for %s cannot be used in query for %s.',
                $relation->resourceModelClass,
                $this->resourceModelClass,
            ));
        }
    }

    private function normalizeComparisonValue(ColumnRef $column, mixed $value): mixed
    {
        $metadata = $this->metadata();
        $columnMetadata = $metadata->column($column->propertyName);
        $typeCaster = $this->typeCaster ?? new TypeCaster();

        $cast = $typeCaster->castToDb($value instanceof \BackedEnum ? $value->value : $value, $this->toColumnDefinition($columnMetadata));

        // A JSON column encodes an array; any other was bound as "Array", and a != delete took every row.
        return is_array($cast) ? throw new \InvalidArgumentException(sprintf(
            'where() on %s takes one value, not an array: use whereIn() or whereNotIn() for a list.',
            $column->propertyName,
        )) : $cast;
    }

    private function toColumnDefinition(ColumnMetadata $column): ColumnDefinition
    {
        return new ColumnDefinition(
            name: $column->columnName,
            type: $column->type,
            phpType: $column->phpType,
            nullable: $column->nullable,
            length: $column->length,
            precision: $column->precision,
            scale: $column->scale,
            default: $column->default,
            isPrimaryKey: $column->isPrimaryKey,
            pkStrategy: $column->primaryKeyStrategy ?? 'auto',
            propertyName: $column->propertyName,
        );
    }
}
