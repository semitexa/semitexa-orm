<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Sync;

use Semitexa\Orm\Domain\Enum\DdlOperationType;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Domain\Model\ExecutionPlan;

use Semitexa\Orm\Adapter\ConnectionPoolInterface;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\ReportsOpenTransactionInterface;
use Semitexa\Orm\Application\Service\Persistence\ReplicatedWriteGuard;
use Semitexa\Orm\Application\Service\Transaction\SingleConnectionAdapter;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Adapter\SqliteType;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Orm\Domain\Model\DbColumnState;
use Semitexa\Orm\Domain\Model\ForeignKeyDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;
use Semitexa\Orm\Domain\Model\TableDefinition;

class SyncEngine
{
    public const DEPRECATED_COMMENT = 'SEMITEXA_DEPRECATED';

    public function __construct(
        private readonly DatabaseAdapterInterface $adapter,
        private readonly ?AuditLogger $auditLogger = null,
        private readonly ?ConnectionPoolInterface $pool = null,
        private readonly string $connectionName = ReplicatedWriteGuard::DEFAULT_CONNECTION,
    ) {}

    public function buildPlan(SchemaDiff $diff): ExecutionPlan
    {
        $plan = new ExecutionPlan();
        foreach ($diff->getRestoreTables() as $tableName) { // first: a later failing step must not keep the mark
            $plan->addOperation(new DdlOperation(sql: 'ALTER TABLE ' . SqlIdentifier::quote($tableName) . " COMMENT ''", type: DdlOperationType::AlterColumn, tableName: $tableName, isDestructive: false, description: "Clear the deprecation mark on '{$tableName}': it is back in code"));
        }

        // 1. CREATE TABLEs first (sorted by dependencies)
        $sortedTables = $this->topologicalSort($diff->getCreateTables());
        foreach ($sortedTables as $table) {
            $plan->addOperation(new DdlOperation(
                sql: $this->generateCreateTable($table),
                type: DdlOperationType::CreateTable,
                tableName: $table->name,
                isDestructive: false,
                description: "Create table '{$table->name}'",
            ));

            if ($this->isSqlite()) {
                foreach ($table->getIndexes() as $index) {
                    $name = $index->name ?? $this->generateIndexName($table->name, $index->columns, $index->unique);
                    $plan->addOperation(new DdlOperation(
                        sql: $this->generateAddIndex($table->name, $index, $name),
                        type: DdlOperationType::AddIndex,
                        tableName: $table->name,
                        isDestructive: false,
                        description: "Add index '{$name}' on '{$table->name}'",
                    ));
                }
            }
        }

        // 2. ADD COLUMNs (safe)
        foreach ($diff->getAddColumns() as $tableName => $columns) {
            foreach ($columns as $column) {
                $plan->addOperation(new DdlOperation(
                    sql: $this->generateAddColumn($tableName, $column),
                    type: DdlOperationType::AddColumn,
                    tableName: $tableName,
                    isDestructive: false,
                    description: "Add column '{$column->name}' to '{$tableName}'",
                ));
            }
        }

        // 3. ALTER COLUMNs (may be safe or destructive)
        foreach ($diff->getAlterColumns() as $tableName => $alterations) {
            foreach ($alterations as $alteration) {
                $column = $alteration['column'];
                $changes = $alteration['changes'];
                $isDestructive = $this->isAlterDestructive($changes);

                $plan->addOperation(new DdlOperation(
                    sql: $this->generateAlterColumn($tableName, $column),
                    type: DdlOperationType::AlterColumn,
                    tableName: $tableName,
                    isDestructive: $isDestructive,
                    description: "Alter column '{$column->name}' in '{$tableName}': " . implode(', ', $changes),
                ));
            }
        }

        // 4. ADD FOREIGN KEYs (safe — all tables already exist at this point)
        foreach ($diff->getAddForeignKeys() as $fk) {
            $plan->addOperation(new DdlOperation(
                sql: $this->generateAddForeignKey($fk),
                type: DdlOperationType::AddForeignKey,
                tableName: $fk->table,
                isDestructive: false,
                description: "Add FK constraint '{$fk->constraintName()}' on '{$fk->table}'.{$fk->column} → '{$fk->referencedTable}'.{$fk->referencedColumn}",
            ));
        }

        // 5–6. INDEX changes: DROP + ADD
        //
        // When an index is being recreated (same name appears in both drop and add
        // lists for the same table), MySQL may refuse to drop it if a FK constraint
        // depends on it (error 1553). Combining DROP INDEX + ADD INDEX into a single
        // ALTER TABLE statement lets MySQL atomically swap the index definition
        // without ever leaving the FK unsupported.
        $dropIndexes = $diff->getDropIndexes();
        $addIndexes  = $diff->getAddIndexes();

        // Build a lookup of add-indexes keyed by table.name for pairing
        $addByTableAndName = [];
        foreach ($addIndexes as $tableName => $indexes) {
            foreach ($indexes as $entry) {
                $addByTableAndName[$tableName . '.' . $entry['name']] = $entry;
            }
        }

        // Track which add-indexes have been paired with a drop (emitted as combined DDL)
        $pairedAdds = [];

        // 5. DROP INDEXes (destructive — must run before ADD to avoid duplicate key names)
        foreach ($dropIndexes as $tableName => $indexNames) {
            foreach ($indexNames as $indexName) {
                $key = $tableName . '.' . $indexName;
                $q = $this->quoteChar();

                if (isset($addByTableAndName[$key])) {
                    // Same index name is being dropped and re-added → combine into one statement
                    $entry = $addByTableAndName[$key];
                    $index = $entry['index'];
                    // A unique key widened under its name loses nothing (SchemaDiff::markUniqueIndexWidened()).
                    $widened = $diff->isUniqueIndexWidened($tableName, $indexName);

                    if ($this->isSqlite()) {
                        // SQLite: separate DROP and CREATE
                        $plan->addOperation(new DdlOperation(
                            sql: 'DROP INDEX ' . SqlIdentifier::quote($indexName, $q),
                            type: DdlOperationType::DropIndex,
                            tableName: $tableName,
                            isDestructive: !$widened,
                            description: "Drop index '{$indexName}' from '{$tableName}'",
                        ));
                        $plan->addOperation(new DdlOperation(
                            sql: $this->generateAddIndex($tableName, $index, $indexName),
                            type: DdlOperationType::AddIndex,
                            tableName: $tableName,
                            isDestructive: false,
                            description: "Recreate index '{$indexName}' on '{$tableName}'",
                        ));
                    } else {
                        $cols = implode(', ', SqlIdentifier::quoteAll($index->columns));
                        $type = $index->unique ? 'UNIQUE INDEX' : 'INDEX';
                        $quotedTable = SqlIdentifier::quote($tableName);
                        $quotedIndex = SqlIdentifier::quote($indexName);
                        $sql = "ALTER TABLE {$quotedTable} DROP INDEX {$quotedIndex}, ADD {$type} {$quotedIndex} ({$cols})";

                        $plan->addOperation(new DdlOperation(
                            sql: $sql,
                            type: DdlOperationType::DropIndex,
                            tableName: $tableName,
                            isDestructive: !$widened,
                            description: "Recreate index '{$indexName}' on '{$tableName}'",
                        ));
                    }
                    $pairedAdds[$key] = true;
                } else {
                    if ($this->isSqlite()) {
                        $plan->addOperation(new DdlOperation(
                            sql: 'DROP INDEX ' . SqlIdentifier::quote($indexName, $q),
                            type: DdlOperationType::DropIndex,
                            tableName: $tableName,
                            isDestructive: true,
                            description: "Drop index '{$indexName}' from '{$tableName}'",
                        ));
                    } else {
                        $plan->addOperation(new DdlOperation(
                            sql: 'ALTER TABLE ' . SqlIdentifier::quote($tableName)
                                . ' DROP INDEX ' . SqlIdentifier::quote($indexName),
                            type: DdlOperationType::DropIndex,
                            tableName: $tableName,
                            isDestructive: true,
                            description: "Drop index '{$indexName}' from '{$tableName}'",
                        ));
                    }
                }
            }
        }

        // 6. ADD INDEXes (safe) — skip any that were already emitted as part of a combined statement
        foreach ($addIndexes as $tableName => $indexes) {
            foreach ($indexes as $entry) {
                $key = $tableName . '.' . $entry['name'];
                if (isset($pairedAdds[$key])) {
                    continue;
                }

                $index = $entry['index'];
                $name = $entry['name'];
                $plan->addOperation(new DdlOperation(
                    sql: $this->generateAddIndex($tableName, $index, $name),
                    type: DdlOperationType::AddIndex,
                    tableName: $tableName,
                    isDestructive: false,
                    description: "Add index '{$name}' on '{$tableName}'",
                ));
            }
        }

        // 7. DROP COLUMNs — two-phase logic (destructive)
        foreach ($diff->getDropColumns() as $tableName => $columns) {
            foreach ($columns as $colInfo) {
                $columnName = $colInfo['name'];
                $comment    = $colInfo['comment'];
                $dbState    = $colInfo['dbState'];

                if ($comment !== self::DEPRECATED_COMMENT) {
                    // Column was not previously marked as deprecated → block drop, add deprecation comment instead.
                    // MODIFY COLUMN requires the full column definition — reconstruct it from DbColumnState.
                    $plan->addOperation(new DdlOperation(
                        sql: $this->generateDeprecationDdl($tableName, $dbState),
                        type: DdlOperationType::AlterColumn,
                        tableName: $tableName,
                        isDestructive: false,
                        description: "Mark column '{$columnName}' in '{$tableName}' as deprecated (two-phase drop, phase 1)",
                    ));
                } else {
                    // Column was already deprecated → safe to drop
                    $q = $this->quoteChar();
                    $plan->addOperation(new DdlOperation(
                        sql: 'ALTER TABLE ' . SqlIdentifier::quote($tableName, $q)
                            . ' DROP COLUMN ' . SqlIdentifier::quote($columnName, $q),
                        type: DdlOperationType::DropColumn,
                        tableName: $tableName,
                        isDestructive: true,
                        description: "Drop deprecated column '{$columnName}' from '{$tableName}' (two-phase drop, phase 2)",
                    ));
                }
            }
        }

        // 8. DROP FOREIGN KEYs (destructive — must happen before DROP TABLE/COLUMN)
        foreach ($diff->getDropForeignKeys() as $entry) {
            if ($this->isSqlite()) {
                // SQLite: FK constraints cannot be dropped separately.
                // Table recreation would be needed — skip for now.
                continue;
            }
            $plan->addOperation(new DdlOperation(
                sql: 'ALTER TABLE ' . SqlIdentifier::quote($entry['table'])
                    . ' DROP FOREIGN KEY ' . SqlIdentifier::quote($entry['constraintName']),
                type: DdlOperationType::DropForeignKey,
                tableName: $entry['table'],
                isDestructive: true,
                description: "Drop FK constraint '{$entry['constraintName']}' from '{$entry['table']}'",
            ));
        }

        // 9. DROP TABLEs — two-phase logic (destructive)
        foreach ($diff->getDropTables() as $dbTable) {
            $tableName = $dbTable->name;
            $q = $this->quoteChar();
            if ($dbTable->tableComment !== self::DEPRECATED_COMMENT) {
                if ($this->isSqlite()) {
                    // SQLite lacks table comments, so do not drop the table implicitly.
                    // Force an explicit/manual follow-up instead of risking silent data loss.
                    $plan->addOperation(new DdlOperation(
                        sql: "-- SQLITE_DROP_TABLE_REQUIRES_MANUAL_REVIEW:{$tableName}",
                        type: DdlOperationType::AlterColumn,
                        tableName: $tableName,
                        isDestructive: false,
                        description: "Manual review required before dropping SQLite table '{$tableName}'",
                    ));
                } else {
                    // Table was not previously marked as deprecated → block drop, add deprecation comment instead.
                    $plan->addOperation(new DdlOperation(
                        sql: 'ALTER TABLE ' . SqlIdentifier::quote($tableName)
                            . " COMMENT '" . self::DEPRECATED_COMMENT . "'",
                        type: DdlOperationType::AlterColumn,
                        tableName: $tableName,
                        isDestructive: false,
                        description: "Mark table '{$tableName}' as deprecated (two-phase drop, phase 1)",
                    ));
                }
            } else {
                // Table was already deprecated → safe to drop
                $plan->addOperation(new DdlOperation(
                    sql: 'DROP TABLE ' . SqlIdentifier::quote($tableName),
                    type: DdlOperationType::DropTable,
                    tableName: $tableName,
                    isDestructive: true,
                    description: "Drop deprecated table '{$tableName}' (two-phase drop, phase 2)",
                ));
            }
        }

        return $plan;
    }

    /**
     * Execute a plan against the database.
     *
     * On SQLite the whole plan runs inside one transaction, so a mid-plan
     * failure rolls back cleanly. On MySQL/MariaDB it does NOT: every DDL
     * statement carries an implicit commit, so operations are applied one by
     * one and a mid-plan failure leaves the earlier operations in place. Plans
     * are ordered (tables, columns, foreign keys, indexes) so that a partial
     * application is re-runnable — the next sync diffs from the real schema
     * and continues where this one stopped.
     *
     * With a pool present the plan still pins ONE connection for its whole
     * lifetime: statements spread across pooled connections would race with
     * concurrent request traffic and (before this) hand back a connection
     * carrying an untracked transaction.
     *
     * @return DdlOperation[] Executed operations
     */
    public function execute(ExecutionPlan $plan, bool $allowDestructive = false): array
    {
        $operations = array_filter(
            $plan->getOperations(),
            fn(DdlOperation $op) => $allowDestructive || !$op->isDestructive,
        );

        if ($operations === []) {
            return [];
        }

        $isSqlite = $this->isSqlite();

        // Only SQLite gets a transaction around the plan, and the reason is a
        // server fact rather than a preference: MySQL performs an IMPLICIT
        // COMMIT before and after every DDL statement, so a plan wrapped in
        // START TRANSACTION/COMMIT was never atomic there — the first CREATE
        // TABLE already committed everything, and the closing COMMIT ran with
        // no transaction left to commit. (ServerCapability::AtomicDdl is about
        // MySQL 8.0 making a SINGLE DDL statement crash-safe; it does not make
        // DDL transactional.) Keeping the fiction also meant a pooled
        // connection could carry an untracked open transaction back into the
        // pool between the BEGIN and the first DDL. SQLite genuinely does run
        // DDL inside transactions, so it keeps the wrapper and its rollback.
        $useTransaction = $isSqlite && $this->adapter->supports(\Semitexa\Orm\Adapter\ServerCapability::AtomicDdl);

        // The whole plan must run on ONE connection. Through a pooled adapter,
        // every query()/execute() pops a DIFFERENT connection: BEGIN, each DDL,
        // and COMMIT would land on unrelated connections — the "transaction" is
        // a fiction, and worse, the connection that received BEGIN goes back to
        // the pool with an OPEN transaction, so an unrelated coroutine inherits
        // it and its writes get committed/rolled back by whoever holds that
        // connection next. With a pool present, pin a single dedicated
        // connection for the plan's whole lifetime.
        if ($this->pool !== null && !$isSqlite) {
            // Resolve the version BEFORE holding a connection (a cold adapter
            // runs a detection query that borrows its own connection — holding
            // one while waiting for a second is the pool-deadlock shape).
            $serverVersion = $this->adapter->getServerVersion();
            $pdo = $this->pool->pop();
            try {
                return $this->executeOperationsOn(
                    new SingleConnectionAdapter($pdo, $serverVersion, $this->connectionName),
                    $operations,
                    $useTransaction,
                    $isSqlite,
                    // Drive the transaction through PDO, not a raw
                    // `START TRANSACTION` query: PDO::inTransaction() only
                    // tracks beginTransaction(), so a raw statement would make
                    // BOTH the finally guard below and ConnectionPool::push()'s
                    // hygiene blind — and this connection goes back to the pool.
                    $pdo,
                );
            } finally {
                // Never return a connection to the pool mid-transaction: this
                // is the last line of defense if the body threw between BEGIN
                // and its own ROLLBACK (e.g. the ROLLBACK itself failed on a
                // dead connection).
                //
                // inTransaction() is inside the try as well — on a severed
                // connection the status check itself throws, and an unguarded
                // one here would both mask the original DDL error and skip the
                // push below, leaking the connection. The push therefore lives
                // in its own finally so it runs no matter what cleanup does.
                try {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                } catch (\Throwable) {
                    // A dead connection cannot be cleaned — the pool's push()
                    // hygiene discards it and frees its slot.
                } finally {
                    $this->pool->push($pdo);
                }
            }
        }

        return $this->executeOperationsOn($this->adapter, $operations, $useTransaction, $isSqlite);
    }

    /**
     * @param DdlOperation[] $operations
     * @return DdlOperation[] Executed operations
     */
    private function executeOperationsOn(
        DatabaseAdapterInterface $adapter,
        array $operations,
        bool $useTransaction,
        bool $isSqlite,
        ?\PDO $txConnection = null,
    ): array {
        $executed = [];
        // A transaction the caller holds is the boundary; only one this call opened is ended by it.
        $useTransaction = $useTransaction && !($adapter instanceof ReportsOpenTransactionInterface && $adapter->inTransaction());
        $opened = false;
        try {
            if ($useTransaction) {
                $txConnection !== null ? $txConnection->beginTransaction() : $adapter->query($isSqlite ? 'BEGIN' : 'START TRANSACTION');
                $opened = true;
            }

            foreach ($operations as $operation) {
                if ($isSqlite && $this->isSqlitePlaceholder($operation->sql)) {
                    throw new \RuntimeException(
                        "SQLite sync requires table recreation for unsupported operation: {$operation->description}",
                    );
                }

                $adapter->execute($operation->sql);
                $executed[] = $operation;
            }

            if ($opened) {
                if ($txConnection !== null) {
                    $txConnection->commit();
                } else {
                    $adapter->query('COMMIT');
                }
            }
        } catch (\Throwable $e) {
            try {
                // BEGIN ran but what follows it threw (a slow-query logger): the connection says the transaction is there, and it is ours.
                if ($opened || ($useTransaction && $adapter instanceof ReportsOpenTransactionInterface && $adapter->inTransaction())) {
                    if ($txConnection !== null) {
                        if ($txConnection->inTransaction()) {
                            $txConnection->rollBack();
                        }
                    } else {
                        $adapter->query('ROLLBACK');
                    }
                }
            } catch (\Throwable) {
                // A failed ROLLBACK or state check (dead connection) must not mask the
                // original failure — that is the exception worth seeing.
            }
            throw $e;
        }

        $this->auditLogger?->log($executed);

        return $executed;
    }

    /**
     * Check if SQL is a SQLite placeholder for unsupported operations.
     */
    private function isSqlitePlaceholder(string $sql): bool
    {
        return str_starts_with($sql, '-- SQLITE_');
    }

    private function generateCreateTable(TableDefinition $table): string
    {
        $isSqlite = $this->isSqlite();
        $lines = [];
        $pk = null;
        $inlineFks = [];

        foreach ($table->getColumns() as $col) {
            $line = '  ' . $this->generateColumnDdl($col);
            if ($col->isPrimaryKey) {
                $pk = $col;
            }
            $lines[] = $line;
        }

        if ($pk !== null) {
            if ($isSqlite && $pk->pkStrategy === 'auto' && $this->isSqliteAutoIncrementPrimaryKey($pk)) {
                // SQLite: INTEGER PRIMARY KEY implies AUTOINCREMENT behavior
                // Already handled in generateColumnDdl
            } else {
                $lines[] = '  PRIMARY KEY (' . SqlIdentifier::quote($pk->name, $this->quoteChar()) . ')';
            }
        }

        foreach ($table->getIndexes() as $index) {
            $name = $index->name ?? $this->generateIndexName($table->name, $index->columns, $index->unique);
            $cols = implode(', ', SqlIdentifier::quoteAll($index->columns, $this->quoteChar()));
            if ($isSqlite) {
                // SQLite: indexes are created separately, not inline in CREATE TABLE
                // We'll handle them after table creation
            } else {
                $prefix = $index->unique ? 'UNIQUE KEY' : 'KEY';
                $lines[] = "  {$prefix} " . SqlIdentifier::quote($name) . " ({$cols})";
            }
        }

        // Add inline FK constraints for SQLite (must be in CREATE TABLE)
        if ($isSqlite) {
            foreach ($table->getForeignKeys() as $fk) {
                $d = $this->quoteChar();
                $lines[] = '  FOREIGN KEY (' . SqlIdentifier::quote($fk->column, $d) . ') REFERENCES '
                    . SqlIdentifier::quote($fk->referencedTable, $d)
                    . '(' . SqlIdentifier::quote($fk->referencedColumn, $d) . ')'
                    . " ON DELETE {$fk->onDelete->value} ON UPDATE {$fk->onUpdate->value}";
            }
        }

        $body = implode(",\n", $lines);

        if ($isSqlite) {
            $quoted = SqlIdentifier::quote($table->name, $this->quoteChar());

            return "CREATE TABLE {$quoted} (\n{$body}\n)";
        }

        $quoted = SqlIdentifier::quote($table->name);

        return "CREATE TABLE {$quoted} (\n{$body}\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }

    private function generateColumnDdl(ColumnDefinition $col): string
    {
        $isSqlite = $this->isSqlite();
        $q = $this->quoteChar();
        $type = $this->sqlType($col);
        $null = $col->nullable ? 'NULL' : 'NOT NULL';

        // Auto-increment handling
        $auto = '';
        if ($col->isPrimaryKey && $col->pkStrategy === 'auto') {
            if ($isSqlite && $this->isSqliteAutoIncrementPrimaryKey($col)) {
                // SQLite takes AUTOINCREMENT on a column declared INTEGER and on no other
                // spelling: BIGINT, the usual key of a MySQL model, failed the whole sync.
                $auto = ' PRIMARY KEY AUTOINCREMENT';
                // In SQLite, we skip the separate PRIMARY KEY clause
                // and the NULL clause for autoincrement PKs
                $deprecated = $col->isDeprecated ? " -- " . self::DEPRECATED_COMMENT : '';
                return SqlIdentifier::quote($col->name, $q) . " INTEGER{$auto}{$deprecated}";
            } elseif ($col->type instanceof MySqlType && in_array($col->type, [MySqlType::Int, MySqlType::Bigint], true)) {
                $auto = ' AUTO_INCREMENT';
            }
        }

        $default = $this->defaultClause($col);
        $deprecated = !$isSqlite && $col->isDeprecated ? " COMMENT '" . self::DEPRECATED_COMMENT . "'" : '';

        return SqlIdentifier::quote($col->name, $q) . " {$type} {$null}{$auto}{$default}{$deprecated}";
    }

    private function sqlType(ColumnDefinition $col): string
    {
        // Delegate to the type's own toSql() method
        return $col->type->toSql($col->length, $col->precision, $col->scale);
    }

    private function isSqliteAutoIncrementPrimaryKey(ColumnDefinition $col): bool
    {
        if ($col->type instanceof SqliteType) {
            return in_array($col->type, [SqliteType::Int, SqliteType::Bigint], true);
        }

        if ($col->type instanceof MySqlType) {
            return in_array($col->type, [MySqlType::Int, MySqlType::Bigint], true);
        }

        return false;
    }

    private function defaultClause(ColumnDefinition $col): string
    {
        if ($col->default === null && !$col->nullable) {
            return '';
        }

        if ($col->default === null) {
            return ' DEFAULT NULL';
        }

        if (is_bool($col->default)) {
            return ' DEFAULT ' . ($col->default ? '1' : '0');
        }

        if (is_int($col->default) || is_float($col->default)) {
            return ' DEFAULT ' . $col->default;
        }

        return " DEFAULT '" . str_replace("'", "''", (string) $col->default) . "'";
    }

    private function generateAddColumn(string $tableName, ColumnDefinition $col): string
    {
        $q = $this->quoteChar();
        $ddl = $this->generateColumnDdl($col);

        return 'ALTER TABLE ' . SqlIdentifier::quote($tableName, $q) . " ADD COLUMN {$ddl}";
    }

    private function generateAlterColumn(string $tableName, ColumnDefinition $col): string
    {
        if ($this->isSqlite()) {
            // SQLite has very limited ALTER TABLE support.
            // For column alterations, we need to recreate the table.
            // This is handled specially in the execution phase.
            return "-- SQLITE_ALTER_COLUMN:{$tableName}:{$col->name}";
        }

        $ddl = $this->generateColumnDdl($col);

        return 'ALTER TABLE ' . SqlIdentifier::quote($tableName) . " MODIFY COLUMN {$ddl}";
    }

    /**
     * Generate MODIFY COLUMN DDL that marks a live DB column as deprecated.
     *
     * MySQL MODIFY COLUMN requires the complete column definition — omitting
     * the type causes MySQL to silently reset it to a default. We reconstruct
     * the full definition from DbColumnState (the live DB snapshot read via
     * INFORMATION_SCHEMA) and append the deprecation comment.
     */
    private function generateDeprecationDdl(string $tableName, DbColumnState $col): string
    {
        if ($this->isSqlite()) {
            // SQLite doesn't support column comments.
            // We skip deprecation marking for SQLite.
            return "-- SQLITE_DEPRECATION_NOT_SUPPORTED";
        }

        // columnType from INFORMATION_SCHEMA is the authoritative full type string
        // (e.g. "varchar(255)", "decimal(10,2)", "tinyint(1)") — use it verbatim.
        $null    = $col->nullable ? 'NULL' : 'NOT NULL';
        $auto    = $col->isAutoIncrement ? ' AUTO_INCREMENT' : '';
        $default = '';

        if ($col->defaultValue !== null) {
            $default = " DEFAULT '" . str_replace("'", "''", $col->defaultValue) . "'";
        } elseif ($col->nullable) {
            $default = ' DEFAULT NULL';
        }

        $comment = " COMMENT '" . self::DEPRECATED_COMMENT . "'";

        $ddl = SqlIdentifier::quote($col->name) . " {$col->columnType} {$null}{$auto}{$default}{$comment}";

        return 'ALTER TABLE ' . SqlIdentifier::quote($tableName) . " MODIFY COLUMN {$ddl}";
    }

    /**
     * @param \Semitexa\Orm\Domain\Model\IndexDefinition $index
     */
    private function generateAddIndex(string $tableName, $index, string $name): string
    {
        $q = $this->quoteChar();
        $cols = implode(', ', SqlIdentifier::quoteAll($index->columns, $q));
        $type = $index->unique ? 'UNIQUE INDEX' : 'INDEX';

        if ($this->isSqlite()) {
            return "CREATE {$type} " . SqlIdentifier::quote($name, $q)
                . ' ON ' . SqlIdentifier::quote($tableName, $q) . " ({$cols})";
        }

        return 'ALTER TABLE ' . SqlIdentifier::quote($tableName)
            . " ADD {$type} " . SqlIdentifier::quote($name) . " ({$cols})";
    }

    private function generateAddForeignKey(ForeignKeyDefinition $fk): string
    {
        $q = $this->quoteChar();

        if ($this->isSqlite()) {
            // SQLite: FK constraints must be added during table creation.
            // For existing tables, we need to recreate the table.
            return "-- SQLITE_ADD_FK:{$fk->table}:{$fk->column}:{$fk->referencedTable}:{$fk->referencedColumn}";
        }

        $name = $fk->constraintName();
        return sprintf(
            'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s(%s) ON DELETE %s ON UPDATE %s',
            SqlIdentifier::quote($fk->table),
            SqlIdentifier::quote($name),
            SqlIdentifier::quote($fk->column),
            SqlIdentifier::quote($fk->referencedTable),
            SqlIdentifier::quote($fk->referencedColumn),
            $fk->onDelete->value,
            $fk->onUpdate->value,
        );
    }

    /**
     * Topological sort of tables by FK dependencies (BelongsTo relations).
     * Tables without dependencies come first.
     *
     * @param TableDefinition[] $tables
     * @return TableDefinition[]
     */
    private function topologicalSort(array $tables): array
    {
        $tableMap = [];
        foreach ($tables as $table) {
            $tableMap[$table->name] = $table;
        }

        // Build a reverse map: FQCN resource class → table name.
        // Relations store target as a FQCN (e.g. App\Resource\UserResource), but
        // $tableMap is keyed by table name (e.g. 'users'). Without this mapping
        // the dependency lookup always misses, leaving tables in arbitrary order.
        $classToTable = [];
        foreach ($tables as $table) {
            foreach ($table->getRelations() as $relation) {
                $targetClass = $relation->target;
                if (isset($classToTable[$targetClass])) {
                    continue;
                }
                try {
                    $meta = \Semitexa\Orm\Domain\Model\ResourceMetadata::for($targetClass);
                    $classToTable[$targetClass] = $meta->getTableName();
                } catch (\Throwable) {
                    // Target class not available in this context — skip gracefully
                }
            }
        }

        // Build dependency graph using table names throughout
        $deps = [];
        foreach ($tables as $table) {
            $deps[$table->name] = [];
            foreach ($table->getRelations() as $relation) {
                if ($relation->type === 'belongs_to') {
                    $targetTable = $classToTable[$relation->target] ?? null;
                    if ($targetTable !== null && isset($tableMap[$targetTable])) {
                        $deps[$table->name][] = $targetTable;
                    }
                }
            }
        }

        $sorted = [];
        $visited = [];
        $visiting = [];

        $visit = function (string $name) use (&$visit, &$sorted, &$visited, &$visiting, $tableMap, $deps): void {
            if (isset($visited[$name])) {
                return;
            }
            if (isset($visiting[$name])) {
                // Circular dependency — just add it; CREATE TABLE handles FK separately
                return;
            }

            $visiting[$name] = true;

            foreach ($deps[$name] ?? [] as $dep) {
                if (isset($tableMap[$dep])) {
                    $visit($dep);
                }
            }

            unset($visiting[$name]);
            $visited[$name] = true;

            if (isset($tableMap[$name])) {
                $sorted[] = $tableMap[$name];
            }
        };

        foreach ($tableMap as $name => $table) {
            $visit($name);
        }

        return $sorted;
    }

    /**
     * Determine if column alteration is destructive.
     *
     * @param string[] $changes
     */
    private function isAlterDestructive(array $changes): bool
    {
        foreach ($changes as $change) {
            if (str_starts_with($change, 'type:')) {
                // Type change is potentially destructive — check if it's widening
                if ($this->isTypeWidening($change)) {
                    continue;
                }
                return true;
            }
        }

        return false;
    }

    private function isTypeWidening(string $change): bool
    {
        // Extract old → new from "type: old → new"
        if (!preg_match('/type:\s*(.+?)\s*→\s*(.+)/', $change, $matches)) {
            return false;
        }

        $old = strtolower(trim($matches[1]));
        $new = strtolower(trim($matches[2]));

        // VARCHAR(N) → VARCHAR(M) where M >= N
        if (preg_match('/^varchar\((\d+)\)$/', $old, $oldM) && preg_match('/^varchar\((\d+)\)$/', $new, $newM)) {
            return (int) $newM[1] >= (int) $oldM[1];
        }

        // VARCHAR(any) → TEXT/MEDIUMTEXT/LONGTEXT — always wider
        if (str_starts_with($old, 'varchar(') && in_array($new, ['text', 'mediumtext', 'longtext'], true)) {
            return true;
        }

        // TEXT → MEDIUMTEXT → LONGTEXT
        $textOrder = ['text' => 0, 'mediumtext' => 1, 'longtext' => 2];
        if (isset($textOrder[$old], $textOrder[$new])) {
            return $textOrder[$new] >= $textOrder[$old];
        }

        // Integer widening order: TINYINT → SMALLINT → INT → BIGINT
        $intOrder = ['tinyint' => 0, 'smallint' => 1, 'int' => 2, 'bigint' => 3];
        $oldBase = preg_replace('/\(\d+\)/', '', $old); // strip (1) from tinyint(1)
        if (isset($intOrder[$oldBase], $intOrder[$new])) {
            return $intOrder[$new] >= $intOrder[$oldBase];
        }

        // Float widening: FLOAT → DOUBLE
        if ($old === 'float' && $new === 'double') {
            return true;
        }

        // CHAR(N) → CHAR(M) where M >= N
        if (preg_match('/^char\((\d+)\)$/', $old, $oldM) && preg_match('/^char\((\d+)\)$/', $new, $newM)) {
            return (int) $newM[1] >= (int) $oldM[1];
        }

        // CHAR(any) → VARCHAR(any) — always wider (fixed → variable)
        if (str_starts_with($old, 'char(') && str_starts_with($new, 'varchar(')) {
            return true;
        }

        return false;
    }

    /**
     * @param string[] $columns
     */
    private function generateIndexName(string $tableName, array $columns, bool $unique): string
    {
        $prefix = $unique ? 'uniq' : 'idx';
        return $prefix . '_' . $tableName . '_' . implode('_', $columns);
    }

    /** Asked of the dialect: as `instanceof SqliteAdapter`, a held SQLite connection got MySQL DDL. */
    private function isSqlite(): bool
    {
        return DialectResolver::for($this->adapter)->name() === 'sqlite';
    }

    /** The identifier quote the connection's dialect declares. */
    private function quoteChar(): string
    {
        return DialectResolver::for($this->adapter)->identifierQuote();
    }
}
