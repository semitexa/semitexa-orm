<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Schema;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Attribute\TenantScoped;

/** Its tenant_id is only implied, and {@see NoteOfTwoSliceModel}, before it by name, declares one: SchemaCollectorSharedColumnTest. */
#[FromTable(name: 'notes_of_two')]
#[TenantScoped(strategy: 'same_storage')]
final readonly class NoteOfTwoTenantModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Int)]
        public int $id,
    ) {}
}
