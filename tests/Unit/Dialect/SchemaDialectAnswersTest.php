<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Dialect;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\MysqlDialect;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Adapter\SqliteDialect;
use Semitexa\Orm\Adapter\SqliteType;

/**
 * The schema answers SchemaCollector and SchemaReset used to pick by comparing the
 * driver to 'sqlite' (tk-orm-dialect-layer, step 6): the same SQL and types, now
 * asked of the dialect.
 */
final class SchemaDialectAnswersTest extends TestCase
{
    #[Test]
    public function each_dialect_names_its_default_column_types(): void
    {
        self::assertSame(MySqlType::Varchar, (new MysqlDialect())->defaultStringType());
        self::assertSame(MySqlType::Int, (new MysqlDialect())->integerType());
        self::assertSame(SqliteType::Varchar, (new SqliteDialect())->defaultStringType());
        self::assertSame(SqliteType::Int, (new SqliteDialect())->integerType());
    }

    #[Test]
    public function each_dialect_lists_only_its_own_tables(): void
    {
        self::assertSame(
            ["SELECT TABLE_NAME AS t FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = :db AND TABLE_TYPE = 'BASE TABLE'", ['db' => 'app']],
            (new MysqlDialect())->tablesQuery('app'),
        );
        self::assertSame(
            ["SELECT name AS t FROM sqlite_master WHERE type = 'table' AND name NOT GLOB 'sqlite_*'", []],
            (new SqliteDialect())->tablesQuery('/var/db.sqlite'),
            'SQLite binds nothing: a :db it does not use would be refused',
        );
    }

    #[Test]
    public function each_dialect_switches_foreign_key_checks_its_own_way(): void
    {
        self::assertSame('SET FOREIGN_KEY_CHECKS = 0', (new MysqlDialect())->foreignKeyChecks(false));
        self::assertSame('SET FOREIGN_KEY_CHECKS = 1', (new MysqlDialect())->foreignKeyChecks(true));
        self::assertSame('PRAGMA foreign_keys = OFF', (new SqliteDialect())->foreignKeyChecks(false));
        self::assertSame('PRAGMA foreign_keys = ON', (new SqliteDialect())->foreignKeyChecks(true));
        self::assertTrue((new MysqlDialect())->dropsForeignKeysBeforeTables());
        self::assertFalse((new SqliteDialect())->dropsForeignKeysBeforeTables());
        self::assertTrue((new MysqlDialect())->hasComments());
        self::assertFalse((new SqliteDialect())->hasComments());
        self::assertTrue((new MysqlDialect())->namesIndexesPerTable());
        self::assertFalse((new SqliteDialect())->namesIndexesPerTable());
    }
}
