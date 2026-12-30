<?php

declare(strict_types=1);

namespace Semitexa\Orm\Adapter;

/**
 * What differs by database, asked in one place (tk-orm-dialect-layer).
 *
 * The dialect was decided in some 23 places with `instanceof SqliteAdapter`, and a
 * transaction's SingleConnectionAdapter defeats that check: InsertQuery sent SQLite
 * MySQL's ON DUPLICATE KEY inside a transaction. PostgreSQL is planned, which would
 * make every such check a place to patch. Call sites move onto this interface one PR
 * at a time; each one adds only the answers it needs. Version-gated features stay on
 * DatabaseAdapterInterface::supports().
 */
interface SqlDialect
{
    /** The PDO driver name: 'mysql', 'sqlite'. */
    public function name(): string;

    /** The character this database quotes an identifier with. */
    public function identifierQuote(): string;

    /**
     * Whether a server of $serverVersion has $capability. MySQL compares the
     * version with ServerCapability::minimumVersions(); SQLite's version is its
     * own numbering, so it answers from isSupportedBySqlite().
     */
    public function supports(ServerCapability $capability, string $serverVersion): bool;

    /** Whether connections come from a pool (MySQL) or are one file handle (SQLite). */
    public function usesConnectionPool(): bool;

    /**
     * Whether an upsert is written `ON CONFLICT (key) DO UPDATE SET col = excluded.col`, as SQLite
     * and PostgreSQL write it, rather than MySQL's `ON DUPLICATE KEY UPDATE col = VALUES(col)`.
     */
    public function upsertsWithOnConflict(): bool;

    /** "Now", plus $seconds (negative for the past), as SQL this database evaluates, in UTC. */
    public function now(int $seconds = 0): string;

    /**
     * The statement that opens a transaction which will write: SQLite's
     * `BEGIN IMMEDIATE` takes the write lock at once, so a read-then-write
     * waits for it rather than failing on "database is locked"; MySQL's
     * `START TRANSACTION` locks row by row as it goes.
     */
    public function beginWriteTransaction(): string;

    /** The column type a string property gets when it declares none (VARCHAR). */
    public function defaultStringType(): DatabaseType;

    /** The column type an int property gets when it declares none. */
    public function integerType(): DatabaseType;

    /**
     * The query listing this database's own tables (its system tables left
     * out), each row's name in column `t`, with the parameters it binds.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    public function tablesQuery(string $database): array;

    /** The statement that turns foreign-key enforcement on or off for this connection. */
    public function foreignKeyChecks(bool $enabled): string;

    /**
     * Whether a table that others reference must lose those foreign keys before
     * it can be dropped while checks are off (MySQL); SQLite drops it as it is.
     */
    public function dropsForeignKeysBeforeTables(): bool;

    /**
     * Whether a column and a table can carry a comment. orm:sync marks what the code no longer has with one, and
     * drops it at a later sync; without comments (SQLite) it stays in the database.
     */
    public function hasComments(): bool;

    /**
     * What ORDER BY sorts a text column by, so that `і` stands before `ї` on every database: the
     * column itself where the database has a collation for it (MySQL), a function of it on SQLite,
     * which orders by bytes. For raw SQL; a query of the ORM asks by itself.
     *
     * @param string $expression a quoted column, or the placeholder of a value it is compared with
     */
    public function textOrder(string $expression): string;

    /**
     * The condition `$column LIKE $pattern` that finds `Музей` by `музей` on every database: LIKE
     * itself where the collation of the column says so (MySQL), a function on SQLite, whose LIKE
     * folds the case of A-Z alone. For raw SQL; whereLike() and its kin ask by themselves.
     *
     * @param string $column  the column, quoted where its name needs it
     * @param string $pattern the placeholder of the pattern
     * @param string $escape  the character that makes `%`, `_` and itself literal: `!` for a LikePattern; '': the database's default, a backslash on MySQL and none on SQLite
     */
    public function textLike(string $column, string $pattern, string $escape = '', bool $negated = false): string;

    /** Whether two tables may each have an index of one name (MySQL), or the name is one for the whole database (SQLite). */
    public function namesIndexesPerTable(): bool;
}
