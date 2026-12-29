<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Schema;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\HasMany;
use Semitexa\Orm\Attribute\PrimaryKey;

/** The other side of {@see ShelfBookModel::$author}: it says nothing of ON DELETE. */
#[FromTable(name: 'shelf_authors')]
final readonly class ShelfAuthorModel
{
    /** @param list<ShelfBookModel> $books */
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[HasMany(target: ShelfBookModel::class, foreignKey: 'author_id')]
        public array $books = [],
    ) {}
}
