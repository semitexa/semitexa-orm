<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Domain\Enum\ForeignKeyAction;
use Semitexa\Orm\Domain\Model\ForeignKeyDefinition;
use Semitexa\Orm\Domain\Model\RelationDefinition;
use Semitexa\Orm\Tests\Fixture\Schema\RelationCustomerModel;
use Semitexa\Orm\Tests\Fixture\Schema\RelationOrderModel;
use Semitexa\Orm\Tests\Fixture\Schema\ShelfAuthorModel;
use Semitexa\Orm\Tests\Fixture\Schema\ShelfBookLoanModel;
use Semitexa\Orm\Tests\Fixture\Schema\ShelfBookModel;
use Semitexa\Orm\Tests\Fixture\Schema\ShelfBookSliceModel;
use Semitexa\Orm\Tests\Fixture\Schema\ShelfReaderModel;

/**
 * A relation's declared foreign-key actions reach the foreign key the schema
 * builds. They were read off an array whose hand-written shape had lost them
 * and whose reader called them strings.
 */
final class SchemaCollectorRelationsTest extends TestCase
{
    /** @param list<string> $classes */
    private function collect(array $classes): SchemaCollector
    {
        $discovery = $this->createMock(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn($classes);

        return new SchemaCollector(classDiscovery: $discovery);
    }

    #[Test]
    public function a_relation_is_a_typed_definition_carrying_its_actions(): void
    {
        $tables = $this->collect([RelationOrderModel::class, RelationCustomerModel::class])->collect();

        self::assertEquals(
            ['customer' => new RelationDefinition('belongs_to', RelationCustomerModel::class, 'customer_id', ForeignKeyAction::Cascade, ForeignKeyAction::NoAction)],
            $tables['relation_orders']->getRelations(),
        );
    }

    #[Test]
    public function the_foreign_key_takes_the_actions_the_relation_declares(): void
    {
        $tables = $this->collect([RelationOrderModel::class, RelationCustomerModel::class])->collect();

        $fks = $tables['relation_orders']->getForeignKeys();
        self::assertCount(1, $fks);
        self::assertSame(
            ['customer_id', 'relation_customers', 'id', ForeignKeyAction::Cascade, ForeignKeyAction::NoAction],
            [$fks[0]->column, $fks[0]->referencedTable, $fks[0]->referencedColumn, $fks[0]->onDelete, $fks[0]->onUpdate],
        );
    }

    /** tk-orm-shared-column-ledger-misses-two-disagreements */
    #[Test]
    public function what_a_relation_says_of_its_key_and_the_schema_has_otherwise_is_named(): void
    {
        $collector = $this->collect([ShelfReaderModel::class, ShelfAuthorModel::class, ShelfBookSliceModel::class, ShelfBookModel::class]);
        $keys = array_column(array_map(static fn (ForeignKeyDefinition $key): array => [$key->column, "{$key->onDelete->value}, {$key->onUpdate->value}"], $collector->collect()['shelf_books']->getForeignKeys()), 1, 0);
        $said = "The foreign key '%s' of table 'shelf_books' is declared in two ways: %s in %s, %s in %s. The schema has it as %5\$s does, the last one; declare it the same in both.";

        self::assertSame(['author_id' => 'NO ACTION, CASCADE', 'READER_ID' => 'RESTRICT, RESTRICT'], $keys, 'one key of a column');
        self::assertSame([
            sprintf($said, 'author_id', 'ON DELETE CASCADE, ON UPDATE RESTRICT', ShelfBookModel::class . '::$author', 'ON DELETE NO ACTION, ON UPDATE CASCADE', ShelfBookSliceModel::class . '::$writer'),
            sprintf($said, 'reader_id', 'ON DELETE CASCADE, ON UPDATE CASCADE', ShelfBookModel::class . '::$reader', 'ON DELETE RESTRICT by default, ON UPDATE RESTRICT by default', ShelfReaderModel::class . '::$books'),
        ], array_values(array_filter($collector->getWarnings(), static fn (string $warning): bool => !str_starts_with($warning, 'Column '))));
    }

    /** The table keeps one relation of a name: of two models with a $reader the last one's, and the key of the other was not made. */
    #[Test]
    public function a_relation_whose_key_the_schema_does_not_have_is_named(): void
    {
        $collector = $this->collect([ShelfReaderModel::class, ShelfBookLoanModel::class, ShelfBookModel::class]);
        $keys = array_map(static fn (ForeignKeyDefinition $key): string => $key->column, $collector->collect()['shelf_books']->getForeignKeys());

        self::assertSame(['READER_ID'], $keys, 'as the last side writes it');
        self::assertContains('Relation ' . ShelfBookLoanModel::class . "::\$reader has no foreign key in the schema: another model of table 'shelf_books' has a relation of the same name over another column, and it is the one taken. Give one of the two another name.", $collector->getWarnings());
    }

    #[Test]
    public function two_relations_that_point_one_column_at_two_tables_are_named(): void
    {
        $collector = $this->collect([ShelfReaderModel::class, ShelfAuthorModel::class, ShelfBookLoanModel::class]);
        $keys = $collector->collect()['shelf_books']->getForeignKeys();
        [$one, $last] = [ShelfBookLoanModel::class . '::$reader', ShelfBookLoanModel::class . '::$lentToAuthor'];

        self::assertContains(['lent_to', 'shelf_authors', 'SET NULL'], array_map(static fn (ForeignKeyDefinition $key): array => [$key->column, $key->referencedTable, $key->onDelete->value], $keys), 'a column that may be empty is emptied, unless told otherwise');
        self::assertContains("The foreign key 'lent_to' of table 'shelf_books' is declared in two ways: to 'shelf_readers' in {$one}, to 'shelf_authors' in {$last}. The schema has it as {$last} does, the last one; declare it the same in both.", $collector->getWarnings());
    }

    /** Of a pivot each key goes to its own table, and what the relation says is of both. */
    #[Test]
    public function a_pivot_has_a_key_to_each_side(): void
    {
        $collector = $this->collect([ShelfAuthorModel::class, ShelfBookLoanModel::class]);
        $keys = $collector->collect()['shelf_editors']->getForeignKeys();

        self::assertSame(
            [['book_id', 'shelf_books', 'CASCADE', 'RESTRICT'], ['editor_id', 'shelf_authors', 'CASCADE', 'RESTRICT']],
            array_map(static fn (ForeignKeyDefinition $key): array => [$key->column, $key->referencedTable, $key->onDelete->value, $key->onUpdate->value], $keys),
        );
        self::assertSame([], $collector->getWarnings());
    }

    /** The author's side comes first and says nothing of ON DELETE: the book's side is what the schema has. */
    #[Test]
    public function a_side_that_leaves_an_action_to_the_default_disagrees_with_nobody(): void
    {
        $collector = $this->collect([ShelfBookModel::class, ShelfAuthorModel::class]);
        $keys = $collector->collect()['shelf_books']->getForeignKeys();

        self::assertSame([ForeignKeyAction::Cascade], array_map(static fn (ForeignKeyDefinition $key): ForeignKeyAction => $key->onDelete, $keys));
        self::assertSame([], $collector->getWarnings());
    }

    #[Test]
    public function a_discovered_class_that_does_not_load_is_an_error_not_a_crash(): void
    {
        $collector = $this->collect(['Semitexa\\Orm\\Tests\\Fixture\\Schema\\NoSuchModel', RelationCustomerModel::class]);
        $tables = $collector->collect();

        self::assertArrayHasKey('relation_customers', $tables);
        self::assertSame(["Class 'Semitexa\\Orm\\Tests\\Fixture\\Schema\\NoSuchModel' carries #[FromTable] but cannot be loaded."], $collector->getErrors());
    }
}
