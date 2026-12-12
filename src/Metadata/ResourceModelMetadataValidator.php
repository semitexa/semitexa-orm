<?php

declare(strict_types=1);

namespace Semitexa\Orm\Metadata;

use Semitexa\Orm\Exception\InvalidColumnDeclarationException;
use Semitexa\Orm\Exception\InvalidRelationDeclarationException;
use Semitexa\Orm\Exception\InvalidSoftDeleteDeclarationException;
use Semitexa\Orm\Exception\InvalidResourceModelException;
use Semitexa\Orm\Exception\InvalidTenantPolicyException;

final class ResourceModelMetadataValidator
{
    public function validate(ResourceModelMetadata $metadata): void
    {
        /** @var class-string $resourceModelClass */
        $resourceModelClass = $metadata->className;
        $ref = new \ReflectionClass($resourceModelClass);

        if (!$ref->isFinal()) {
            throw new InvalidResourceModelException(sprintf(
                'ResourceModel %s must be final.',
                $metadata->className,
            ));
        }

        if (!$ref->isReadOnly()) {
            throw new InvalidResourceModelException(sprintf(
                'ResourceModel %s must be readonly.',
                $metadata->className,
            ));
        }

        if ($metadata->columns() === []) {
            throw new InvalidColumnDeclarationException(sprintf(
                'ResourceModel %s must declare at least one #[Column].',
                $metadata->className,
            ));
        }

        $primaryKeys = array_filter(
            $metadata->columns(),
            static fn (ColumnMetadata $column): bool => $column->isPrimaryKey,
        );
        if (count($primaryKeys) !== 1) {
            throw new InvalidColumnDeclarationException(sprintf(
                'ResourceModel %s must declare exactly one #[PrimaryKey] column.',
                $metadata->className,
            ));
        }

        foreach ($metadata->relations() as $relation) {
            if (!class_exists($relation->targetClass)) {
                throw new InvalidRelationDeclarationException(sprintf(
                    'Relation %s::$%s targets missing class %s.',
                    $metadata->className,
                    $relation->propertyName,
                    $relation->targetClass,
                ));
            }

            if ($relation->writePolicy === null) {
                throw new InvalidRelationDeclarationException(sprintf(
                    'Relation %s::$%s must declare a write policy.',
                    $metadata->className,
                    $relation->propertyName,
                ));
            }

            // An owned relation is WRITTEN from the property: its children or
            // pivot rows become exactly what it holds. A plain `array $tags = []`
            // reads back as [] when the relation was not loaded — "none", not
            // "unknown" — and saving that model deleted every row. Only a type
            // that can hold RelationState::notLoaded() tells the two apart.
            if (
                in_array($relation->writePolicy, [\Semitexa\Orm\Domain\Enum\RelationWritePolicy::CascadeOwned, \Semitexa\Orm\Domain\Enum\RelationWritePolicy::SyncPivotOnly], true)
                && $ref->hasProperty($relation->propertyName)
                && !\Semitexa\Orm\Domain\Model\RelationState::admittedBy($ref->getProperty($relation->propertyName)->getType())
            ) {
                throw new InvalidRelationDeclarationException(sprintf(
                    'Owned relation %s::$%s must be typed to hold %s (e.g. `array|RelationState $%s = []`): as a plain value, "not loaded" reads as "none" and saving the model deletes its rows.',
                    $metadata->className,
                    $relation->propertyName,
                    \Semitexa\Orm\Domain\Model\RelationState::class,
                    $relation->propertyName,
                ));
            }

            if (
                $relation->kind === RelationKind::ManyToMany
                && ($relation->pivotTable === null || $relation->relatedKey === null)
            ) {
                throw new InvalidRelationDeclarationException(sprintf(
                    'ManyToMany relation %s::$%s must define pivotTable and relatedKey.',
                    $metadata->className,
                    $relation->propertyName,
                ));
            }

            // One name for both sides makes a pivot with one key column: a sync then saves only one side.
            if (
                $relation->kind === RelationKind::ManyToMany
                && $relation->relatedKey !== null
                && strcasecmp($relation->foreignKey, $relation->relatedKey) === 0
            ) {
                throw new InvalidRelationDeclarationException(sprintf(
                    "ManyToMany relation %s::$%s names '%s' as both its foreignKey and its relatedKey, so its pivot table has one key column and saves only one side. "
                    . "Give the two sides their own names (for a relation to its own class, e.g. 'user_id' and 'friend_id').",
                    $metadata->className,
                    $relation->propertyName,
                    $relation->foreignKey,
                ));
            }

            if ($relation->kind === RelationKind::ManyToMany && $relation->writePolicy !== \Semitexa\Orm\Domain\Enum\RelationWritePolicy::SyncPivotOnly) {
                throw new InvalidRelationDeclarationException(sprintf(
                    'ManyToMany relation %s::$%s must use %s.',
                    $metadata->className,
                    $relation->propertyName,
                    \Semitexa\Orm\Domain\Enum\RelationWritePolicy::SyncPivotOnly->name,
                ));
            }

            if (
                $relation->kind !== RelationKind::ManyToMany
                && $relation->writePolicy === \Semitexa\Orm\Domain\Enum\RelationWritePolicy::SyncPivotOnly
            ) {
                throw new InvalidRelationDeclarationException(sprintf(
                    'Relation %s::$%s can use %s only for ManyToMany associations.',
                    $metadata->className,
                    $relation->propertyName,
                    \Semitexa\Orm\Domain\Enum\RelationWritePolicy::SyncPivotOnly->name,
                ));
            }
        }

        if ($metadata->tenantPolicy !== null) {
            if ($metadata->tenantPolicy->column === null || $metadata->tenantPolicy->column === '') {
                throw new InvalidTenantPolicyException(sprintf(
                    'Tenant policy on %s must declare a tenant column.',
                    $metadata->className,
                ));
            }

            $tenantColumn = $metadata->tenantPolicy->column;
            $matchesDeclaredColumn = $metadata->hasColumn($tenantColumn)
                || $this->hasDeclaredColumnName($metadata, $tenantColumn);

            if (!$matchesDeclaredColumn) {
                throw new InvalidTenantPolicyException(sprintf(
                    'Tenant policy column "%s" is not a declared column on %s.',
                    $tenantColumn,
                    $metadata->className,
                ));
            }
        }

        if ($metadata->ownerPolicy !== null) {
            $ownerColumn = $metadata->ownerPolicy->column;
            if (!$metadata->hasColumn($ownerColumn) && !$this->hasDeclaredColumnName($metadata, $ownerColumn)) {
                throw new InvalidTenantPolicyException(sprintf(
                    'Owner policy column "%s" is not a declared column on %s: declare it, or name the one that holds the owning account\'s id in #[OwnerScoped(column: ...)].',
                    $ownerColumn,
                    $metadata->className,
                ));
            }
            if ($metadata->primaryKeyProperty !== null && $metadata->ownerColumn()?->propertyName === $metadata->primaryKeyProperty) {
                throw new InvalidTenantPolicyException(sprintf('The owner column of %s cannot be its primary key.', $metadata->className));
            }
            // One column for both: the owner stamp would overwrite the tenant's.
            $ownerColumnName = $metadata->ownerColumn()?->columnName;
            if ($metadata->tenantPolicy !== null && $ownerColumnName !== null && $metadata->tenantColumn()?->columnName === $ownerColumnName) {
                throw new InvalidTenantPolicyException(sprintf(
                    'The owner column of %s is also its tenant column "%s": an account and a site need a column each.',
                    $metadata->className,
                    $ownerColumnName,
                ));
            }
        }

        if ($metadata->softDelete !== null) {
            if (!$metadata->hasColumn($metadata->softDelete->propertyName)) {
                throw new InvalidSoftDeleteDeclarationException(sprintf(
                    'Soft-delete column "%s" is not a declared column on %s.',
                    $metadata->softDelete->propertyName,
                    $metadata->className,
                ));
            }

            $column = $metadata->column($metadata->softDelete->propertyName);
            if (!$column->nullable) {
                throw new InvalidSoftDeleteDeclarationException(sprintf(
                    'Soft-delete column %s::$%s must be nullable.',
                    $metadata->className,
                    $metadata->softDelete->propertyName,
                ));
            }
        }
    }

    private function hasDeclaredColumnName(ResourceModelMetadata $metadata, string $columnName): bool
    {
        foreach ($metadata->columns() as $column) {
            if ($column->columnName === $columnName) {
                return true;
            }
        }

        return false;
    }
}
