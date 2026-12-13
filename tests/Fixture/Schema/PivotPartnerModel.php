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

/** Declares pivot_orphan_links after PivotUnresolvedModel, with a target that resolves (SchemaCollectorPivotKeysTest). */
#[FromTable(name: 'pivot_partners')]
final readonly class PivotPartnerModel
{
    /** @param list<object|int> $orphans */
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,

        #[ManyToMany(target: PivotUnresolvedModel::class, pivotTable: 'pivot_orphan_links', foreignKey: 'other_id', relatedKey: 'orphan_id', writePolicy: RelationWritePolicy::SyncPivotOnly)]
        public array|RelationState $orphans = [],
    ) {}
}
