<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Persistence;

use Semitexa\Orm\Metadata\ColumnMetadata;
use Semitexa\Orm\Metadata\ResourceModelMetadata;
use Semitexa\Orm\Query\OwnerScope;
use Semitexa\Orm\Query\SystemScopeToken;

/**
 * Immutable per-operation tenant scope.
 *
 * AggregateWriteEngine is shared by all coroutines in a worker, so write scope
 * must travel on the call stack and must never be stored as mutable engine
 * state. A SystemScopeToken is deliberately reduced to a boolean here: its
 * presence is the explicit audit marker for an unscoped system write.
 */
final readonly class TenantWriteScope
{
    private function __construct(
        public mixed $tenantValue,
        public bool $bypass,
        public OwnerScope $owner,
    ) {}

    /** No owner given: the signed-in account, as every write of an #[OwnerScoped] model defaults to. */
    public static function from(mixed $tenantValue, ?SystemScopeToken $systemScopeToken, ?OwnerScope $owner = null): self
    {
        return new self($tenantValue, $systemScopeToken !== null, $owner ?? OwnerScope::ambient());
    }

    /** The tenant column a write of $metadata is scoped to; null when unscoped or bypassed. */
    public function tenantColumn(ResourceModelMetadata $metadata): ?ColumnMetadata
    {
        if ($metadata->tenantPolicy === null || $this->bypass) {
            return null;
        }
        if ($this->tenantValue === null) {
            throw new \LogicException(sprintf(
                'Write for tenant-scoped resource model %s requires tenant context. Call forTenant() or withoutTenantScope().',
                $metadata->className,
            ));
        }

        return $metadata->tenantColumn();
    }

    /**
     * The tenant and owner columns a write of $metadata is scoped to, each
     * with its parameter name, the value to bind in a WHERE (cast to the
     * column) and the value to stamp on the model. Throws before any SQL when
     * a scope is missing.
     *
     * @return list<array{ColumnMetadata, string, mixed, mixed}>
     */
    public function guards(ResourceModelMetadata $metadata): array
    {
        $guards = [];
        $tenantColumn = $this->tenantColumn($metadata);
        if ($tenantColumn !== null) {
            $guards[] = [$tenantColumn, '__tenant_scope', $this->tenantValue, $this->tenantValue];
        }
        $owner = $this->owner->resolveFor($metadata, 'A write');
        if ($owner !== null) {
            $guards[] = [$owner[0], '__owner_scope', $owner[2], $owner[1]];
        }

        return $guards;
    }
}
