<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Schema;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\PrimaryKey;

/** Two valid #[Index]es, one naming its columns in another case (SchemaCollectorIndexColumnTest). */
#[FromTable(name: 'index_valid_items')]
#[Index(columns: ['title'])]
#[Index(columns: ['ID', 'Title'], name: 'idx_index_valid_items_case')]
final readonly class IndexValidModel
{
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $title,
    ) {}
}
