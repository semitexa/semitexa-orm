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

/** A second resource of pivot_posts declaring $tags again, with other keys (SchemaCollectorPivotKeysTest). */
#[FromTable(name: 'pivot_posts')]
final readonly class InvalidPivotPostSliceModel
{
    /** @param list<object|int> $tags */
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,

        #[ManyToMany(target: PivotTagModel::class, pivotTable: 'pivot_post_tags', foreignKey: 'post_id', relatedKey: 'label_id', writePolicy: RelationWritePolicy::SyncPivotOnly)]
        public array|RelationState $tags = [],
    ) {}
}
