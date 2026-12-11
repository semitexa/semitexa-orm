<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Schema;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\PrimaryKey;

/** An #[Index] naming `titel`, a column the table lacks (SchemaCollectorIndexColumnTest). */
#[FromTable(name: 'index_typo_items')]
#[Index(columns: ['id', 'titel'])]
final readonly class IndexTypoModel
{
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $title,
    ) {}
}
