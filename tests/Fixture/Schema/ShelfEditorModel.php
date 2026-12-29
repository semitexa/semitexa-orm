<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Schema;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\ManyToMany;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Enum\RelationWritePolicy;

/** The pivot of {@see ShelfBookLoanModel}'s $editors with a model of its own, where both columns may be empty. */
#[FromTable(name: 'shelf_editors')]
final readonly class ShelfEditorModel
{
    /** @param list<\stdClass|int> $tags */
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: MySqlType::Varchar, length: 36)]
        public ?string $book_id = null,
        #[Column(type: MySqlType::Int)]
        public ?int $editor_id = null,
        /** To what has no table, so there is no pivot either. */
        #[ManyToMany(target: \stdClass::class, pivotTable: 'shelf_tags', foreignKey: 'editor_id', relatedKey: 'tag_id', writePolicy: RelationWritePolicy::SyncPivotOnly)]
        public array $tags = [],
    ) {}
}
