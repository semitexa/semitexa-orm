<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Sync;

use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Domain\Enum\DdlOperationType;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Domain\Model\ExecutionPlan;
use Semitexa\Orm\Domain\Model\IndexDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;

/**
 * What a plan does with the indexes of a diff, and in what order.
 *
 * An index that becomes another one under its own name is replaced: by one statement on MySQL, by a DROP and a CREATE
 * on SQLite. MySQL lets no index go that a foreign key rests on (1553), be it replaced in the same breath, until another
 * one serves the key. So what is only added goes first there: it may be the one that does. Before that goes only what
 * MySQL would take away itself with the addition ({@see SchemaDiff::markIndexMadeForAKey()}).
 */
final readonly class IndexPlan
{
    public function __construct(private bool $isSqlite) {}

    public function change(ExecutionPlan $plan, SchemaDiff $diff): void
    {
        $dropped = [];
        foreach ($diff->getDropIndexes() as $table => $names) {
            foreach ($names as $name) {
                $dropped[$this->key($table, $name)] = true;
            }
        }
        $replacing = [];
        $added = [];
        foreach ($diff->getAddIndexes() as $table => $entries) {
            foreach ($entries as ['index' => $index, 'name' => $name]) {
                $key = $this->key($table, $name);
                if (isset($dropped[$key])) {
                    $replacing[$key] = [$index, $name];
                } else {
                    $added[] = new DdlOperation(
                        sql: $this->adding($table, $index, $name),
                        type: DdlOperationType::AddIndex,
                        tableName: $table,
                        isDestructive: false,
                        description: "Add index '{$name}' on '{$table}'",
                    );
                }
            }
        }

        $first = [];
        $gone = [];
        foreach ($diff->getDropIndexes() as $table => $names) {
            foreach ($names as $name) {
                $by = $replacing[$this->key($table, $name)] ?? null;
                if ($by === null && $diff->isIndexMadeForAKey($table, $name)) {
                    $first[] = $this->dropping($table, $name);
                    continue;
                }
                // A unique key widened under its name loses nothing (SchemaDiff::markUniqueIndexWidened()).
                array_push($gone, ...($by === null ? [$this->dropping($table, $name)] : $this->replacing($table, $name, $by[0], $by[1], $diff->isUniqueIndexWidened($table, $name))));
            }
        }
        foreach ($this->isSqlite ? [...$first, ...$gone, ...$added] : [...$first, ...$added, ...$gone] as $operation) {
            $plan->addOperation($operation);
        }
    }

    public function adding(string $table, IndexDefinition $index, string $name): string
    {
        $type = $index->unique ? 'UNIQUE INDEX' : 'INDEX';
        $columns = implode(', ', SqlIdentifier::quoteAll($index->columns, $this->quote()));

        return $this->isSqlite
            ? "CREATE {$type} {$this->quoted($name)} ON {$this->quoted($table)} ({$columns})"
            : "ALTER TABLE {$this->quoted($table)} ADD {$type} {$this->quoted($name)} ({$columns})";
    }

    /** @return non-empty-list<DdlOperation> */
    private function replacing(string $table, string $name, IndexDefinition $index, string $newName, bool $widened): array
    {
        if ($this->isSqlite) {
            // Held back together: a CREATE whose DROP is left out finds the name taken.
            return [$this->dropping($table, $name, !$widened), new DdlOperation(
                sql: $this->adding($table, $index, $newName),
                type: DdlOperationType::AddIndex,
                tableName: $table,
                isDestructive: !$widened,
                description: "Recreate index '{$newName}' on '{$table}'",
            )];
        }
        $added = substr($this->adding($table, $index, $newName), strlen("ALTER TABLE {$this->quoted($table)} "));

        return [new DdlOperation(
            sql: "ALTER TABLE {$this->quoted($table)} DROP INDEX {$this->quoted($name)}, {$added}",
            type: DdlOperationType::DropIndex,
            tableName: $table,
            isDestructive: !$widened,
            description: "Recreate index '{$newName}' on '{$table}'",
        )];
    }

    private function dropping(string $table, string $name, bool $isDestructive = true): DdlOperation
    {
        return new DdlOperation(
            sql: $this->isSqlite ? "DROP INDEX {$this->quoted($name)}" : "ALTER TABLE {$this->quoted($table)} DROP INDEX {$this->quoted($name)}",
            type: DdlOperationType::DropIndex,
            tableName: $table,
            isDestructive: $isDestructive,
            description: "Drop index '{$name}' from '{$table}'",
        );
    }

    /** One name to both servers, whatever letters it is written in: `IDX_x` is not added while `idx_x` is there. */
    private function key(string $table, string $name): string
    {
        return $table . '.' . strtolower($name);
    }

    private function quoted(string $name): string
    {
        return SqlIdentifier::quote($name, $this->quote());
    }

    private function quote(): string
    {
        return $this->isSqlite ? '"' : '`';
    }
}
