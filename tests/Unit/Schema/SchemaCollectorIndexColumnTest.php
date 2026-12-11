<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Domain\Model\IndexDefinition;
use Semitexa\Orm\Tests\Fixture\Schema\IndexTypoModel;
use Semitexa\Orm\Tests\Fixture\Schema\IndexValidModel;

/**
 * An #[Index] on a column the table lacks was only a warning. MySQL then
 * refused the CREATE INDEX at sync; SQLite, reading the double-quoted unknown
 * name as a string literal, built an index on a constant and said nothing.
 * It is an error now, so orm:sync, orm:diff and ai:verify refuse it before any
 * SQL is built, on every driver.
 */
final class SchemaCollectorIndexColumnTest extends TestCase
{
    /** @param list<class-string> $classes */
    private function collector(array $classes): SchemaCollector
    {
        $discovery = $this->createMock(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn($classes);
        $collector = new SchemaCollector(classDiscovery: $discovery);
        $collector->collect();

        return $collector;
    }

    #[Test]
    public function an_index_on_an_unknown_column_is_an_error_naming_the_class_the_index_and_the_columns(): void
    {
        $collector = $this->collector([IndexTypoModel::class]);

        self::assertSame(
            ["Table 'index_typo_items': #[Index(columns: ['id', 'titel'])] on " . IndexTypoModel::class
                . " names column 'titel', which the table does not have. Its columns: id, title."],
            $collector->getErrors(),
        );
        self::assertSame([], $collector->getWarnings());
    }

    #[Test]
    public function indexes_naming_the_table_s_columns_in_any_case_are_collected_without_an_error(): void
    {
        $discovery = $this->createMock(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn([IndexValidModel::class]);
        $collector = new SchemaCollector(classDiscovery: $discovery);
        $tables = $collector->collect();

        $columns = array_map(static fn (IndexDefinition $index): array => $index->columns, $tables['index_valid_items']->getIndexes());
        self::assertSame([['title'], ['ID', 'Title']], $columns);
        self::assertSame([], $collector->getErrors());
    }
}
