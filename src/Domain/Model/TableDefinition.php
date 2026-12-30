<?php

declare(strict_types=1);

namespace Semitexa\Orm\Domain\Model;

use Semitexa\Orm\Domain\Enum\ForeignKeyAction;
use Semitexa\Orm\Exception\InvalidIndexDeclarationException;


class TableDefinition
{
    /** @var array<string, ColumnDefinition> */
    private array $columns = [];

    /** @var IndexDefinition[] */
    private array $indexes = [];

    /** @var array<int, string> The class that declared each #[Index], by its key in $indexes. */
    private array $indexDeclaredBy = [];

    /** @var array<string, RelationDefinition> property => relation */
    private array $relations = [];

    /** @var array<string, ForeignKeyDefinition> column => its key */
    private array $foreignKeys = [];

    private ?ColumnDefinition $primaryKey = null;

    public function __construct(
        public readonly string $name,
    ) {}

    public function addColumn(ColumnDefinition $column): void
    {
        $this->columns[$column->name] = $column;

        if ($column->isPrimaryKey) {
            $this->primaryKey = $column;
        }
    }

    /** @param string|null $declaredBy the class whose #[Index] this is, named by indexColumnErrors() */
    public function addIndex(IndexDefinition $index, ?string $declaredBy = null): void
    {
        // Dedupe by effective DDL name: an explicit #[Index] and a #[Filterable]
        // auto-index on the same columns would otherwise emit two CREATE INDEX
        // statements with the same generated name (fatal on SQLite table create).
        // In any case of letters: to the database IDX_x and idx_x are one name.
        $effectiveName = $this->effectiveIndexName($index);

        foreach ($this->indexes as $existing) {
            if (strtolower($this->effectiveIndexName($existing)) !== strtolower($effectiveName)) {
                continue;
            }

            // A true duplicate (same columns, in any letters, AND same uniqueness) is dropped.
            // A name collision between differently-defined indexes is NOT a
            // duplicate — silently discarding it would drop a uniqueness
            // constraint or a distinct index and emit an incorrect schema.
            // Fail loudly so the schema author resolves the naming conflict.
            if (array_map(strtolower(...), $existing->columns) === array_map(strtolower(...), $index->columns) && $existing->unique === $index->unique) {
                return;
            }

            throw new InvalidIndexDeclarationException(sprintf(
                'Index name collision on table "%s": "%s" is already defined with different '
                . 'columns or uniqueness. Rename one of the indexes to resolve the conflict.',
                $this->name,
                $effectiveName,
            ));
        }

        $this->indexes[] = $index;
        if ($declaredBy !== null) {
            $this->indexDeclaredBy[count($this->indexes) - 1] = $declaredBy;
        }
    }

    private function effectiveIndexName(IndexDefinition $index): string
    {
        return $index->name
            ?? ($index->unique ? 'uniq' : 'idx') . '_' . $this->name . '_' . implode('_', $index->columns);
    }

    /** A column has one key: each side of a relation adds it, and the last one stays. */
    public function addForeignKey(ForeignKeyDefinition $fk): void
    {
        $this->foreignKeys[$fk->column] = $fk;
    }

    public function addRelation(
        string $property,
        string $type,
        string $target,
        string $foreignKey,
        ?string $pivotTable = null,
        ?string $relatedKey = null,
        ?ForeignKeyAction $onDelete = null,
        ?ForeignKeyAction $onUpdate = null,
    ): void {
        $this->relations[$property] = new RelationDefinition($type, $target, $foreignKey, $onDelete, $onUpdate, $pivotTable, $relatedKey);
    }

    public function getColumn(string $name): ?ColumnDefinition
    {
        return $this->columns[$name] ?? null;
    }

    /** @return array<string, ColumnDefinition> */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /** @return IndexDefinition[] */
    public function getIndexes(): array
    {
        return $this->indexes;
    }

    /** @return array<string, RelationDefinition> property => relation */
    public function getRelations(): array
    {
        return $this->relations;
    }

    /** @return list<ForeignKeyDefinition> */
    public function getForeignKeys(): array
    {
        return array_values($this->foreignKeys);
    }

    public function getPrimaryKey(): ?ColumnDefinition
    {
        return $this->primaryKey;
    }

    /** @return string[] */
    public function validate(): array
    {
        $errors = [];

        if ($this->primaryKey === null) {
            $errors[] = "Table '{$this->name}' has no primary key defined.";
        }

        // No duplicate-column check: columns are keyed by name, so a second
        // one replaces the first and cannot be counted twice here.

        return $errors;
    }

    /**
     * One message per index column the table does not have. An error, not a
     * warning: MySQL refuses the CREATE INDEX at sync, and SQLite reads such a
     * name as a string literal and indexes a constant without a word.
     *
     * @return list<string>
     */
    public function indexColumnErrors(): array
    {
        $errors = [];
        // MySQL and SQLite both compare column names case-insensitively: an
        // index on 'TITLE' is an index on `title`, not a typo.
        $known = array_change_key_case($this->columns);
        foreach ($this->indexes as $key => $index) {
            foreach ($index->columns as $col) {
                if (!isset($known[strtolower($col)])) {
                    $errors[] = sprintf(
                        "Table '%s': #[Index(columns: ['%s'])] on %s names column '%s', which the table does not have. Its columns: %s.",
                        $this->name,
                        implode("', '", $index->columns),
                        $this->indexDeclaredBy[$key] ?? 'its resource',
                        $col,
                        implode(', ', array_keys($this->columns)),
                    );
                }
            }
        }

        return $errors;
    }
}
