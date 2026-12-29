<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Schema;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\HasMany;
use Semitexa\Orm\Attribute\PrimaryKey;

/** The other side of {@see ShelfBookModel::$reader}, and after it by name: what it leaves to the default is what the key gets. */
#[FromTable(name: 'shelf_readers')]
final readonly class ShelfReaderModel
{
    /** @param list<ShelfBookModel> $books */
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[HasMany(target: ShelfBookModel::class, foreignKey: 'READER_ID')]
        public array $books = [],
    ) {}
}
