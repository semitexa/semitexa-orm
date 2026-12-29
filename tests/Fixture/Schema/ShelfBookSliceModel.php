<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Schema;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\BelongsTo;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\ManyToMany;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Enum\ForeignKeyAction;
use Semitexa\Orm\Domain\Enum\RelationWritePolicy;

/** The second model of the table of {@see ShelfBookModel}: it has the key of the author under another name, and the pages in use. */
#[FromTable(name: 'shelf_books')]
final readonly class ShelfBookSliceModel
{
    /** @param list<ShelfAuthorModel|int> $editors */
    public function __construct(
        #[PrimaryKey(strategy: 'uuid')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,
        #[Column(name: 'author_id', type: MySqlType::Int)]
        public int $authorId,
        /** A column, where {@see ShelfBookModel} has a relation of this name. */
        #[Column(name: 'reader_id', type: MySqlType::Int)]
        public ?int $reader = null,
        #[Column(type: MySqlType::Int, default: '0')]
        public int $pages = 0,
        #[BelongsTo(target: ShelfAuthorModel::class, foreignKey: 'author_id', onDelete: ForeignKeyAction::NoAction, onUpdate: ForeignKeyAction::Cascade)]
        public ?ShelfAuthorModel $writer = null,
        /** By another pivot than {@see ShelfBookLoanModel} has under this name. */
        #[ManyToMany(target: ShelfAuthorModel::class, pivotTable: 'shelf_proofs', foreignKey: 'book_id', relatedKey: 'reader_id', writePolicy: RelationWritePolicy::SyncPivotOnly)]
        public array $editors = [],
    ) {}
}
