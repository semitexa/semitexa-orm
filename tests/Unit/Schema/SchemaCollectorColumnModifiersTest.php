<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\DatabaseType;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Adapter\SqliteType;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;

#[FromTable(name: 'modifier_mistakes')]
final readonly class ColumnModifierMistakesModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: MySqlType::Decimal)]
        public string $price,
        #[Column(type: MySqlType::Decimal, precision: 10)]
        public string $tax,
        #[Column(type: MySqlType::Int, length: 50)]
        public int $count,
        #[Column(type: MySqlType::Varchar, precision: 8, scale: 2)]
        public string $code,
        #[Column(type: MySqlType::Datetime, length: 6)]
        public \DateTimeImmutable $at,
    ) {}
}

#[FromTable(name: 'modifier_mistakes_sqlite')]
final readonly class SqliteColumnModifierMistakesModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: SqliteType::Int)]
        public int $id,
        #[Column(type: SqliteType::Decimal, scale: 2)]
        public float $price,
        #[Column(type: SqliteType::Text, length: 100)]
        public string $body,
    ) {}
}

#[FromTable(name: 'modifier_well_declared')]
final readonly class WellDeclaredModifiersModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'uuid')]
        #[Column(type: MySqlType::Binary, length: 16)]
        public string $id,
        #[Column(type: MySqlType::Decimal, precision: 10, scale: 2)]
        public string $price,
        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $name,
        #[Column(type: MySqlType::Char, length: 2)]
        public string $country,
        #[Column(type: MySqlType::Int)]
        public int $count,
    ) {}
}

/** A type of the application's own, rendering a length into its canonical name. */
final class CustomVarcharType implements DatabaseType
{
    public function toSql(?int $length = null, ?int $precision = null, ?int $scale = null): string
    {
        return MySqlType::Varchar->toSql($length);
    }

    public function canonicalName(?int $length = null, ?int $precision = null, ?int $scale = null): string
    {
        return MySqlType::Varchar->canonicalName($length);
    }
}

#[FromTable(name: 'modifier_custom_type')]
final readonly class CustomTypeModifiersModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: new CustomVarcharType(), length: 64)]
        public string $code,
    ) {}
}

/**
 * A #[Column] modifier the type does not render was dropped without a word,
 * and a Decimal without precision or scale was DECIMAL(10,0), which stored
 * 19.99 as 20. Each is an error naming property, class and modifier now.
 */
final class SchemaCollectorColumnModifiersTest extends TestCase
{
    #[Test]
    public function every_dropped_or_missing_modifier_is_an_error_naming_it(): void
    {
        $at = static fn (string $property): string => "Property '{$property}' in '" . ColumnModifierMistakesModel::class . "'";

        self::assertSame([
            $at('price') . ': a decimal column needs both precision and scale (precision: 10, scale: 2 for money); without them MySQL makes it DECIMAL(10,0), which rounds to whole numbers.',
            $at('tax') . ': a decimal column needs both precision and scale (precision: 10, scale: 2 for money); without them MySQL makes it DECIMAL(10,0), which rounds to whole numbers.',
            $at('count') . ": length is for a varchar, char or binary column; type 'int' does not use it.",
            $at('code') . ": precision is for a decimal column; type 'varchar' does not use it.",
            $at('code') . ": scale is for a decimal column; type 'varchar' does not use it.",
            $at('at') . ": length is for a varchar, char or binary column; type 'datetime' does not use it.",
        ], self::errors(ColumnModifierMistakesModel::class, 'mysql'));
    }

    #[Test]
    public function the_same_rule_holds_for_sqlite_types(): void
    {
        $at = static fn (string $property): string => "Property '{$property}' in '" . SqliteColumnModifierMistakesModel::class . "'";

        self::assertSame([
            $at('price') . ': a decimal column needs both precision and scale (precision: 10, scale: 2 for money); without them MySQL makes it DECIMAL(10,0), which rounds to whole numbers.',
            $at('body') . ": length is for a varchar, char or binary column; type 'text' does not use it.",
        ], self::errors(SqliteColumnModifierMistakesModel::class, 'sqlite'));
    }

    #[Test]
    public function modifiers_a_type_renders_pass(): void
    {
        $collector = self::collector(WellDeclaredModifiersModel::class, 'mysql');
        $tables = $collector->collect();

        self::assertArrayHasKey('modifier_well_declared', $tables, 'the model was collected, not skipped');
        self::assertSame(['id', 'price', 'name', 'country', 'count'], array_keys($tables['modifier_well_declared']->getColumns()));
        self::assertSame([], $collector->getErrors());
    }

    #[Test]
    public function a_custom_type_renders_its_own_modifiers_and_is_left_alone(): void
    {
        $collector = self::collector(CustomTypeModifiersModel::class, 'mysql');
        $tables = $collector->collect();

        self::assertArrayHasKey('modifier_custom_type', $tables, 'the model was collected, not skipped');
        self::assertSame(['id', 'code'], array_keys($tables['modifier_custom_type']->getColumns()));
        self::assertSame([], $collector->getErrors());
    }

    /**
     * @param class-string $model
     * @return list<string>
     */
    private static function errors(string $model, string $driver): array
    {
        $collector = self::collector($model, $driver);
        $collector->collect();

        return array_values($collector->getErrors());
    }

    /** @param class-string $model */
    private static function collector(string $model, string $driver): SchemaCollector
    {
        $discovery = (new self('errors'))->createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn([$model]);

        return new SchemaCollector(classDiscovery: $discovery, driver: $driver);
    }
}
