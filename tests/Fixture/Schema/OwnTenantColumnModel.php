<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Schema;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Attribute\TenantScoped;

/** Declares a tenant_id otherwise than #[TenantScoped] implies it: SchemaCollectorSharedColumnTest. */
#[FromTable(name: 'notes_with_their_own_tenant')]
#[TenantScoped(strategy: 'same_storage')]
final readonly class OwnTenantColumnModel
{
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: MySqlType::Varchar, length: 64)]
        public ?string $tenant_id,
    ) {}
}
