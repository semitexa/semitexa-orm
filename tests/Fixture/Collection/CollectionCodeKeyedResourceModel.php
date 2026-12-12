<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Collection;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Metadata\HasColumnReferences;
use Semitexa\Orm\Metadata\HasRelationReferences;

/** A model whose primary key is not called `id`: sort ties break on `code`. */
#[FromTable(name: 'collection_codes')]
final readonly class CollectionCodeKeyedResourceModel
{
    use HasColumnReferences;
    use HasRelationReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 32)]
        public string $code,

        #[Column(type: MySqlType::Varchar, length: 120)]
        public string $label,
    ) {
    }
}
