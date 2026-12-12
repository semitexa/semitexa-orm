<?php

declare(strict_types=1);

namespace Semitexa\Orm\Query;

use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Metadata\ResourceModelMetadata;

/**
 * Authority for one read, carried through every eager-loading level.
 * Keep it on the call stack: a relation loader can serve several coroutines.
 */
final readonly class TenantReadScope
{
    private function __construct(
        private mixed $tenantValue,
        private bool $bypass,
        private OwnerScope $owner,
    ) {}

    /** No owner given: the signed-in account, as every read of an #[OwnerScoped] model defaults to. */
    public static function from(mixed $tenantValue, ?SystemScopeToken $systemScopeToken, ?OwnerScope $owner = null): self
    {
        return new self($tenantValue, $systemScopeToken !== null, $owner ?? OwnerScope::ambient());
    }

    /**
     * Use the target's metadata: its tenant column need not match the root's.
     *
     * @return array{0: ?string, 1: array<string, mixed>}
     */
    public function conditionFor(ResourceModelMetadata $metadata): array
    {
        $conditions = [];
        $params = [];
        if ($metadata->tenantPolicy !== null && !$this->bypass) {
            if ($this->tenantValue === null) {
                throw new \LogicException(sprintf(
                    'Query for tenant-scoped resource model %s requires tenant context. Call forTenant() or withoutTenantScope().',
                    $metadata->className,
                ));
            }
            $column = $metadata->tenantColumn();
            if ($column === null) {
                throw new \LogicException(sprintf('Tenant metadata is missing for %s.', $metadata->className));
            }
            $conditions[] = sprintf('%s = :tenant_scope', SqlIdentifier::quote($column->columnName));
            $params['tenant_scope'] = $this->tenantValue;
        }
        // An independent axis: withoutTenantScope() does not lift it, nor
        // acrossOwners() the tenant. Throws before any SQL when nobody is signed in.
        $owner = $this->owner->resolveFor($metadata, 'A read');
        if ($owner !== null) {
            $conditions[] = sprintf('%s = :owner_scope', SqlIdentifier::quote($owner[0]->columnName));
            $params['owner_scope'] = $owner[2];
        }

        return $conditions === [] ? [null, []] : [implode(' AND ', $conditions), $params];
    }
}
