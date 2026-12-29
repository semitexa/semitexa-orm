<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Schema;

use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Domain\Enum\ForeignKeyAction;
use Semitexa\Orm\Domain\Model\ForeignKeyDefinition;
use Semitexa\Orm\Domain\Model\RelationDefinition;
use Semitexa\Orm\Domain\Model\TableDefinition;

/**
 * The foreign keys that the relations of the models give the schema, and what a relation asked of one and did not get.
 *
 * A column has one key, and each side of a relation declares it: Post::$author with ON DELETE CASCADE, Author::$posts
 * with none said, which is RESTRICT. The last one had its way, and nobody was told
 * (tk-orm-shared-column-ledger-misses-two-disagreements).
 *
 * @internal
 */
final class RelationKeys
{
    /** @var array<int, array{relation: RelationDefinition, table: string, name: string, by: string}> object id => a relation as declared */
    private array $declared = [];

    /** @param string $name the property, by which the table keeps one relation */
    public function declared(RelationDefinition $relation, string $table, string $name, string $by): void
    {
        $this->declared[spl_object_id($relation)] = ['relation' => $relation, 'table' => $table, 'name' => $name, 'by' => $by];
    }

    /**
     * @param array<string, TableDefinition> $tables
     * @param array<string> $warnings
     */
    public function addTo(array $tables, array &$warnings): void
    {
        $targets = $this->targetTables();
        $made = [];
        foreach ($tables as $name => $table) {
            foreach ($table->getRelations() as $relation) {
                foreach (self::keysOf($relation, $name, $tables, $targets) as $key) {
                    $tables[$key->table]->addForeignKey($key);
                    $made[self::place($key)] = ['key' => $key, 'relation' => $relation];
                }
            }
        }

        foreach ($this->declared as ['relation' => $relation, 'table' => $table, 'name' => $name, 'by' => $by]) {
            $keys = self::keysOf($relation, $table, $tables, $targets);
            // A pivot is made of the relation that the table keeps under a name, so one that only another names is not made.
            $missing = match (true) {
                $relation->pivotTable !== null && !isset($tables[$relation->pivotTable])
                    && ($tables[$table]->getRelations()[$name] ?? null)?->pivotTable !== $relation->pivotTable => "pivot table '{$relation->pivotTable}'",
                array_any($keys, static fn (ForeignKeyDefinition $key): bool => !isset($made[self::place($key)])) => 'foreign key',
                default => null,
            };
            if ($missing !== null) {
                $warnings[] = "Relation {$by} has no {$missing} in the schema: another model of table '{$table}' has a relation of the same name, and it is the one taken. Give one of the two another name.";
                continue;
            }
            foreach ($keys as $key) {
                $has = $made[self::place($key)];
                $warning = $this->difference($relation, $key, $by, $has['relation'], $has['key']);
                if ($warning !== null) {
                    $warnings[] = $warning;
                }
            }
        }
    }

    /** What the relation says of its key and the schema has otherwise. One that says nothing of an action has nothing to lose. */
    private function difference(RelationDefinition $relation, ForeignKeyDefinition $key, string $by, RelationDefinition $taken, ForeignKeyDefinition $has): ?string
    {
        $says = array_filter([
            'to' => "to '{$key->referencedTable}'",
            'delete' => $relation->onDelete === null ? null : "ON DELETE {$key->onDelete->value}",
            'update' => $relation->onUpdate === null ? null : "ON UPDATE {$key->onUpdate->value}",
        ]);
        $schema = ['to' => "to '{$has->referencedTable}'", 'delete' => "ON DELETE {$has->onDelete->value}", 'update' => "ON UPDATE {$has->onUpdate->value}"];
        $differs = array_diff_assoc($says, $schema);
        if ($differs === []) {
            return null;
        }
        $said = array_intersect_key([
            'to' => $schema['to'],
            'delete' => $schema['delete'] . ($taken->onDelete === null ? ' by default' : ''),
            'update' => $schema['update'] . ($taken->onUpdate === null ? ' by default' : ''),
        ], $differs);
        $last = $this->declared[spl_object_id($taken)]['by'] ?? 'another relation';

        return sprintf(
            "The foreign key '%s' of table '%s' is declared in two ways: %s in %s, %s in %s. The schema has it as %s does, the last one; declare it the same in both.",
            $key->column,
            $key->table,
            implode(', ', $differs),
            $by,
            implode(', ', $said),
            $last,
            $last,
        );
    }

    /** Neither part can hold a null byte. */
    private static function place(ForeignKeyDefinition $key): string
    {
        return $key->table . "\0" . $key->column;
    }

    /** @return array<string, string> model => its table */
    private function targetTables(): array
    {
        $tables = [];
        foreach ($this->declared as ['relation' => $relation]) {
            $class = $relation->target;
            if (isset($tables[$class]) || !class_exists($class)) {
                continue;
            }
            $attributes = (new \ReflectionClass($class))->getAttributes(FromTable::class);
            if ($attributes !== []) {
                $tables[$class] = $attributes[0]->newInstance()->name;
            }
        }

        return $tables;
    }

    /**
     * BelongsTo has its key on this table, HasMany and OneToOne on the related one, ManyToMany has two on the pivot.
     *
     * @param array<string, TableDefinition> $tables
     * @param array<string, string> $targets
     * @return list<ForeignKeyDefinition>
     */
    private static function keysOf(RelationDefinition $relation, string $table, array $tables, array $targets): array
    {
        $target = $targets[$relation->target] ?? null;
        if ($target === null || !isset($tables[$target], $tables[$table])) {
            return [];
        }
        if ($relation->type === 'many_to_many') {
            return $relation->pivotTable === null || $relation->relatedKey === null || !isset($tables[$relation->pivotTable]) ? [] : [
                self::key($relation, $tables[$relation->pivotTable], $relation->foreignKey, $tables[$table]),
                self::key($relation, $tables[$relation->pivotTable], $relation->relatedKey, $tables[$target]),
            ];
        }
        [$owner, $referenced] = $relation->type === 'belongs_to' ? [$tables[$table], $tables[$target]] : [$tables[$target], $tables[$table]];

        return [self::key($relation, $owner, $relation->foreignKey, $referenced)];
    }

    /** On the column as the table spells it: a relation may write it in another case. */
    private static function key(RelationDefinition $relation, TableDefinition $owner, string $column, TableDefinition $referenced): ForeignKeyDefinition
    {
        $on = array_change_key_case($owner->getColumns())[strtolower($column)] ?? null;
        $default = $relation->type !== 'many_to_many' && $on?->nullable === true ? ForeignKeyAction::SetNull : ForeignKeyAction::Restrict;

        return new ForeignKeyDefinition(
            table: $owner->name,
            column: $on->name ?? $column,
            referencedTable: $referenced->name,
            referencedColumn: $referenced->getPrimaryKey()->name ?? 'id',
            onDelete: $relation->onDelete ?? $default,
            onUpdate: $relation->onUpdate ?? $default,
        );
    }
}
