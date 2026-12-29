<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\DatabaseType;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Adapter\SqliteType;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Application\Service\Schema\SharedColumnLedger;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Orm\Domain\Model\TableDefinition;
use Semitexa\Orm\Tests\Fixture\Schema\NoteOfTwoModel;
use Semitexa\Orm\Tests\Fixture\Schema\NoteOfTwoSliceModel;
use Semitexa\Orm\Tests\Fixture\Schema\NoteOfTwoTenantModel;
use Semitexa\Orm\Tests\Fixture\Schema\OwnTenantColumnModel;
use Semitexa\Orm\Tests\Fixture\Schema\SharedColumnBaseModel;
use Semitexa\Orm\Tests\Fixture\Schema\SharedColumnSliceModel;
use Semitexa\Orm\Tests\Fixture\Schema\ShelfBookModel;
use Semitexa\Orm\Tests\Fixture\Schema\ShelfBookSliceModel;

/**
 * tk-orm-two-models-of-one-table-disagree: of two models of one table the one whose file was found
 * first had its way, and nobody was told. `orm:sync` planned created_at NULL -> NOT NULL on one
 * machine and nothing on another.
 */
final class SchemaCollectorSharedColumnTest extends TestCase
{
    /**
     * @param list<class-string> $classes in the order they are found
     * @return array{array<string, TableDefinition>, list<string>} the schema and the warnings
     */
    private static function collected(array $classes): array
    {
        $discovery = self::createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn($classes);
        $collector = new SchemaCollector(classDiscovery: $discovery);
        $tables = $collector->collect();
        self::assertSame([], $collector->getErrors());

        return [$tables, array_values($collector->getWarnings())];
    }

    #[Test]
    public function the_schema_is_the_same_whichever_model_is_found_first(): void
    {
        [$tables, $warnings] = self::collected([NoteOfTwoModel::class, NoteOfTwoSliceModel::class]);
        $columns = $tables['notes_of_two']->getColumns();

        self::assertEquals([$tables, $warnings], self::collected([NoteOfTwoSliceModel::class, NoteOfTwoModel::class]));
        self::assertSame(['id', 'made_at', 'title', 'state', 'code', 'open', 'rank', 'tenant_id', 'pages'], array_keys($columns));
        self::assertSame([true, 32, 'new'], [$columns['made_at']->nullable, $columns['title']->length, $columns['state']->default], 'as NoteOfTwoModel has them, the first by name');
    }

    #[Test]
    public function what_two_models_say_differently_is_named(): void
    {
        [, $warnings] = self::collected([NoteOfTwoTenantModel::class, NoteOfTwoSliceModel::class, SharedColumnBaseModel::class, NoteOfTwoModel::class]); // the first agrees with the last, the third has a table of its own, with an id too
        [$one, $other] = [NoteOfTwoModel::class, NoteOfTwoSliceModel::class];

        self::assertSame(array_map(
            static fn (array $said): string => "Column '{$said[0]}' of table 'notes_of_two' is declared in two ways: {$said[1]} in {$one}, {$said[2]} in {$other}. The schema has it as {$one} does, the first by name; declare it the same in both.",
            [
                ['id', 'primary key (given by the application)', 'primary key (numbered by the database)'],
                ['made_at', 'NULL', 'NOT NULL'],
                ['title', 'varchar(32), NOT NULL', 'varchar(64), NULL'],
                ['state', "default 'new'", 'no default'],
                ['tenant_id', 'NOT NULL', 'NULL'],
            ],
        ), $warnings);
    }

    #[Test]
    public function a_tenant_column_that_is_only_implied_is_compared_with_a_declared_one_before_it(): void
    {
        [$tables, $warnings] = self::collected([NoteOfTwoTenantModel::class, NoteOfTwoSliceModel::class]);

        self::assertTrue($tables['notes_of_two']->getColumn('tenant_id')?->nullable, 'as the first by name declares it');
        self::assertCount(2, $warnings);
        self::assertStringContainsString("Column 'tenant_id' of table 'notes_of_two' is declared in two ways: NULL in " . NoteOfTwoSliceModel::class . ', NOT NULL in ' . NoteOfTwoTenantModel::class, $warnings[1]);
    }

    #[Test]
    public function a_column_that_only_one_model_calls_deprecated_is_named(): void
    {
        [$tables, $warnings] = self::collected([ShelfBookSliceModel::class, ShelfBookModel::class]);
        [$one, $other] = [ShelfBookModel::class, ShelfBookSliceModel::class];

        self::assertTrue($tables['shelf_books']->getColumn('pages')?->isDeprecated);
        // Not the keys, which neither model has the database count, nor the default: 0 and '0' are one in a column of numbers.
        self::assertSame(["Column 'pages' of table 'shelf_books' is declared in two ways: deprecated in {$one}, not deprecated in {$other}. The schema has it as {$one} does, the first by name; declare it the same in both."], $warnings);
    }

    /** @param list<string> $expected */
    #[Test]
    #[TestWith([MySqlType::Int, 0, '0', []])]
    #[TestWith([MySqlType::Boolean, false, '0', []])]
    #[TestWith([MySqlType::Varchar, 1, true, []])]
    #[TestWith([SqliteType::Blob, false, 0, []])]
    #[TestWith([MySqlType::Varchar, 0.5, '0.5', []])]
    #[TestWith([MySqlType::Varchar, 1.0, 1, []])]
    #[TestWith([MySqlType::Decimal, 1.2e-7, '1.2E-7', []])]
    #[TestWith([MySqlType::Float, 1.2e-7, '1.2E-7', []])]
    #[TestWith([MySqlType::Double, 1.2e-7, '1.2E-7', []])]
    #[TestWith([SqliteType::Double, 1.2e-7, '1.2E-7', []])]
    #[TestWith([SqliteType::Bigint, 1.0e25, '1.0E+25', []])]
    #[TestWith([SqliteType::Blob, 0.5, '0.5', ['default 0.5', "default '0.5'"]])]
    #[TestWith([MySqlType::Int, 0, '00', ["default '0'", "default '00'"]])]
    #[TestWith([SqliteType::Text, 1.2e-7, '1.2E-7', ['default 1.2E-7', "default '1.2E-7'"]])] // kept there as 1.2e-07
    #[TestWith([SqliteType::Blob, 0, '0', ['default 0', "default '0'"]])] // SQLite keeps a number and a text apart there
    public function a_default_is_another_one_only_where_the_database_has_another(DatabaseType $type, mixed $one, mixed $other, array $expected): void
    {
        $warnings = [];
        $ledger = new SharedColumnLedger();
        foreach (['A' => $one, 'B' => $other] as $model => $default) {
            $ledger->check('notes', new ColumnDefinition(name: 'rank', type: $type, phpType: 'mixed', nullable: false, default: $default), $model, $warnings);
        }

        self::assertSame($expected === [] ? [] : ["Column 'rank' of table 'notes' is declared in two ways: {$expected[0]} in A, {$expected[1]} in B. The schema has it as A does, the first by name; declare it the same in both."], $warnings);
    }

    /** The database numbers Int and Bigint keys: 'auto' on another type is as good as 'manual'. */
    #[Test]
    #[TestWith([MySqlType::Int, true])]
    #[TestWith([MySqlType::Bigint, true])]
    #[TestWith([SqliteType::Int, true])]
    #[TestWith([SqliteType::Bigint, true])]
    #[TestWith([MySqlType::Varchar, false])]
    #[TestWith([SqliteType::Text, false])]
    #[TestWith([MySqlType::SmallInt, false])]
    public function a_key_is_another_one_only_where_the_database_counts_it(DatabaseType $type, bool $named): void
    {
        $warnings = [];
        $ledger = new SharedColumnLedger();
        foreach (['auto', 'manual'] as $strategy) {
            $ledger->check('notes', new ColumnDefinition(name: 'id', type: $type, phpType: 'mixed', nullable: false, isPrimaryKey: true, pkStrategy: $strategy), $strategy, $warnings);
        }

        self::assertCount($named ? 1 : 0, $warnings);
    }

    /** A default that is an object is written as a text is. */
    #[Test]
    public function an_object_for_a_default_is_a_text(): void
    {
        $zero = new class implements \Stringable { public function __toString(): string { return '0'; } };
        foreach ([[$zero, '0', 0], [$zero, 0, 1]] as [$one, $other, $expected]) {
            $warnings = [];
            $ledger = new SharedColumnLedger();
            foreach ([$one, $other] as $model => $default) {
                $ledger->check('notes', new ColumnDefinition(name: 'data', type: SqliteType::Blob, phpType: 'mixed', nullable: false, default: $default), "M{$model}", $warnings);
            }
            self::assertCount($expected, $warnings);
        }
    }

    /** A model with a tenant column of its own does not disagree with what its #[TenantScoped] would imply. */
    #[Test]
    public function models_that_agree_are_no_warning(): void
    {
        [$tables, $warnings] = self::collected([SharedColumnSliceModel::class, SharedColumnBaseModel::class, OwnTenantColumnModel::class]);

        self::assertSame(['id', 'status'], array_keys($tables['shared_column_items']->getColumns()));
        self::assertSame([], $warnings);
    }
}
