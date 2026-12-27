<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Sync;

use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Domain\Enum\DdlOperationType;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Orm\Domain\Model\DbColumnState;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Domain\Model\ExecutionPlan;
use Semitexa\Orm\Domain\Model\ForeignKeyDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;

/**
 * What a plan does with a column that a SQLite table already has, and with the foreign key of one it gets. SQLite changes
 * one thing about a column in place, since 3.53: whether it may be empty. Anything else needs the table recreated, which sync does not do: that is planned as
 * a statement SQLite cannot run. When it comes to running it, {@see SyncEngine::execute()} refuses the whole plan.
 */
final readonly class SqliteColumnPlan
{
    private const CHANGES_NOT_NULL_SINCE = '3.53.0';

    public function __construct(private DatabaseAdapterInterface $adapter) {}

    /**
     * The foreign keys that new columns bring with them. SQLite gives none to a column that is there, and one to a column
     * it adds only when every row may begin without a value in it.
     *
     * @return array<string, ForeignKeyDefinition> by "<table>.<column>"
     */
    public static function keysOfNewColumns(SchemaDiff $diff): array
    {
        $keys = [];
        foreach ($diff->getAddForeignKeys() as $key) {
            foreach ($diff->getAddColumns()[$key->table] ?? [] as $column) {
                if ($column->name === $key->column && $column->nullable && $column->default === null) {
                    $keys["{$key->table}.{$key->column}"] = $key;
                }
            }
        }

        return $keys;
    }

    /** What a foreign key says after its column: in SQLite it belongs to the definition of the table or of the column. */
    public function references(ForeignKeyDefinition $key): string
    {
        $q = DialectResolver::for($this->adapter)->identifierQuote();

        return ' REFERENCES ' . SqlIdentifier::quote($key->referencedTable, $q) . '(' . SqlIdentifier::quote($key->referencedColumn, $q) . ')'
            . " ON DELETE {$key->onDelete->value} ON UPDATE {$key->onUpdate->value}";
    }

    /** @param string[] $changes what the comparator found, "nullable: …", "type: …", "default: …" */
    public function alter(string $tableName, ColumnDefinition $column, array $changes): string
    {
        $others = array_filter($changes, static fn (string $change): bool => !str_starts_with($change, 'nullable:'));

        return $others === [] && !$column->isPrimaryKey
            ? $this->notNull($tableName, $column->name, $column->nullable ? 'DROP' : 'SET')
            : self::needsRecreation($tableName, $column->name);
    }

    /**
     * The code no longer has $column. SQLite keeps no comments, so nothing there can be marked for a later drop: the
     * column stays, with its data. But a row stored by that code has no value for it. A column that demands one may
     * be empty from now on, or the sync would pass and every insert after it fail; back in the code, it demands one
     * again. A column of the primary key cannot be left at all.
     */
    public function leave(ExecutionPlan $plan, string $tableName, DbColumnState $column): void
    {
        // SQLite tells of a default as it was written, (NULL) too.
        $hasDefault = !in_array(strtoupper(trim((string) $column->defaultValue, " \t\n\r()")), ['', 'NULL'], true);
        [$sql, $does] = match (true) {
            $column->isPrimaryKey => [self::needsRecreation($tableName, $column->name), "Take column '{$column->name}' out of the primary key of '{$tableName}'"],
            !$column->nullable && !$hasDefault => [$this->notNull($tableName, $column->name, 'DROP'), "Let column '{$column->name}' in '{$tableName}' be empty"],
            default => ['', ''],
        };
        if ($sql !== '') {
            $plan->addOperation(new DdlOperation(
                sql: $sql,
                type: DdlOperationType::AlterColumn,
                tableName: $tableName,
                isDestructive: false,
                description: "{$does}: the code has no such column any more",
            ));
        }
        $plan->leave("column '{$column->name}' of '{$tableName}', with its data");
    }

    /** @param 'DROP'|'SET' $verb */
    private function notNull(string $tableName, string $columnName, string $verb): string
    {
        if (version_compare($this->adapter->getServerVersion(), self::CHANGES_NOT_NULL_SINCE, '<')) {
            return self::needsRecreation($tableName, $columnName);
        }
        $q = DialectResolver::for($this->adapter)->identifierQuote();

        return 'ALTER TABLE ' . SqlIdentifier::quote($tableName, $q) . ' ALTER COLUMN ' . SqlIdentifier::quote($columnName, $q) . " {$verb} NOT NULL";
    }

    private static function needsRecreation(string $tableName, string $columnName): string
    {
        return "-- SQLITE_ALTER_COLUMN:{$tableName}:{$columnName}";
    }
}
