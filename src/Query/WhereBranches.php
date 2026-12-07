<?php

declare(strict_types=1);

namespace Semitexa\Orm\Query;

/**
 * Whether a write's own WHERE matches every row only because a list was
 * empty (tk-orm-empty-not-in-bypasses-write-guard). AND binds tighter than OR,
 * so the conditions form OR-ed branches of AND-ed ones; the WHERE is always
 * true when one branch holds nothing but empty NOT IN lists. Shared by the
 * table builders (WhereTrait) and ResourceModelQuery::deletion().
 */
final class WhereBranches
{
    /**
     * @param iterable<array{0: string, 1: bool}> $conditions each condition's connector, and whether it is an empty NOT IN
     */
    public static function oneMatchesEveryRow(iterable $conditions): bool
    {
        $branchMatchesAll = false;
        $first = true;
        foreach ($conditions as [$connector, $everyRow]) {
            if ($first || $connector === 'OR') {
                if ($branchMatchesAll) {
                    return true;
                }
                $branchMatchesAll = true;
                $first = false;
            }
            $branchMatchesAll = $branchMatchesAll && $everyRow;
        }

        return $branchMatchesAll;
    }
}
