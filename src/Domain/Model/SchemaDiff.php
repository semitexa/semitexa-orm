<?php

declare(strict_types=1);

namespace Semitexa\Orm\Domain\Model;

class SchemaDiff
{
    /** @var TableDefinition[] Tables to create */
    private array $createTables = [];

    /** @var DbTableState[] Tables to drop */
    private array $dropTables = [];

    /** @var array<string, ColumnDefinition[]> Table name → columns to add */
    private array $addColumns = [];

    /** @var array<string, array{column: ColumnDefinition, changes: string[]}[]> Table name → altered columns */
    private array $alterColumns = [];

    /** @var array<string, array{name: string, comment: string, dbState: DbColumnState}[]> Table name → columns to drop */
    private array $dropColumns = [];

    /** @var array<string, array{index: IndexDefinition, name: string}[]> Table name → indexes to add */
    private array $addIndexes = [];

    /** @var array<string, string[]> Table name → index names to drop */
    private array $dropIndexes = [];

    /** @var array<string, true> "table.index" of unique indexes recreated with a superset of their columns */
    private array $widenedUniqueIndexes = [];

    /** @var array<string, true> "table.index" */
    private array $indexesMadeForAKey = [];

    /** @var ForeignKeyDefinition[] FK constraints to add */
    private array $addForeignKeys = [];

    /** @var array{table: string, constraintName: string}[] FK constraints to drop */
    private array $dropForeignKeys = [];

    /** @var list<array{constraintName: string, by: ForeignKeyDefinition, changes: non-empty-list<string>, was: array{string, string}}> keys that become another one */
    private array $replacedForeignKeys = [];

    /** @var list<string> tables marked deprecated in the DB that are back in code */
    private array $restoreTables = [];

    public function addRestoreTable(string $tableName): void
    {
        $this->restoreTables[] = $tableName;
    }

    /** @return list<string> */
    public function getRestoreTables(): array
    {
        return $this->restoreTables;
    }

    public function addCreateTable(TableDefinition $table): void
    {
        $this->createTables[] = $table;
    }

    public function addDropTable(DbTableState $table): void
    {
        $this->dropTables[] = $table;
    }

    public function addAddColumn(string $tableName, ColumnDefinition $column): void
    {
        $this->addColumns[$tableName][] = $column;
    }

    /**
     * @param string[] $changes
     */
    public function addAlterColumn(string $tableName, ColumnDefinition $column, array $changes): void
    {
        $this->alterColumns[$tableName][] = ['column' => $column, 'changes' => $changes];
    }

    public function addDropColumn(string $tableName, string $columnName, string $comment, DbColumnState $dbState): void
    {
        $this->dropColumns[$tableName][] = ['name' => $columnName, 'comment' => $comment, 'dbState' => $dbState];
    }

    public function addAddIndex(string $tableName, IndexDefinition $index, string $name): void
    {
        $this->addIndexes[$tableName][] = ['index' => $index, 'name' => $name];
    }

    public function addDropIndex(string $tableName, string $indexName): void
    {
        $this->dropIndexes[$tableName][] = $indexName;
    }

    /**
     * The unique index $indexName is recreated under its name with every column
     * it had and more: no row can violate the wider key that kept the narrower
     * one, and an index holds no data, so the drop and re-add lose nothing and
     * cannot fail. Sync plans it as a safe operation.
     */
    public function markUniqueIndexWidened(string $tableName, string $indexName): void
    {
        $this->widenedUniqueIndexes[$tableName . '.' . $indexName] = true;
    }

    public function isUniqueIndexWidened(string $tableName, string $indexName): bool
    {
        return isset($this->widenedUniqueIndexes[$tableName . '.' . $indexName]);
    }

    /**
     * MySQL may have made this index by itself, for a key that goes in the same sync or went before: the catalogue does
     * not say. Such a one it takes away by itself again when an index that begins with its columns is added, also with
     * the key long gone; a DROP after that finds nothing (1091). So it is dropped before any is added.
     */
    public function markIndexMadeForAKey(string $tableName, string $indexName): void
    {
        $this->indexesMadeForAKey[$tableName . '.' . $indexName] = true;
    }

    public function isIndexMadeForAKey(string $tableName, string $indexName): bool
    {
        return isset($this->indexesMadeForAKey[$tableName . '.' . $indexName]);
    }

    public function addForeignKey(ForeignKeyDefinition $fk): void
    {
        $this->addForeignKeys[] = $fk;
    }

    public function addDropForeignKey(string $table, string $constraintName): void
    {
        $this->dropForeignKeys[] = ['table' => $table, 'constraintName' => $constraintName];
    }

    /**
     * A key that is there and is to be another one: $by takes the place of the one named $constraintName.
     *
     * @param non-empty-list<string> $changes in what they differ, "ON DELETE: RESTRICT → CASCADE"
     * @param array{string, string} $was the table and the column that the key points at now
     */
    public function addReplacedForeignKey(string $constraintName, ForeignKeyDefinition $by, array $changes, array $was): void
    {
        $this->replacedForeignKeys[] = ['constraintName' => $constraintName, 'by' => $by, 'changes' => $changes, 'was' => $was];
    }

    /** @return TableDefinition[] */
    public function getCreateTables(): array
    {
        return $this->createTables;
    }

    /** @return DbTableState[] */
    public function getDropTables(): array
    {
        return $this->dropTables;
    }

    /** @return array<string, ColumnDefinition[]> */
    public function getAddColumns(): array
    {
        return $this->addColumns;
    }

    /** @return array<string, array{column: ColumnDefinition, changes: string[]}[]> */
    public function getAlterColumns(): array
    {
        return $this->alterColumns;
    }

    /** @return array<string, array{name: string, comment: string, dbState: DbColumnState}[]> */
    public function getDropColumns(): array
    {
        return $this->dropColumns;
    }

    /** @return array<string, array{index: IndexDefinition, name: string}[]> */
    public function getAddIndexes(): array
    {
        return $this->addIndexes;
    }

    /** @return array<string, string[]> */
    public function getDropIndexes(): array
    {
        return $this->dropIndexes;
    }

    /** @return ForeignKeyDefinition[] */
    public function getAddForeignKeys(): array
    {
        return $this->addForeignKeys;
    }

    /** @return array{table: string, constraintName: string}[] */
    public function getDropForeignKeys(): array
    {
        return $this->dropForeignKeys;
    }

    /** @return list<array{constraintName: string, by: ForeignKeyDefinition, changes: non-empty-list<string>, was: array{string, string}}> */
    public function getReplacedForeignKeys(): array
    {
        return $this->replacedForeignKeys;
    }

    public function isEmpty(): bool
    {
        return $this->createTables === []
            && $this->restoreTables === []
            && $this->dropTables === []
            && $this->addColumns === []
            && $this->alterColumns === []
            && $this->dropColumns === []
            && $this->addIndexes === []
            && $this->dropIndexes === []
            && $this->addForeignKeys === []
            && $this->dropForeignKeys === []
            && $this->replacedForeignKeys === [];
    }
}
