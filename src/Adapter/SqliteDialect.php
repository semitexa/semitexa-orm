<?php

declare(strict_types=1);

namespace Semitexa\Orm\Adapter;

final class SqliteDialect implements SqlDialect
{
    public function name(): string
    {
        return 'sqlite';
    }

    /** The ANSI quote, which SyncEngine already emits on the SQLite path. */
    public function identifierQuote(): string
    {
        return SqlIdentifier::DOUBLE_QUOTE;
    }

    public function supports(ServerCapability $capability, string $serverVersion): bool
    {
        return $capability->isSupportedBySqlite();
    }

    public function usesConnectionPool(): bool
    {
        return false;
    }

    public function upsertsWithOnConflict(): bool
    {
        return true;
    }

    public function beginWriteTransaction(): string
    {
        return 'BEGIN IMMEDIATE';
    }

    public function now(int $seconds = 0): string
    {
        return $seconds === 0 ? "datetime('now')" : sprintf("datetime('now', '%+d seconds')", $seconds);
    }

    public function defaultStringType(): DatabaseType
    {
        return SqliteType::Varchar;
    }

    public function integerType(): DatabaseType
    {
        return SqliteType::Int;
    }

    /** GLOB, not LIKE: LIKE's `_` matches any character, which spared a user table such as sqliteXorders. */
    public function tablesQuery(string $database): array
    {
        return ["SELECT name AS t FROM sqlite_master WHERE type = 'table' AND name NOT GLOB 'sqlite_*'", []];
    }

    public function foreignKeyChecks(bool $enabled): string
    {
        return 'PRAGMA foreign_keys = ' . ($enabled ? 'ON' : 'OFF');
    }

    public function dropsForeignKeysBeforeTables(): bool
    {
        return false;
    }

    public function hasComments(): bool
    {
        return false;
    }

    public function textOrder(string $expression): string
    {
        return SqliteText::ordered($expression);
    }

    public function textLike(string $column, string $pattern, string $escape = '', bool $negated = false): string
    {
        return ($negated ? 'NOT ' : '') . SqliteText::liked($column, $pattern, $escape);
    }

    public function namesIndexesPerTable(): bool
    {
        return false;
    }
}
