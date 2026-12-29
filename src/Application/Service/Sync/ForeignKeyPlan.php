<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Sync;

use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Domain\Enum\DdlOperationType;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Domain\Model\ExecutionPlan;
use Semitexa\Orm\Domain\Model\ForeignKeyDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;

/**
 * What a plan does with the foreign keys of tables that are there. In MySQL one that becomes another (its ON DELETE
 * changed, or its column may be empty now) is replaced by one statement, with the change of its own column if there is
 * one: all of it is done or none, so the old key is there until the new one is, and stays when the rows refuse the new
 * one. No data goes with it, so it needs no --allow-destructive. As a drop that needs it and an addition that does not,
 * it stopped the sync half-way: the name was still taken.
 *
 * Where a column that a key points at changes its type, in another table and so in another statement, the old key has to
 * be gone before that and the new one can come only after it. Whatever fails between the two leaves the table without
 * either, so both wait for --allow-destructive.
 *
 * SQLite changes no key of a table that is there: one that goes is named, and one that comes makes the plan a refused one.
 */
final readonly class ForeignKeyPlan
{
    public function __construct(private SchemaDiff $diff, private bool $isSqlite) {}

    /** What a key uses can be neither changed nor dropped. */
    public function beforeColumns(ExecutionPlan $plan): void
    {
        foreach ($this->diff->getDropForeignKeys() as ['table' => $table, 'constraintName' => $name]) {
            $this->drop($plan, $table, $name);
        }
        foreach ($this->diff->getReplacedForeignKeys() as ['constraintName' => $old, 'by' => $new, 'changes' => $changes, 'was' => $was]) {
            if ($this->isSqlite || $this->waits($new, $was)) {
                $this->drop($plan, $new->table, $old);
            } elseif (!$this->isAltered($new->table, $new->column)) {
                $plan->addOperation(new DdlOperation(
                    sql: 'ALTER TABLE ' . SqlIdentifier::quote($new->table) . ' ' . self::replaced($old, $new),
                    type: DdlOperationType::AddForeignKey,
                    tableName: $new->table,
                    isDestructive: false,
                    description: 'Replace ' . self::described($old, $new, $changes),
                ));
            }
        }
    }

    /**
     * What the statement that changes this column does with its key as well.
     *
     * @return array{string, string} the end of the statement and that of its description, both empty where there is nothing
     */
    public function withColumn(string $table, string $column): array
    {
        foreach ($this->isSqlite ? [] : $this->diff->getReplacedForeignKeys() as ['constraintName' => $old, 'by' => $new, 'changes' => $changes, 'was' => $was]) {
            if ($new->table === $table && strcasecmp($new->column, $column) === 0 && !$this->waits($new, $was)) {
                return [', ' . self::replaced($old, $new), '; replace ' . self::described($old, $new, $changes)];
            }
        }

        return ['', ''];
    }

    /** @param array<ForeignKeyDefinition> $made those that came with their new columns */
    public function afterColumns(ExecutionPlan $plan, array $made): void
    {
        foreach ($this->diff->getReplacedForeignKeys() as ['constraintName' => $old, 'by' => $new, 'was' => $was]) {
            if ($this->isSqlite) {
                $this->add($plan, $new->named($old));
            } elseif ($this->waits($new, $was)) {
                $this->add($plan, $new, isDestructive: true);
            }
        }
        foreach ($this->diff->getAddForeignKeys() as $key) {
            if (!in_array($key, $made, true)) {
                $this->add($plan, $key);
            }
        }
    }

    private function drop(ExecutionPlan $plan, string $table, string $name): void
    {
        if ($this->isSqlite) {
            $plan->leave("foreign key '{$name}' of '{$table}', still in force");

            return;
        }
        $plan->addOperation(new DdlOperation(
            sql: 'ALTER TABLE ' . SqlIdentifier::quote($table) . ' DROP FOREIGN KEY ' . SqlIdentifier::quote($name),
            type: DdlOperationType::DropForeignKey,
            tableName: $table,
            isDestructive: true,
            description: "Drop FK constraint '{$name}' from '{$table}'",
        ));
    }

    private function add(ExecutionPlan $plan, ForeignKeyDefinition $key, bool $isDestructive = false): void
    {
        $plan->addOperation(new DdlOperation(
            sql: $this->isSqlite
                ? "-- SQLITE_ADD_FK:{$key->table}:{$key->column}:{$key->referencedTable}:{$key->referencedColumn}"
                : 'ALTER TABLE ' . SqlIdentifier::quote($key->table) . ' ' . self::added($key),
            type: DdlOperationType::AddForeignKey,
            tableName: $key->table,
            isDestructive: $isDestructive,
            description: "Add FK constraint '{$key->constraintName()}' on '{$key->table}'.{$key->column} → '{$key->referencedTable}'.{$key->referencedColumn}",
        ));
    }

    private static function replaced(string $old, ForeignKeyDefinition $new): string
    {
        return 'DROP FOREIGN KEY ' . SqlIdentifier::quote($old) . ', ' . self::added($new);
    }

    /** @param list<string> $changes */
    private static function described(string $old, ForeignKeyDefinition $new, array $changes): string
    {
        return "FK constraint '{$old}' on '{$new->table}'.{$new->column} with '{$new->constraintName()}': " . implode(', ', $changes);
    }

    private static function added(ForeignKeyDefinition $key): string
    {
        return sprintf(
            'ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s(%s) ON DELETE %s ON UPDATE %s',
            SqlIdentifier::quote($key->constraintName()),
            SqlIdentifier::quote($key->column),
            SqlIdentifier::quote($key->referencedTable),
            SqlIdentifier::quote($key->referencedColumn),
            $key->onDelete->value,
            $key->onUpdate->value,
        );
    }

    /**
     * Whether a column that the key points at, or has pointed at, changes its type.
     *
     * @param array{string, string} $was the table and the column it points at now
     */
    private function waits(ForeignKeyDefinition $new, array $was): bool
    {
        return $this->isAltered($new->referencedTable, $new->referencedColumn, 'type:') || $this->isAltered($was[0], $was[1], 'type:');
    }

    /** @param string $what how the change of the column begins, '' for any */
    private function isAltered(string $table, string $column, string $what = ''): bool
    {
        foreach ($this->diff->getAlterColumns() as $of => $columns) {
            foreach (strcasecmp($of, $table) === 0 ? $columns : [] as ['column' => $altered, 'changes' => $changes]) {
                if (strcasecmp($altered->name, $column) === 0 && array_any($changes, static fn (string $change): bool => str_starts_with($change, $what))) {
                    return true;
                }
            }
        }

        return false;
    }
}
