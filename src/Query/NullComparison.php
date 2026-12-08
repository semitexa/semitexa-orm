<?php

declare(strict_types=1);

namespace Semitexa\Orm\Query;

/**
 * where() with a null value (tk-orm-where-null-value-matches-nothing): it
 * bound `column = NULL`, which SQL answers with unknown, so it matched no row,
 * and a delete by a null parent removed nothing, silently. It is refused,
 * naming whereNull()/whereNotNull(), rather than read as IS NULL: a null that
 * arrived by accident (a missing tenant id) would then widen the match, and a
 * delete with it, instead of failing. Shared by the UPDATE/DELETE builders
 * (WhereTrait) and ResourceModelQuery.
 */
final class NullComparison
{
    /** The value, unless it is null. */
    public static function refuse(string $column, mixed $value): mixed
    {
        if ($value === null) {
            throw new \InvalidArgumentException(sprintf(
                'where() on %s compares with null, which matches no row: use whereNull() or whereNotNull().',
                $column,
            ));
        }

        return $value;
    }
}
