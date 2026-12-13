<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Metadata;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\ManyToMany;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Enum\RelationWritePolicy;
use Semitexa\Orm\Domain\Model\RelationState;

/** A self-relation whose two keys share one name: the pivot would hold one column (ResourceModelMetadataValidatorTest). */
#[FromTable(name: 'same_key_users')]
final readonly class InvalidSameKeyFriendResourceModel
{
    /** @param list<InvalidSameKeyFriendResourceModel|int> $friends */
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,

        #[ManyToMany(target: InvalidSameKeyFriendResourceModel::class, pivotTable: 'same_key_friendships', foreignKey: 'user_id', relatedKey: 'user_id', writePolicy: RelationWritePolicy::SyncPivotOnly)]
        public array|RelationState $friends = [],
    ) {}
}
