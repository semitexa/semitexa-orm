<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Schema;

use Semitexa\Orm\Adapter\SqlDialect;
use Semitexa\Orm\Domain\Model\IndexDefinition;
use Semitexa\Orm\Domain\Model\TableDefinition;

/** In MySQL the name of an index belongs to its table, in SQLite to the whole database: there a second CREATE INDEX of one name ends the sync. */
final class IndexNames
{
    /**
     * One made before the table was part of the name keeps the name it has. The last part is there because the rest can be
     * the name of another index: team_lead (user_id, …) and team (lead_user_id, …) read alike, and nobody can rename a pivot's.
     */
    public static function ofPivot(SqlDialect $dialect, string $table, string $foreignKey, string $relatedKey): IndexDefinition
    {
        return new IndexDefinition(
            columns: [$foreignKey, $relatedKey],
            unique: true,
            name: $dialect->namesIndexesPerTable()
                ? "uniq_{$foreignKey}_{$relatedKey}"
                : "uniq_{$table}_{$foreignKey}_{$relatedKey}_" . substr(hash('sha256', "{$table} {$foreignKey} {$relatedKey}"), 0, 8),
            namedByUs: true,
        );
    }

    /**
     * @param array<string, TableDefinition> $tables
     * @return list<string> what is wrong, in words for who declared them
     */
    public static function usedTwice(SqlDialect $dialect, array $tables): array
    {
        $errors = [];
        $first = [];
        foreach ($dialect->namesIndexesPerTable() ? [] : $tables as $table) {
            foreach ($table->getIndexes() as $index) {
                $name = $index->nameIn($table->name);
                $there = $first[strtolower($name)] ??= $table->name;
                if ($there !== $table->name) {
                    $errors[] = "Tables '{$there}' and '{$table->name}' each declare an index named '{$name}'."
                        . ' In this database the name of an index is one for all tables, so one of the two has to have another.';
                }
            }
        }

        return $errors;
    }
}
