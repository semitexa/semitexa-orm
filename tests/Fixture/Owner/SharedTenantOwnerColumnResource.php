<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Owner;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\OwnerScoped;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Attribute\TenantScoped;

/** Names one column for the tenant and the owner: refused by the metadata validator. */
#[FromTable(name: 'shared_column_notes')]
#[TenantScoped(column: 'tenant_id')]
#[OwnerScoped(column: 'tenant_id')]
final readonly class SharedTenantOwnerColumnResource
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,

        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,
    ) {}
}
