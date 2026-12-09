<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Hydration;

use Semitexa\Orm\Domain\Model\RelationState;

use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Metadata\RelationKind;
use Semitexa\Orm\Metadata\RelationMetadata;
use Semitexa\Orm\Metadata\ResourceModelMetadata;
use Semitexa\Orm\Metadata\ResourceModelMetadataRegistry;
use Semitexa\Orm\Query\TenantReadScope;

final class ResourceModelRelationLoader
{
    /**
     * Values per `IN (...)` list. One list for every parent failed past the
     * driver's placeholder limit (SQLite 32,766, MySQL 65,535), and binding
     * grew with the square of its length: 20,000 parents took 3.05 s on
     * SQLite, 40,000 took 11.7 s (tk-orm-relation-loader-in-list-has-no-chunking).
     */
    public const IN_CHUNK = 1000;

    /** @param positive-int $inChunk values per IN list; lowered by tests */
    public function __construct(
        private readonly DatabaseAdapterInterface       $adapter,
        private readonly ResourceModelHydrator          $hydrator,
        private readonly ?ResourceModelMetadataRegistry $metadataRegistry = null,
        private readonly int                            $inChunk = self::IN_CHUNK,
    ) {}

    /**
     * Batch-load relations for a set of hydrated resource models.
     *
     * `$onlyRelations` accepts DOT PATHS for nested eager loading:
     * `['items.product', 'customer']` loads `items` and `customer` on the
     * roots, then recurses into the loaded items and batch-loads their
     * `product` — every level stays one `IN (...)` query per relation and per
     * IN_CHUNK parents, so a chain of depth D costs O(relations x D x
     * parents / IN_CHUNK) queries, never one per row.
     *
     * Tenant-scoped targets require an explicit scope, including when the
     * parent is unscoped. Never infer read authority from hydrated row data.
     * Omitting scope remains supported for unscoped targets.
     *
     * @param object[] $resourceModels
     * @param class-string $resourceModelClass
     * @param string[]|null $onlyRelations relation property names, dot paths allowed
     */
    public function loadRelations(
        array $resourceModels,
        string $resourceModelClass,
        ?array $onlyRelations = null,
        ?TenantReadScope $scope = null,
    ): void {
        if ($resourceModels === []) {
            return;
        }

        $metadata = ($this->metadataRegistry ?? ResourceModelMetadataRegistry::default())->for($resourceModelClass);
        $scope ??= TenantReadScope::from(null, null);

        // Split dot paths into this level's names + per-relation remainders.
        $topLevel = null;
        $nested = [];
        if ($onlyRelations !== null) {
            $topLevel = [];
            foreach ($onlyRelations as $path) {
                $dot = strpos($path, '.');
                $head = $dot === false ? $path : substr($path, 0, $dot);
                $topLevel[$head] = $head;
                if ($dot !== false) {
                    $nested[$head][] = substr($path, $dot + 1);
                }
            }
        }

        foreach ($metadata->relations() as $relation) {
            if ($topLevel !== null && !isset($topLevel[$relation->propertyName])) {
                continue;
            }

            // Fail before any relation read, including a ManyToMany pivot.
            $scope->conditionFor(($this->metadataRegistry ?? ResourceModelMetadataRegistry::default())->for($relation->targetClass));

            match ($relation->kind) {
                RelationKind::BelongsTo => $this->loadBelongsTo($resourceModels, $relation, $scope),
                RelationKind::HasMany => $this->loadHasMany($resourceModels, $relation, $resourceModelClass, $scope),
                RelationKind::OneToOne => $this->loadOneToOne($resourceModels, $relation, $resourceModelClass, $scope),
                RelationKind::ManyToMany => $this->loadManyToMany($resourceModels, $relation, $resourceModelClass, $scope),
            };

            $children = $nested[$relation->propertyName] ?? [];
            if ($children !== []) {
                $related = $this->collectLoadedRelated($resourceModels, $relation->propertyName);
                if ($related !== []) {
                    $this->loadRelations($related, $relation->targetClass, $children, $scope);
                }
            }
        }
    }

    /**
     * The just-loaded related models of one relation across all parents,
     * deduplicated by identity (belongsTo shares hydrated instances between
     * parents) — the input set for the next nesting level.
     *
     * @param object[] $resourceModels
     * @return list<object>
     */
    private function collectLoadedRelated(array $resourceModels, string $relationProperty): array
    {
        $out = [];
        foreach ($resourceModels as $resourceModel) {
            $raw = $this->prop($resourceModel::class, $relationProperty)->getValue($resourceModel);
            $value = $raw instanceof RelationState
                ? ($raw->isLoaded() ? $raw->value() : null)
                : $raw;
            if ($value === null) {
                continue;
            }
            if (is_iterable($value)) {
                foreach ($value as $item) {
                    if (is_object($item)) {
                        $out[spl_object_id($item)] = $item;
                    }
                }
                continue;
            }
            if (is_object($value)) {
                $out[spl_object_id($value)] = $value;
            }
        }

        return array_values($out);
    }

    /**
     * @param object[] $resourceModels
     */
    private function loadBelongsTo(array $resourceModels, RelationMetadata $relation, TenantReadScope $scope): void
    {
        $fkValues = $this->collectPropertyValues($resourceModels, $relation->foreignKey);
        if ($fkValues === []) {
            $this->markAllRelationsLoaded($resourceModels, $relation->propertyName, null);
            return;
        }

        $targetMetadata = ($this->metadataRegistry ?? ResourceModelMetadataRegistry::default())->for($relation->targetClass);
        $targetPkProperty = $targetMetadata->primaryKeyProperty ?? 'id';
        $targetPkColumn = $targetMetadata->column($targetPkProperty)->columnName;
        /** @var list<int|string> $fkValuesList */
        $fkValuesList = array_keys($fkValues);
        $rows = $this->fetchRowsByColumn($targetMetadata, $targetPkColumn, $fkValuesList, $scope);

        $indexed = [];
        foreach ($rows as $row) {
            $related = $this->hydrator->hydrate($row, $relation->targetClass);
            $pk = $this->arrayKeyFrom($this->prop($related::class, $targetPkProperty)->getValue($related));
            $indexed[$pk] = $related;
        }

        foreach ($resourceModels as $resourceModel) {
            $fkValue = $this->prop($resourceModel::class, $relation->foreignKey)->getValue($resourceModel);
            if ($fkValue === null) {
                $this->relationState($resourceModel, $relation->propertyName)->markLoaded(null);
                continue;
            }

            $fk = $this->arrayKeyFrom($fkValue);
            $this->relationState($resourceModel, $relation->propertyName)->markLoaded($indexed[$fk] ?? null);
        }
    }

    /**
     * @param object[] $resourceModels
     * @param class-string $parentResourceModelClass
     */
    private function loadHasMany(array $resourceModels, RelationMetadata $relation, string $parentResourceModelClass, TenantReadScope $scope): void
    {
        $parentMetadata = ($this->metadataRegistry ?? ResourceModelMetadataRegistry::default())->for($parentResourceModelClass);
        $parentPkProperty = $parentMetadata->primaryKeyProperty ?? 'id';
        $parentIds = $this->collectPropertyValues($resourceModels, $parentPkProperty);
        if ($parentIds === []) {
            $this->markAllRelationsLoaded($resourceModels, $relation->propertyName, []);
            return;
        }

        $targetMetadata = ($this->metadataRegistry ?? ResourceModelMetadataRegistry::default())->for($relation->targetClass);
        $fkColumn = $targetMetadata->column($relation->foreignKey)->columnName;
        /** @var list<int|string> $parentIdsList */
        $parentIdsList = array_keys($parentIds);
        $rows = $this->fetchRowsByColumn($targetMetadata, $fkColumn, $parentIdsList, $scope);

        $grouped = [];
        foreach ($rows as $row) {
            $related = $this->hydrator->hydrate($row, $relation->targetClass);
            $fk = $this->arrayKeyFrom($this->prop($related::class, $relation->foreignKey)->getValue($related));
            $grouped[$fk][] = $related;
        }

        foreach ($resourceModels as $resourceModel) {
            $parentId = $this->arrayKeyFrom($this->prop($resourceModel::class, $parentPkProperty)->getValue($resourceModel));
            $this->relationState($resourceModel, $relation->propertyName)->markLoaded($grouped[$parentId] ?? []);
        }
    }

    /**
     * @param object[] $resourceModels
     * @param class-string $parentResourceModelClass
     */
    private function loadOneToOne(array $resourceModels, RelationMetadata $relation, string $parentResourceModelClass, TenantReadScope $scope): void
    {
        $parentMetadata = ($this->metadataRegistry ?? ResourceModelMetadataRegistry::default())->for($parentResourceModelClass);
        $parentPkProperty = $parentMetadata->primaryKeyProperty ?? 'id';
        $parentIds = $this->collectPropertyValues($resourceModels, $parentPkProperty);
        if ($parentIds === []) {
            $this->markAllRelationsLoaded($resourceModels, $relation->propertyName, null);
            return;
        }

        $targetMetadata = ($this->metadataRegistry ?? ResourceModelMetadataRegistry::default())->for($relation->targetClass);
        $fkColumn = $targetMetadata->column($relation->foreignKey)->columnName;
        /** @var list<int|string> $parentIdsList */
        $parentIdsList = array_keys($parentIds);
        $rows = $this->fetchRowsByColumn($targetMetadata, $fkColumn, $parentIdsList, $scope);

        $indexed = [];
        foreach ($rows as $row) {
            $related = $this->hydrator->hydrate($row, $relation->targetClass);
            $fk = $this->arrayKeyFrom($this->prop($related::class, $relation->foreignKey)->getValue($related));
            $indexed[$fk] = $related;
        }

        foreach ($resourceModels as $resourceModel) {
            $parentId = $this->arrayKeyFrom($this->prop($resourceModel::class, $parentPkProperty)->getValue($resourceModel));
            $this->relationState($resourceModel, $relation->propertyName)->markLoaded($indexed[$parentId] ?? null);
        }
    }

    /**
     * @param object[] $resourceModels
     * @param class-string $parentResourceModelClass
     */
    private function loadManyToMany(array $resourceModels, RelationMetadata $relation, string $parentResourceModelClass, TenantReadScope $scope): void
    {
        $parentMetadata = ($this->metadataRegistry ?? ResourceModelMetadataRegistry::default())->for($parentResourceModelClass);
        $parentPkProperty = $parentMetadata->primaryKeyProperty ?? 'id';
        $parentIds = $this->collectPropertyValues($resourceModels, $parentPkProperty);
        if ($parentIds === []) {
            $this->markAllRelationsLoaded($resourceModels, $relation->propertyName, []);
            return;
        }

        // Both are nullable on the metadata because the other relation kinds do
        // not carry them. Null here is a broken ManyToMany declaration, and
        // quoting null would yield an empty identifier rather than an error.
        $relatedKey = $relation->relatedKey;
        $pivotTable = $relation->pivotTable;
        if ($relatedKey === null || $pivotTable === null) {
            throw new \LogicException(sprintf(
                'ManyToMany relation %s is missing its pivot table or related key.',
                $relation->propertyName,
            ));
        }

        $pivotRows = [];
        foreach (array_chunk(array_keys($parentIds), $this->inChunk) as $chunk) {
            $parentIdParams = $this->buildInParams($chunk);
            $pivotSql = sprintf(
                'SELECT %s, %s FROM %s WHERE %s IN (%s)',
                SqlIdentifier::quote($relation->foreignKey),
                SqlIdentifier::quote($relatedKey),
                SqlIdentifier::quote($pivotTable),
                SqlIdentifier::quote($relation->foreignKey),
                $this->placeholdersForParams($parentIdParams),
            );
            array_push($pivotRows, ...$this->adapter->execute($pivotSql, $parentIdParams)->rows);
        }

        if ($pivotRows === []) {
            $this->markAllRelationsLoaded($resourceModels, $relation->propertyName, []);
            return;
        }

        $targetMetadata = ($this->metadataRegistry ?? ResourceModelMetadataRegistry::default())->for($relation->targetClass);
        $targetPkProperty = $targetMetadata->primaryKeyProperty ?? 'id';
        $targetPkColumn = $targetMetadata->column($targetPkProperty)->columnName;

        $relatedIds = [];
        $pivotMap = [];
        foreach ($pivotRows as $row) {
            $parentId = $this->arrayKeyFrom($row[$relation->foreignKey]);
            $relatedId = $this->arrayKeyFrom($row[$relatedKey]);
            $relatedIds[$relatedId] = $relatedId;
            $pivotMap[$parentId][] = $relatedId;
        }

        /** @var list<int|string> $relatedIdsList */
        $relatedIdsList = array_keys($relatedIds);
        $rows = $this->fetchRowsByColumn($targetMetadata, $targetPkColumn, $relatedIdsList, $scope);

        $indexed = [];
        foreach ($rows as $row) {
            $related = $this->hydrator->hydrate($row, $relation->targetClass);
            $pk = $this->arrayKeyFrom($this->prop($related::class, $targetPkProperty)->getValue($related));
            $indexed[$pk] = $related;
        }

        foreach ($resourceModels as $resourceModel) {
            $parentId = $this->arrayKeyFrom($this->prop($resourceModel::class, $parentPkProperty)->getValue($resourceModel));
            $items = [];
            foreach ($pivotMap[$parentId] ?? [] as $relatedId) {
                if (isset($indexed[$relatedId])) {
                    $items[] = $indexed[$relatedId];
                }
            }
            $this->relationState($resourceModel, $relation->propertyName)->markLoaded($items);
        }
    }

    /**
     * @param object[] $resourceModels
     * @return array<int|string, mixed>
     */
    private function collectPropertyValues(array $resourceModels, string $propertyName): array
    {
        $values = [];
        foreach ($resourceModels as $resourceModel) {
            $property = $this->prop($resourceModel::class, $propertyName);
            if (!$property->isInitialized($resourceModel)) {
                continue;
            }

            $value = $property->getValue($resourceModel);
            if ($value !== null) {
                $key = $this->arrayKeyFrom($value);
                $values[$key] = $key;
            }
        }

        return $values;
    }

    /**
     * @param list<int|string> $values
     * @return array<int, array<string, mixed>>
     */
    private function fetchRowsByColumn(
        ResourceModelMetadata $metadata,
        string $columnName,
        array $values,
        TenantReadScope $scope,
    ): array {
        [$tenantCondition, $tenantParams] = $scope->conditionFor($metadata);
        $rows = [];

        foreach (array_chunk($values, $this->inChunk) as $chunk) {
            $params = $this->buildInParams($chunk);
            $sql = sprintf(
                'SELECT * FROM %s WHERE %s IN (%s)',
                SqlIdentifier::quote($metadata->tableName),
                SqlIdentifier::quote($columnName),
                $this->placeholdersForParams($params),
            );

            if ($tenantCondition !== null) {
                $sql .= ' AND ' . $tenantCondition;
                $params += $tenantParams;
            }

            // The same implicit gate ResourceModelQuery applies to the root read:
            // a soft-deleted row is gone, and must not come back as a relation.
            if ($metadata->softDelete !== null) {
                $sql .= sprintf(' AND %s IS NULL', SqlIdentifier::quote($metadata->softDelete->columnName));
            }

            array_push($rows, ...$this->adapter->execute($sql, $params)->rows);
        }

        return $rows;
    }

    /**
     * @param object[] $resourceModels
     */
    private function markAllRelationsLoaded(array $resourceModels, string $relationProperty, mixed $value): void
    {
        foreach ($resourceModels as $resourceModel) {
            $this->relationState($resourceModel, $relationProperty)->markLoaded($value);
        }
    }

    private function relationState(object $resourceModel, string $relationProperty): RelationState
    {
        $property = $this->prop($resourceModel::class, $relationProperty);
        $current = $property->getValue($resourceModel);

        if (!$current instanceof RelationState) {
            throw new \LogicException(sprintf(
                'Relation property %s::$%s must be initialized as %s before eager loading.',
                $resourceModel::class,
                $relationProperty,
                RelationState::class,
            ));
        }

        return $current;
    }

    /**
     * @param list<int|string> $values
     * @return array<string, int|string>
     */
    private function buildInParams(array $values): array
    {
        $params = [];

        foreach ($values as $index => $value) {
            $params['in_' . $index] = $value;
        }

        return $params;
    }

    /**
     * @param array<string, int|string> $params
     */
    private function placeholdersForParams(array $params): string
    {
        return implode(', ', array_map(
            static fn (string $key): string => ':' . $key,
            array_keys($params),
        ));
    }

    private function arrayKeyFrom(mixed $value): int|string
    {
        if (is_int($value) || is_string($value)) {
            return $value;
        }

        throw new \LogicException(sprintf(
            'Expected int|string relation key, got %s.',
            get_debug_type($value),
        ));
    }

    /**
     * Cached ReflectionProperty lookup. Relation batching calls these in
     * per-row loops; a ReflectionProperty binds to the CLASS (getValue takes
     * the instance), so one instance per class::property serves every row.
     *
     * @var array<string, \ReflectionProperty>
     */
    private array $propertyCache = [];

    /**
     * @param class-string $class
     */
    private function prop(string $class, string $property): \ReflectionProperty
    {
        return $this->propertyCache[$class . '::' . $property]
            ??= new \ReflectionProperty($class, $property);
    }
}
