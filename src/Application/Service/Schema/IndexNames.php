<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Schema;

use Semitexa\Orm\Adapter\SqlDialect;
use Semitexa\Orm\Domain\Model\IndexDefinition;
use Semitexa\Orm\Domain\Model\TableDefinition;

/** In MySQL the name of an index belongs to its table, in SQLite to the whole database: there a second CREATE INDEX of one name ends the sync. */
final class IndexNames
{
    /** One made before the table was part of the name keeps the name it has. */
    public static function ofPivot(SqlDialect $dialect, string $table, string $foreignKey, string $relatedKey): IndexDefinition
    {
        return new IndexDefinition(
            columns: [$foreignKey, $relatedKey],
            unique: true,
            name: 'uniq_' . ($dialect->namesIndexesPerTable() ? '' : $table . '_') . $foreignKey . '_' . $relatedKey,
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
                        . ' In this database the name of an index is one for all tables: give each its own.';
                }
            }
        }

        return $errors;
    }
}
