<?php

declare(strict_types=1);

namespace Semitexa\Orm\Adapter;

final class MysqlDialect implements SqlDialect
{
    public function name(): string
    {
        return 'mysql';
    }

    public function identifierQuote(): string
    {
        return SqlIdentifier::BACKTICK;
    }

    public function supports(ServerCapability $capability, string $serverVersion): bool
    {
        $minVersion = ServerCapability::minimumVersions()[$capability->value] ?? null;

        return $minVersion !== null && version_compare($serverVersion, $minVersion, '>=');
    }

    public function usesConnectionPool(): bool
    {
        return true;
    }

    public function upsertsWithOnConflict(): bool
    {
        return false;
    }

    /**
     * UTC_TIMESTAMP(), not NOW(): NOW() is in the session's time zone, and only the
     * adapter's own sessions are pinned to +00:00 (MySqlSessionTimeZone); the contract
     * says UTC for any session (review, orm#115). Queue columns are DATETIME, zone-free.
     */
    public function beginWriteTransaction(): string
    {
        return 'START TRANSACTION';
    }

    public function now(int $seconds = 0): string
    {
        return $seconds === 0 ? 'UTC_TIMESTAMP()' : sprintf('(UTC_TIMESTAMP() + INTERVAL %d SECOND)', $seconds);
    }

    public function defaultStringType(): DatabaseType
    {
        return MySqlType::Varchar;
    }

    public function integerType(): DatabaseType
    {
        return MySqlType::Int;
    }

    public function tablesQuery(string $database): array
    {
        return ["SELECT TABLE_NAME AS t FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = :db AND TABLE_TYPE = 'BASE TABLE'", ['db' => $database]];
    }

    public function foreignKeyChecks(bool $enabled): string
    {
        return 'SET FOREIGN_KEY_CHECKS = ' . ($enabled ? '1' : '0');
    }

    public function dropsForeignKeysBeforeTables(): bool
    {
        return true;
    }

    public function hasComments(): bool
    {
        return true;
    }

    public function namesIndexesPerTable(): bool
    {
        return true;
    }
}
