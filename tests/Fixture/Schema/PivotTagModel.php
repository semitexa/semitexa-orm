<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Schema;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\ManyToMany;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Enum\RelationWritePolicy;
use Semitexa\Orm\Domain\Model\RelationState;

/** The other side, naming the same two keys swapped (SchemaCollectorPivotKeysTest). */
#[FromTable(name: 'pivot_tags')]
final readonly class PivotTagModel
{
    /** @param list<PivotPostModel|int> $posts */
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,

        #[ManyToMany(target: PivotPostModel::class, pivotTable: 'pivot_post_tags', foreignKey: 'tag_id', relatedKey: 'post_id', writePolicy: RelationWritePolicy::SyncPivotOnly)]
        public array|RelationState $posts = [],
    ) {}
}
