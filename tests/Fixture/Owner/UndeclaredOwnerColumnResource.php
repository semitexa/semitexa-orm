<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Owner;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\OwnerScoped;
use Semitexa\Orm\Attribute\PrimaryKey;

/** Names an owner column it does not declare: refused by the metadata validator. */
#[FromTable(name: 'undeclared_owner_notes')]
#[OwnerScoped(column: 'account_id')]
final readonly class UndeclaredOwnerColumnResource
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,
    ) {}
}
