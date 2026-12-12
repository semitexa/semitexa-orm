<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Owner;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\OwnerScoped;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Attribute\TenantScoped;

/** The owner column stores the account's uuid as 16 bytes, as platform-user's own id does. */
#[FromTable(name: 'binary_owned_notes')]
#[TenantScoped(column: 'tenant_id')]
#[OwnerScoped(column: 'owner_id')]
final readonly class BinaryOwnedNoteResource
{
    use \Semitexa\Orm\Metadata\HasColumnReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,

        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,

        #[Column(name: 'owner_id', type: MySqlType::Binary, length: 16)]
        public string $ownerId,

        #[Column(type: MySqlType::Varchar, length: 255)]
        public string $body,
    ) {}
}
