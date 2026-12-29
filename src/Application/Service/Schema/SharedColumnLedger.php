<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Schema;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Adapter\SqliteType;
use Semitexa\Orm\Domain\Model\ColumnDefinition;

/**
 * Whose word a column is taken by when several models share its table.
 *
 * The first one's, and the rest were passed over without a word: where two said different things,
 * the order the files were found in decided, and one machine planned a change of a table that
 * another, on the same versions, called up to date (tk-orm-two-models-of-one-table-disagree).
 *
 * @internal
 */
final class SharedColumnLedger
{
    /** @var array<string, array<string, array{says: array<string, string>, by: string}>> table => column => its first definition */
    private array $taken = [];

    /** @var array<string, array<string, array<string, true>>> table => column => the models that declare it */
    private array $declared = [];

    /**
     * Records the first definition of a column; adds a warning to $warnings when a later one says otherwise of what
     * a database has of the column, or of whether it is still used.
     *
     * @param array<string> $warnings
     */
    public function check(string $table, ColumnDefinition $column, string $by, array &$warnings): void
    {
        $this->declared[$table][$column->name][$by] = true;
        $says = self::said($column);
        $first = $this->taken[$table][$column->name] ??= ['says' => $says, 'by' => $by];
        $differs = array_diff_assoc($says, $first['says']);
        if ($differs !== []) {
            $warnings[] = sprintf(
                "Column '%s' of table '%s' is declared in two ways: %s in %s, %s in %s. The schema has it as %s does, the first by name; declare it the same in both.",
                $column->name,
                $table,
                implode(', ', array_intersect_key($first['says'], $differs)),
                $first['by'],
                implode(', ', $differs),
                $by,
                $first['by'],
            );
        }
    }

    public function isDeclaredBy(string $model, string $table, string $column): bool
    {
        return isset($this->declared[$table][$column][$model]);
    }

    /** @return array<string, string> each part of the definition in the words of SQL */
    private static function said(ColumnDefinition $column): array
    {
        $default = is_bool($column->default) ? (int) $column->default : $column->default;
        $type = $column->type->canonicalName();
        // Its text is another value in a BLOB of SQLite, and in a column of texts where PHP writes it with an exponent: 1.2e-7 and '1.2E-7'.
        $isNumber = (is_int($default) || is_float($default))
            && ($type === 'blob' || (str_contains((string) $default, 'E') && preg_match('/int|real|float|double|decimal/', $type) !== 1));
        // Which other strategy gives the key is nothing to the database, nor is 'auto' on a type it does not number.
        $isCounted = $column->pkStrategy === 'auto' && in_array($column->type, [MySqlType::Int, MySqlType::Bigint, SqliteType::Int, SqliteType::Bigint], true);

        return [
            'type' => $column->type->canonicalName($column->length, $column->precision, $column->scale),
            'null' => $column->nullable ? 'NULL' : 'NOT NULL',
            'default' => match (true) {
                $default === null => 'no default',
                is_scalar($default), $default instanceof \Stringable => $isNumber ? "default {$default}" : "default '{$default}'",
                default => 'a default of ' . get_debug_type($default),
            },
            'key' => $column->isPrimaryKey ? 'primary key (' . ($isCounted ? 'numbered by the database' : 'given by the application') . ')' : 'no primary key',
            'use' => $column->isDeprecated ? 'deprecated' : 'not deprecated',
        ];
    }
}
