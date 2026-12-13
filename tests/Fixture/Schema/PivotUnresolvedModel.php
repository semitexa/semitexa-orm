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

/** A ManyToMany whose target has no #[FromTable]: it builds no pivot (SchemaCollectorPivotKeysTest). */
#[FromTable(name: 'pivot_unresolved')]
final readonly class PivotUnresolvedModel
{
    /** @param list<object|int> $others */
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,

        #[ManyToMany(target: \stdClass::class, pivotTable: 'pivot_orphan_links', foreignKey: 'orphan_id', relatedKey: 'other_id', writePolicy: RelationWritePolicy::SyncPivotOnly)]
        public array|RelationState $others = [],
    ) {}
}
