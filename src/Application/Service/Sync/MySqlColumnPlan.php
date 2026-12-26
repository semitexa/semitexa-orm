<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Sync;

use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Domain\Enum\DdlOperationType;
use Semitexa\Orm\Domain\Model\DbColumnState;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Domain\Model\ExecutionPlan;

/**
 * What a plan does with a MySQL column that the code no longer has. The version that has it may still run beside this
 * one, or come back, so it goes in two steps: its comment marks it, and it stays with its data; a later sync may drop
 * what is marked.
 */
final readonly class MySqlColumnPlan
{
    public function leave(ExecutionPlan $plan, string $tableName, DbColumnState $column): void
    {
        $isMarked = $column->comment === SyncEngine::DEPRECATED_COMMENT;
        // A row stored by this code has no value for it. Demanding one, it would let the sync pass and every insert
        // after it fail; so may one that an earlier version has marked. A key cannot be empty.
        $demandsValue = !$column->nullable && $column->defaultValue === null && !$column->isPrimaryKey && !$column->isAutoIncrement;

        if (!$isMarked || $demandsValue) {
            $plan->addOperation(new DdlOperation(
                sql: self::mark($tableName, $column, $column->nullable || $demandsValue),
                type: DdlOperationType::AlterColumn,
                tableName: $tableName,
                isDestructive: false,
                description: $isMarked
                    ? "Let deprecated column '{$column->name}' in '{$tableName}' be empty: the code has no such column any more"
                    : "Mark column '{$column->name}' in '{$tableName}' as deprecated (two-phase drop, phase 1)" . ($demandsValue ? ' and let it be empty' : ''),
            ));
        }
        if ($isMarked) {
            $plan->addOperation(new DdlOperation(
                sql: 'ALTER TABLE ' . SqlIdentifier::quote($tableName) . ' DROP COLUMN ' . SqlIdentifier::quote($column->name),
                type: DdlOperationType::DropColumn,
                tableName: $tableName,
                isDestructive: true,
                description: "Drop deprecated column '{$column->name}' from '{$tableName}' (two-phase drop, phase 2)",
            ));
        }
    }

    /** MODIFY COLUMN resets what it is not told: the definition is said as the database has it, the type word for word. */
    private static function mark(string $tableName, DbColumnState $column, bool $nullable): string
    {
        $default = match (true) {
            $column->defaultValue !== null => " DEFAULT '" . str_replace("'", "''", $column->defaultValue) . "'",
            $nullable => ' DEFAULT NULL',
            default => '',
        };

        return 'ALTER TABLE ' . SqlIdentifier::quote($tableName) . ' MODIFY COLUMN ' . SqlIdentifier::quote($column->name)
            . " {$column->columnType} " . ($nullable ? 'NULL' : 'NOT NULL') . ($column->isAutoIncrement ? ' AUTO_INCREMENT' : '')
            . "{$default} COMMENT '" . SyncEngine::DEPRECATED_COMMENT . "'";
    }
}
