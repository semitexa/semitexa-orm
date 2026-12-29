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

/** A third model of the table of {@see ShelfBookModel}: its reader is another one, over a column of its own. */
#[FromTable(name: 'shelf_books')]
final readonly class ShelfBookLoanModel
{
    /** @param list<ShelfAuthorModel|int> $editors */
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,
        #[Column(type: MySqlType::Int)]
        public int $lent_by,
        #[Column(type: MySqlType::Int)]
        public ?int $lent_to = null,
        #[BelongsTo(target: ShelfReaderModel::class, foreignKey: 'lent_by')]
        public ?ShelfReaderModel $lender = null,
        #[BelongsTo(target: ShelfReaderModel::class, foreignKey: 'lent_to')]
        public ?ShelfReaderModel $reader = null,
        #[BelongsTo(target: ShelfAuthorModel::class, foreignKey: 'lent_to')]
        public ?ShelfAuthorModel $lentToAuthor = null,
        #[ManyToMany(target: ShelfAuthorModel::class, pivotTable: 'shelf_editors', foreignKey: 'book_id', relatedKey: 'editor_id', writePolicy: RelationWritePolicy::SyncPivotOnly, onDelete: ForeignKeyAction::Cascade)]
        public array $editors = [],
    ) {}
}
