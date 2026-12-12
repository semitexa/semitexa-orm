<?php

declare(strict_types=1);

namespace Semitexa\Orm\Query;

use Semitexa\Orm\Metadata\ColumnRef;
use Semitexa\Orm\Metadata\ResourceModelMetadata;

/**
 * An order that ties leaves the order of the tied rows to the database, and
 * MySQL changes it with the OFFSET: on 500 rows ordered by a three-value
 * column, 25 pages of 20 showed 141 rows twice and 141 never. paginate()
 * therefore appends the primary key, ascending, as the last term unless it is
 * already one. A query with no order, or a model with no primary key, is left
 * alone. The extra term can make a sort an index covered need a filesort; an
 * index on (order columns, primary key) covers it.
 *
 * @internal
 */
final class OrderTieBreak
{
    /**
     * @param list<array{column: ColumnRef, direction: Direction, places?: list<array<string, mixed>>}> $orderBys
     * @return list<array{column: ColumnRef, direction: Direction, places?: list<array<string, mixed>>}>
     */
    public static function withPrimaryKey(array $orderBys, ResourceModelMetadata $metadata): array
    {
        $primaryKey = $metadata->primaryKeyProperty;
        if ($orderBys === [] || $primaryKey === null) {
            return $orderBys;
        }
        foreach ($orderBys as $orderBy) {
            if ($orderBy['column']->propertyName === $primaryKey && !isset($orderBy['places'])) {
                return $orderBys;
            }
        }
        $orderBys[] = ['column' => ColumnRef::for($metadata->className, $primaryKey), 'direction' => Direction::Asc];

        return $orderBys;
    }
}
