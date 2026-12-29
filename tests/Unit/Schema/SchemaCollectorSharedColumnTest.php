<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Domain\Model\TableDefinition;
use Semitexa\Orm\Tests\Fixture\Schema\NoteOfTwoModel;
use Semitexa\Orm\Tests\Fixture\Schema\NoteOfTwoSliceModel;
use Semitexa\Orm\Tests\Fixture\Schema\SharedColumnBaseModel;
use Semitexa\Orm\Tests\Fixture\Schema\SharedColumnSliceModel;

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
        self::assertSame(['id', 'made_at', 'title', 'state', 'code', 'open', 'tenant_id', 'pages'], array_keys($columns));
        self::assertSame([true, 32, 'new'], [$columns['made_at']->nullable, $columns['title']->length, $columns['state']->default], 'as NoteOfTwoModel has them, the first by name');
    }

    #[Test]
    public function what_two_models_say_differently_is_named(): void
    {
        [, $warnings] = self::collected([NoteOfTwoSliceModel::class, SharedColumnBaseModel::class, NoteOfTwoModel::class]); // the second has a table of its own, with an id too
        [$one, $other] = [NoteOfTwoModel::class, NoteOfTwoSliceModel::class];

        self::assertSame(array_map(
            static fn (array $said): string => "Column '{$said[0]}' of table 'notes_of_two' is declared in two ways: {$said[1]} in {$one}, {$said[2]} in {$other}. The schema has it as {$one} does, the first by name; declare it the same in both.",
            [
                ['id', 'primary key (manual)', 'primary key (auto)'],
                ['made_at', 'NULL', 'NOT NULL'],
                ['title', 'varchar(32), NOT NULL', 'varchar(64), NULL'],
                ['state', "default 'new'", 'no default'],
                ['tenant_id', 'NOT NULL', 'NULL'],
            ],
        ), $warnings);
    }

    #[Test]
    public function models_that_agree_are_no_warning(): void
    {
        self::assertSame([], self::collected([SharedColumnSliceModel::class, SharedColumnBaseModel::class])[1]);
    }
}
