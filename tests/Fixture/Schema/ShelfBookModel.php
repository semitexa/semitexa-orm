<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Schema;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\BelongsTo;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\Deprecated;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Enum\ForeignKeyAction;

/** One of two models of its table, the first by name. */
#[FromTable(name: 'shelf_books')]
final readonly class ShelfBookModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,
        #[Column(type: MySqlType::Int)]
        public int $author_id,
        #[Column(type: MySqlType::Int)]
        public ?int $reader_id = null,
        #[Deprecated]
        #[Column(type: MySqlType::Int, default: 0)]
        public int $pages = 0,
        #[BelongsTo(target: ShelfAuthorModel::class, foreignKey: 'author_id', onDelete: ForeignKeyAction::Cascade, onUpdate: ForeignKeyAction::Restrict)]
        public ?ShelfAuthorModel $author = null,
        #[BelongsTo(target: ShelfReaderModel::class, foreignKey: 'reader_id', onDelete: ForeignKeyAction::Cascade, onUpdate: ForeignKeyAction::Cascade)]
        public ?ShelfReaderModel $reader = null,
    ) {}
}
