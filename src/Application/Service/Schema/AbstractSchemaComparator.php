<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Schema;

use Semitexa\Orm\Domain\Contract\SchemaComparatorInterface;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Orm\Domain\Model\DbColumnState;
use Semitexa\Orm\Domain\Model\DbIndexState;
use Semitexa\Orm\Domain\Model\DbTableState;
use Semitexa\Orm\Domain\Model\ForeignKeyDefinition;
use Semitexa\Orm\Domain\Model\IndexDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;
use Semitexa\Orm\Domain\Model\TableDefinition;

/**
 * The part of schema comparison that does not care which database it is talking to.
 *
 * Reading a live schema is entirely dialect-specific — MySQL asks
 * INFORMATION_SCHEMA, SQLite asks PRAGMA, and their type and default
 * normalisation share nothing. But once both sides are expressed as
 * {@see TableDefinition} and {@see DbTableState}, deciding what changed is the
 * same reasoning: which columns are new, which are gone, which indexes differ,
 * and what an unnamed index would have been called.
 *
 * That shared half was a verbatim copy in {@see SchemaComparator} and
 * {@see SqliteSchemaComparator} — 65 statements, three methods, byte-identical.
 * ep-duplication-sweep moved it here. Everything genuinely per-dialect stayed
 * where it was; only ONE hook is abstract, because only one of these three
 * methods needs to ask a dialect anything.
 */
abstract class AbstractSchemaComparator implements SchemaComparatorInterface
{
    /**
     * Indexes a foreign key of the live schema depends on, keyed "table.index".
     *
     * This list and the next are declared here, not on the subclasses, because
     * {@see compareIndexes()} reads them — and a `private` copy on each subclass
     * would be invisible from this class. PHP does not complain about that:
     * `isset()` on a parent's view of a child's private property is simply
     * FALSE, so the guards below would quietly stop protecting anything and the
     * first migration to drop an FK-backing index would fail with MySQL error
     * 1553. Each subclass fills them during compare().
     *
     * @var array<string, bool>
     */
    protected array $fkIndexNames = [];

    /**
     * "table.index" of those a key rests on when this sync is done: they stay. One under a key that goes is not here, and
     * one under a key to come is. Until the sync is done the others may still be in use, so nothing that may run without
     * --allow-destructive goes by this list.
     *
     * @var array<string, bool>
     */
    protected array $indexesThatStay = [];

    /**
     * "table.column" of every column a foreign key in the database points at.
     * A unique index holding one may be the parent key of a constraint this
     * ORM did not declare (it only references primary keys): SQLite wants a
     * parent key of exactly the referenced columns and MySQL an index led by
     * them, so widening that index is not planned as safe (CodeRabbit, orm#153).
     * Each comparator fills it from every foreign-key row it reads, before
     * those rows are folded into one per constraint, through
     * {@see noteReferenced()}. Lowercase: SQLite matches identifiers without
     * case (REFERENCES NODES(TITLE_KEY) names nodes.title_key), MySQL column
     * names too, and a match too many only keeps a widening destructive.
     *
     * @var array<string, true>
     */
    protected array $referencedColumns = [];

    protected function noteReferenced(string $table, string $column): void
    {
        $this->referencedColumns[strtolower($table . '.' . $column)] = true;
    }

    protected function compareTable(TableDefinition $code, DbTableState $db, SchemaDiff $diff): void
    {
        $tableName = $code->name;
        $dbColumns = $db->getColumnMap();
        $codeColumns = $code->getColumns();

        // Columns in code but not in DB → ADD COLUMN
        foreach ($codeColumns as $colName => $colDef) {
            if (!isset($dbColumns[$colName])) {
                $diff->addAddColumn($tableName, $colDef);
                continue;
            }

            // Column exists — compare definition
            $dbCol = $dbColumns[$colName];
            $changes = $this->compareColumn($colDef, $dbCol);
            if ($changes !== []) {
                $diff->addAlterColumn($tableName, $colDef, $changes);
            }
        }

        // Columns in DB but not in code → DROP COLUMN
        foreach ($dbColumns as $colName => $dbCol) {
            if (!isset($codeColumns[$colName])) {
                $diff->addDropColumn($tableName, $colName, $dbCol->comment, $dbCol);
            }
        }

        // Compare indexes
        $this->compareIndexes($tableName, $code->getIndexes(), $db->getIndexes(), $diff);
    }
    /**
     * @param IndexDefinition[] $codeIndexes
     * @param DbIndexState[] $dbIndexes
     */
    protected function compareIndexes(string $tableName, array $codeIndexes, array $dbIndexes, SchemaDiff $diff): void
    {
        // A database knows an index, and a column, by its name in any case: UNIQ_node is there for uniq_node.
        $structure = static fn (IndexDefinition|DbIndexState $idx): string => strtolower(implode("\0", $idx->columns)) . '|' . ($idx->unique ? '1' : '0'); // no name holds a null byte, and any may hold a comma
        $dbIndexMap = [];
        foreach ($dbIndexes as $idx) {
            $dbIndexMap[strtolower($idx->name)] = $idx;
        }

        $codeIndexMap = [];
        foreach ($codeIndexes as $idx) {
            $codeIndexMap[strtolower($idx->nameIn($tableName))] = $idx;
        }

        // Build structural lookup: columns and uniqueness → db indexes, for matching by structure.
        // Not a db index a code index of its own name claims: that one is compared by name, and taking it here dropped it twice.
        $dbByStructure = [];
        foreach (array_diff_key($dbIndexMap, $codeIndexMap) as $dbIdx) {
            if (!$dbIdx->partial) {
                $dbByStructure[$structure($dbIdx)][] = $dbIdx;
            }
        }

        $matchedDbNames = [];

        // Indexes in code — match by name first, then by structure
        foreach ($codeIndexMap as $name => $idx) {
            $dbIdx = $dbIndexMap[$name] ?? null;
            // Each stands for one declared index: taken for two, it was dropped twice.
            $alike = $dbIdx === null && isset($dbByStructure[$structure($idx)]) ? array_shift($dbByStructure[$structure($idx)]) : null;

            if ($dbIdx !== null) {
                // The name is there — compare structure
                $matchedDbNames[$name] = true;
                if ($structure($idx) !== $structure($dbIdx) || $dbIdx->partial) {
                    $diff->addDropIndex($tableName, $dbIdx->name);
                    $diff->addAddIndex($tableName, $idx, $dbIdx->name); // in the letters it has: one step for the plan
                    // Not when a foreign key of this table rests on the index: MySQL wants
                    // one led by the key's columns, and refuses the drop (1553) otherwise.
                    [$declared, $kept] = [array_map(strtolower(...), $idx->columns), array_map(strtolower(...), $dbIdx->columns)];
                    if (
                        $idx->unique && $dbIdx->unique
                        && !$dbIdx->partial // that one let some rows repeat, and the wider key may refuse them
                        && array_diff($kept, $declared) === []
                        && array_diff($declared, $kept) !== [] // gains a column: a reorder alone is not this
                        && !$this->anyReferenced($tableName, $dbIdx->columns)
                        && !isset($this->fkIndexNames[$tableName . '.' . $dbIdx->name])
                    ) {
                        $diff->markUniqueIndexWidened($tableName, $dbIdx->name);
                    }
                }
            } elseif ($alike !== null) {
                // Same structure exists under a different name — rename (drop old + add new).
                $matchedDbNames[strtolower($alike->name)] = true;
                if (!$idx->namedByUs) {
                    // One that a foreign key rests on stays: MySQL refuses to drop it (1553), and takes the one it made
                    // for the key away by itself when the declared one is there.
                    if (!$this->refusesToDropTheIndexOfAKey() || $this->mayGo($tableName, $alike)) {
                        $this->drop($diff, $tableName, $alike);
                    }
                    $diff->addAddIndex($tableName, $idx, $idx->nameIn($tableName));
                }
            } else {
                // No match at all — new index
                $diff->addAddIndex($tableName, $idx, $idx->nameIn($tableName));
            }
        }

        // Indexes in DB that were not matched by any code index → DROP
        // But never drop indexes required by FK constraints (MySQL error 1553)
        foreach ($dbIndexMap as $name => $dbIdx) {
            if (!isset($matchedDbNames[$name]) && $this->mayGo($tableName, $dbIdx)) {
                $this->drop($diff, $tableName, $dbIdx);
            }
        }
    }

    private function mayGo(string $tableName, DbIndexState $index): bool
    {
        return !isset($this->indexesThatStay[$tableName . '.' . $index->name]);
    }

    private function drop(SchemaDiff $diff, string $tableName, DbIndexState $index): void
    {
        $diff->addDropIndex($tableName, $index->name);
        // MySQL makes no unique one for a key. One that another table points at may need the added one to be there first.
        if ($this->refusesToDropTheIndexOfAKey() && !$index->unique && !$this->anyReferenced($tableName, $index->columns)) {
            $diff->markIndexMadeForAKey($tableName, $index->name);
        }
    }

    protected function refusesToDropTheIndexOfAKey(): bool
    {
        return true;
    }

    /**
     * @param string[] $columns
     */
    protected function generateIndexName(string $tableName, array $columns, bool $unique): string
    {
        return (new IndexDefinition($columns, $unique))->nameIn($tableName);
    }

    /**
     * In the code but not in the database → ADD, the other way round → DROP, another definition → REPLACE.
     *
     * A key is known by its table and column. Two can come out with one name ({@see ForeignKeyDefinition::namedApart()}),
     * and by the name alone the second took the place of the first, which was never made and never mentioned. In MySQL a
     * database has a name once, whatever its case: the key that is there keeps it, the other gets one apart.
     *
     * @param array<string, TableDefinition> $codeSchema
     * @param iterable<array{name: string, table: string, column: string, referencedTable: string, referencedColumn: string, onDelete: string, onUpdate: string}> $dbKeys
     * @param string[] $ignoreTables
     * @param array<string, true> $newTables tables that are made with their keys
     */
    protected function compareForeignKeys(array $codeSchema, iterable $dbKeys, SchemaDiff $diff, array $ignoreTables, array $newTables = []): void
    {
        // Neither part can hold a null byte; a column is the same one in any case, and so is a key's name.
        $place = static fn (string $table, string $column): string => $table . "\0" . strtolower($column);

        $names = [];
        $there = [];
        foreach ($dbKeys as $db) {
            $name = strtolower($db['name']);
            $names[$name] = true;
            $there[$place($db['table'], $db['column'])][$name] = $db;
        }

        $codeKeys = [];
        foreach ($codeSchema as $table) {
            foreach ($table->getForeignKeys() as $key) {
                $codeKeys[$place($key->table, $key->column)] = $key;
            }
        }

        foreach ($codeKeys as $at => $key) {
            // Of two that are its own, the one that is as the code says already: replaced as well, the other made two of it.
            $own = array_filter($there[$at] ?? [], static fn (array $db): bool => $key->canBeNamed($db['name']));
            $found = array_find_key($own, static fn (array $db): bool => self::changesOf($db, $key) === []) ?? array_key_first($own);
            if ($found !== null) {
                $db = $there[$at][$found];
                unset($there[$at][$found]);
                $changes = self::changesOf($db, $key);
                if ($changes !== []) {
                    // Under a name no key has, not its own of now either: MySQL frees that one only when the statement has ended.
                    $diff->addReplacedForeignKey($db['name'], self::namedUnlike($names, $key), $changes, [$db['referencedTable'], $db['referencedColumn']]);
                }
            } elseif (!isset($newTables[$key->table])) {
                $diff->addForeignKey(self::namedUnlike($names, $key));
            }
        }

        foreach ($there as $keys) {
            foreach ($keys as $db) {
                if (!in_array($db['table'], $ignoreTables, true)) {
                    $diff->addDropForeignKey($db['table'], $db['name']);
                }
            }
        }
    }

    /**
     * @param array{referencedTable: string, referencedColumn: string, onDelete: string, onUpdate: string, ...} $db
     * @return list<string> in what the key of the database is not as the code says
     */
    private static function changesOf(array $db, ForeignKeyDefinition $key): array
    {
        $changes = [];
        foreach ([
            'to' => [$db['referencedTable'] . '.' . $db['referencedColumn'], $key->referencedTable . '.' . $key->referencedColumn],
            'ON DELETE' => [strtoupper($db['onDelete']), $key->onDelete->value],
            'ON UPDATE' => [strtoupper($db['onUpdate']), $key->onUpdate->value],
        ] as $what => [$is, $toBe]) {
            if ($is !== $toBe) {
                $changes[] = "{$what}: {$is} → {$toBe}";
            }
        }

        return $changes;
    }

    /**
     * Under a name that is free and that MySQL has room for: a table renamed to a longer name keeps its keys, and their names.
     *
     * @param array<string, true> $names those taken, in lower case; the one given is added
     */
    private static function namedUnlike(array &$names, ForeignKeyDefinition $key): ForeignKeyDefinition
    {
        $new = $key;
        for ($mark = 1; isset($names[strtolower($new->constraintName())]) || mb_strlen($new->constraintName()) > 64; $mark++) {
            $new = $key->namedApart($mark);
        }
        $names[strtolower($new->constraintName())] = true;

        return $new;
    }

    /**
     * Compare one column definition against its live state.
     *
     * The single dialect-dependent step in the shared comparison: what counts as
     * "the same column" differs per engine — MySQL reports `int` where the code
     * says `integer`, SQLite reports affinities rather than declared types, and
     * each has its own idea of how a default is spelled.
     *
     * @return list<string> The change descriptions, empty when the column matches.
     */
    abstract protected function compareColumn(ColumnDefinition $code, DbColumnState $db): array;

    /**
     * One cell of a catalog row (INFORMATION_SCHEMA, PRAGMA) as the text it is.
     * A driver hands names, types and rules back as strings, numbers as strings
     * or ints; anything else is not a schema this comparator can read, and it
     * says so rather than comparing a cast of it.
     *
     * @param array<string, mixed> $row
     */
    protected static function text(array $row, string $column): string
    {
        return self::textOrNull($row, $column) ?? throw new \UnexpectedValueException(sprintf('The schema catalog returned no %s.', $column));
    }

    /**
     * @param array<string, mixed> $row
     */
    protected static function textOrNull(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        return match (true) {
            $value === null => null,
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            default => throw new \UnexpectedValueException(sprintf('The schema catalog returned %s for %s, not text.', get_debug_type($value), $column)),
        };
    }

    /** @param array<string> $columns */
    protected function anyReferenced(string $tableName, array $columns): bool
    {
        foreach ($columns as $column) {
            if (isset($this->referencedColumns[strtolower($tableName . '.' . $column)])) {
                return true;
            }
        }

        return false;
    }
}
