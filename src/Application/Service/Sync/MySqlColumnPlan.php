<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Sync;

use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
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
    /** A string, a name, or brackets with all that stands in them: no word in one of them is the definition's own. */
    private const WHOLE = <<<'REGEX'
        (?<whole>'(?:[^'\\]|\\.|'')*+'|`(?:[^`]|``)*+`|"(?:[^"]|"")*+"|\((?:[^()'`"]|(?&whole))*+\))
        REGEX;

    public function __construct(private DatabaseAdapterInterface $adapter) {}

    public function leave(ExecutionPlan $plan, string $tableName, DbColumnState $column): void
    {
        $isMarked = $column->comment === SyncEngine::DEPRECATED_COMMENT;
        // A row stored by this code has no value for it. Demanding one, it would let the sync pass and every insert
        // after it fail; so may one that an earlier version has marked. A key cannot be empty.
        $demandsValue = !$column->nullable && $column->defaultValue === null && !$column->isPrimaryKey && !$column->isAutoIncrement;

        if (!$isMarked || $demandsValue) {
            $plan->addOperation(new DdlOperation(
                sql: $this->mark($tableName, $column->name, letBeEmpty: $demandsValue),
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

    /**
     * MODIFY COLUMN resets what it is not told: a collation, ON UPDATE, an expression as the default. So the column is
     * told as the database itself tells it, but for the comment, which is the mark, and for NOT NULL when it goes.
     */
    private function mark(string $tableName, string $columnName, bool $letBeEmpty): string
    {
        $definition = preg_replace_callback(
            '~ COMMENT ' . self::WHOLE . '|(?&whole)| NOT NULL~',
            static fn (array $found): string => match (true) {
                str_starts_with($found[0], ' COMMENT ') => '',
                $found[0] === ' NOT NULL' && $letBeEmpty => ' NULL',
                default => $found[0],
            },
            $this->definition($tableName, $columnName),
        ) ?? throw new \RuntimeException("The definition of column '{$columnName}' of '{$tableName}' cannot be read: " . preg_last_error_msg());

        return 'ALTER TABLE ' . SqlIdentifier::quote($tableName) . ' MODIFY COLUMN ' . SqlIdentifier::quote($columnName) . " {$definition} COMMENT '" . SyncEngine::DEPRECATED_COMMENT . "'";
    }

    private function definition(string $tableName, string $columnName): string
    {
        $table = $this->adapter->execute('SHOW CREATE TABLE ' . SqlIdentifier::quote($tableName))->rows[0]['Create Table'] ?? null;
        // With ANSI_QUOTES on, the server puts names in double quotes.
        $names = array_map(static fn (string $quote): string => preg_quote(SqlIdentifier::quote($columnName, $quote), '~'), ['`', '"']);
        if (!is_string($table) || preg_match('~\n\s*+(?:' . implode('|', $names) . ') (?<definition>(?:' . self::WHOLE . '|[^,\n])++)~', $table, $found) !== 1) {
            throw new \RuntimeException("SHOW CREATE TABLE does not say how column '{$columnName}' of '{$tableName}' is defined, so it cannot be marked as one that the code no longer has.");
        }

        return $found['definition'];
    }
}
