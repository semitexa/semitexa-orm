<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Domain\Enum\DdlOperationType;
use Semitexa\Orm\Domain\Enum\ForeignKeyAction;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Orm\Domain\Model\DbColumnState;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Domain\Model\ForeignKeyDefinition;
use Semitexa\Orm\Domain\Model\IndexDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;
use Semitexa\Orm\Domain\Model\TableDefinition;

final class SyncEngineOrderTest extends TestCase
{
    /**
     * While a foreign key stands MySQL changes no type of its columns (3780), drops none of them (1828) nor its index
     * (1553), and has its name taken (1826). It went last, so a sync that had one to drop stopped before that, each time.
     */
    #[Test]
    public function a_foreign_key_goes_before_all_that_it_stands_in_the_way_of(): void
    {
        $diff = new SchemaDiff();
        $diff->addDropColumn('orders', 'city_id', 'SEMITEXA_DEPRECATED', new DbColumnState('city_id', 'int', 'int', true, null, false, false, null, 10, 0, 'SEMITEXA_DEPRECATED'));
        $diff->addDropIndex('orders', 'idx_orders_city_id');
        $diff->addForeignKey(new ForeignKeyDefinition('orders', 'customer_id', 'customers', 'id', ForeignKeyAction::Cascade, ForeignKeyAction::Restrict));
        $diff->addAlterColumn('orders', new ColumnDefinition(name: 'customer_id', type: MySqlType::Bigint, phpType: 'int', nullable: true), ['type: int → bigint']);
        $diff->addDropForeignKey('orders', 'fk_orders_customer_id');

        $plan = (new SyncEngine($this->createStub(DatabaseAdapterInterface::class)))->buildPlan($diff);

        self::assertSame(
            [DdlOperationType::DropForeignKey, DdlOperationType::AlterColumn, DdlOperationType::AddForeignKey, DdlOperationType::DropIndex, DdlOperationType::DropColumn],
            array_map(static fn (DdlOperation $operation): DdlOperationType => $operation->type, $plan->getOperations()),
        );
    }

    /**
     * MySQL lets no index go that a foreign key rests on until another one serves the key (1553), and the added one may be
     * the one that does. Replaced first, it stopped every sync before the new one was made. SQLite knows no such rule.
     */
    #[Test]
    public function on_mysql_an_added_index_is_made_before_another_is_replaced_or_dropped(): void
    {
        $diff = new SchemaDiff();
        $diff->addDropIndex('books', 'idx_place');
        $diff->addAddIndex('books', new IndexDefinition(['title'], false, 'idx_place'), 'idx_place');
        $diff->addDropIndex('books', 'idx_old');
        $diff->addAddIndex('books', new IndexDefinition(['shelf_id'], false, 'idx_shelf'), 'idx_shelf');

        self::assertSame([
            'ALTER TABLE `books` ADD INDEX `idx_shelf` (`shelf_id`)',
            'ALTER TABLE `books` DROP INDEX `idx_place`, ADD INDEX `idx_place` (`title`)',
            'ALTER TABLE `books` DROP INDEX `idx_old`',
        ], (new SyncEngine($this->createStub(DatabaseAdapterInterface::class)))->buildPlan($diff)->toSqlStatements(includeDestructive: true));
        self::assertSame([
            'DROP INDEX "idx_place"',
            'CREATE INDEX "idx_place" ON "books" ("title")',
            'DROP INDEX "idx_old"',
            'CREATE INDEX "idx_shelf" ON "books" ("shelf_id")',
        ], (new SyncEngine(new SqliteAdapter('sqlite::memory:')))->buildPlan($diff)->toSqlStatements(includeDestructive: true));
    }

    /** MySQL takes away with the addition what it had made for a key that is gone, and a DROP after it finds nothing (1091). */
    #[Test]
    public function on_mysql_an_index_made_for_a_key_is_dropped_before_any_is_added(): void
    {
        $diff = new SchemaDiff();
        $diff->addDropIndex('books', 'idx_old');
        $diff->addDropIndex('books', 'fk_books_shelf_id');
        $diff->markIndexMadeForAKey('books', 'fk_books_shelf_id');
        $diff->addAddIndex('books', new IndexDefinition(['shelf_id', 'place'], false, 'idx_shelf'), 'idx_shelf');

        self::assertSame([
            'ALTER TABLE `books` DROP INDEX `fk_books_shelf_id`',
            'ALTER TABLE `books` ADD INDEX `idx_shelf` (`shelf_id`, `place`)',
            'ALTER TABLE `books` DROP INDEX `idx_old`',
        ], (new SyncEngine($this->createStub(DatabaseAdapterInterface::class)))->buildPlan($diff)->toSqlStatements(includeDestructive: true));
    }

    /** One name to the server, whatever its letters: added before the other had gone, it would be there twice (1061). */
    #[Test]
    public function an_index_that_takes_the_name_of_another_in_other_letters_replaces_it(): void
    {
        $diff = new SchemaDiff();
        $diff->addDropIndex('books', 'IDX_Place');
        $diff->addAddIndex('books', new IndexDefinition(['title'], true, 'idx_place'), 'idx_place');

        self::assertSame(
            ['ALTER TABLE `books` DROP INDEX `IDX_Place`, ADD UNIQUE INDEX `idx_place` (`title`)'],
            (new SyncEngine($this->createStub(DatabaseAdapterInterface::class)))->buildPlan($diff)->toSqlStatements(includeDestructive: true),
        );
    }

    /** MySQL 8 reads the REFERENCES of a column and makes no foreign key of it, without a word: there the key is made apart. */
    #[Test]
    public function on_mysql_a_new_column_and_its_foreign_key_are_two_statements(): void
    {
        $diff = new SchemaDiff();
        $diff->addAddColumn('orders', new ColumnDefinition(name: 'customer_id', type: MySqlType::Bigint, phpType: 'int', nullable: true));
        $diff->addForeignKey(new ForeignKeyDefinition('orders', 'customer_id', 'customers', 'id', ForeignKeyAction::SetNull, ForeignKeyAction::Cascade));

        self::assertSame([
            'ALTER TABLE `orders` ADD COLUMN `customer_id` BIGINT NULL DEFAULT NULL',
            'ALTER TABLE `orders` ADD CONSTRAINT `fk_orders_customer_id` FOREIGN KEY (`customer_id`) REFERENCES `customers`(`id`) ON DELETE SET NULL ON UPDATE CASCADE',
        ], (new SyncEngine($this->createStub(DatabaseAdapterInterface::class)))->buildPlan($diff)->toSqlStatements());
    }

    /**
     * What a sync does with a key that becomes another one, and what of it waits for --allow-destructive. Without the flag
     * there is no moment at which neither of the two is in force: the next statement may be the one that fails.
     *
     * @param list<string> $done
     */
    #[Test]
    #[DataProvider('replacedKeys')]
    public function a_key_that_becomes_another_is_replaced_by_one_statement_or_waits(SchemaDiff $diff, array $done): void
    {
        $diff->addReplacedForeignKey('fk_old', new ForeignKeyDefinition('orders', 'customer_id', 'customers', 'id', ForeignKeyAction::Cascade, ForeignKeyAction::Restrict, 'fk_new'), ['ON DELETE: X → Y'], ['buyers', 'number']);

        $plan = (new SyncEngine($this->createStub(DatabaseAdapterInterface::class)))->buildPlan($diff);

        self::assertFalse($diff->isEmpty());
        self::assertSame($done, array_map(static fn (DdlOperation $operation): string => ($operation->isDestructive ? 'held back: ' : '') . $operation->sql, $plan->getOperations()));
    }

    /** @param array{string, string, MySqlType, string} ...$columns table, column, its type, what changes */
    private static function altered(array ...$columns): SchemaDiff
    {
        $diff = new SchemaDiff();
        foreach ($columns as [$table, $name, $type, $change]) {
            $diff->addAlterColumn($table, new ColumnDefinition(name: $name, type: $type, phpType: 'int', nullable: str_ends_with($change, '→ NULL')), [$change]);
        }

        return $diff;
    }

    /** @return iterable<string, array{SchemaDiff, list<string>}> */
    public static function replacedKeys(): iterable
    {
        $replace = 'DROP FOREIGN KEY `fk_old`, ADD CONSTRAINT `fk_new` FOREIGN KEY (`customer_id`) REFERENCES `customers`(`id`) ON DELETE CASCADE ON UPDATE RESTRICT';
        $drop = 'held back: ALTER TABLE `orders` DROP FOREIGN KEY `fk_old`';
        $add = 'held back: ALTER TABLE `orders` ADD CONSTRAINT `fk_new` FOREIGN KEY (`customer_id`) REFERENCES `customers`(`id`) ON DELETE CASCADE ON UPDATE RESTRICT';

        yield 'nothing else changes' => [new SchemaDiff(), ["ALTER TABLE `orders` {$replace}"]];
        yield 'its column has to have a value from now on' => [self::altered(['orders', 'customer_id', MySqlType::Bigint, 'nullable: NULL → NOT NULL']), [
            "ALTER TABLE `orders` MODIFY COLUMN `customer_id` BIGINT NOT NULL, {$replace}",
        ]];
        yield 'its column may be empty from now on' => [self::altered(['orders', 'customer_id', MySqlType::Bigint, 'nullable: NOT NULL → NULL']), [
            "ALTER TABLE `orders` MODIFY COLUMN `customer_id` BIGINT NULL DEFAULT NULL, {$replace}",
        ]];
        yield 'its column gets a wider type' => [self::altered(['orders', 'Customer_ID', MySqlType::Bigint, 'type: int → bigint']), [
            "ALTER TABLE `orders` MODIFY COLUMN `Customer_ID` BIGINT NOT NULL, {$replace}",
        ]];
        yield 'its column gets a narrower type' => [self::altered(['orders', 'customer_id', MySqlType::Int, 'type: bigint → int']), [
            "held back: ALTER TABLE `orders` MODIFY COLUMN `customer_id` INT NOT NULL, {$replace}",
        ]];
        yield 'the column it points at gets a wider type' => [self::altered(['customers', 'ID', MySqlType::Bigint, 'type: int → bigint']), [
            $drop, 'held back: ALTER TABLE `customers` MODIFY COLUMN `ID` BIGINT NOT NULL', $add,
        ]];
        yield 'a column of a table that differs from it in a capital' => [self::altered(['Customers', 'id', MySqlType::Bigint, 'type: int → bigint']), [
            "ALTER TABLE `orders` {$replace}", 'ALTER TABLE `Customers` MODIFY COLUMN `id` BIGINT NOT NULL',
        ]];
        yield 'the column it has pointed at gets a wider type' => [self::altered(['buyers', 'number', MySqlType::Bigint, 'type: int → bigint']), [
            $drop, 'held back: ALTER TABLE `buyers` MODIFY COLUMN `number` BIGINT NOT NULL', $add,
        ]];
        yield 'both of its columns get a wider type' => [self::altered(['orders', 'customer_id', MySqlType::Bigint, 'type: int → bigint'], ['customers', 'id', MySqlType::Bigint, 'type: int → bigint']), [
            $drop, 'held back: ALTER TABLE `orders` MODIFY COLUMN `customer_id` BIGINT NOT NULL', 'held back: ALTER TABLE `customers` MODIFY COLUMN `id` BIGINT NOT NULL', $add,
        ]];
        yield 'what the old key lets change does not wait with it' => [self::altered(
            ['customers', 'id', MySqlType::Bigint, 'type: int → bigint'],
            ['orders', 'customer_id', MySqlType::Bigint, 'nullable: NOT NULL → NULL'],
            ['orders', 'id', MySqlType::Bigint, 'type: int → bigint'],
            ['customers', 'number', MySqlType::Bigint, 'type: int → bigint'],
            ['invoices', 'customer_id', MySqlType::Bigint, 'type: int → bigint'],
        ), [
            $drop,
            'held back: ALTER TABLE `customers` MODIFY COLUMN `id` BIGINT NOT NULL',
            'ALTER TABLE `customers` MODIFY COLUMN `number` BIGINT NOT NULL',
            'ALTER TABLE `orders` MODIFY COLUMN `customer_id` BIGINT NULL DEFAULT NULL',
            'ALTER TABLE `orders` MODIFY COLUMN `id` BIGINT NOT NULL',
            'ALTER TABLE `invoices` MODIFY COLUMN `customer_id` BIGINT NOT NULL',
            $add,
        ]];
        yield 'an old SET NULL refuses a column that has to have a value' => [self::altered(['customers', 'id', MySqlType::Bigint, 'type: int → bigint'], ['orders', 'Customer_id', MySqlType::Bigint, 'nullable: NULL → NOT NULL']), [
            $drop, 'held back: ALTER TABLE `customers` MODIFY COLUMN `id` BIGINT NOT NULL', 'held back: ALTER TABLE `orders` MODIFY COLUMN `Customer_id` BIGINT NOT NULL', $add,
        ]];
        yield 'the column it points at gets AUTO_INCREMENT' => [self::altered(['customers', 'id', MySqlType::Bigint, 'auto_increment: no → yes']), [
            $drop, 'held back: ALTER TABLE `customers` MODIFY COLUMN `id` BIGINT NOT NULL', $add,
        ]];
        yield 'the column of a table whose name differs in a capital' => [self::altered(['Orders', 'customer_id', MySqlType::Bigint, 'type: int → bigint']), [
            "ALTER TABLE `orders` {$replace}", 'ALTER TABLE `Orders` MODIFY COLUMN `customer_id` BIGINT NOT NULL',
        ]];
        yield 'the column it points at gets no other type' => [self::altered(['customers', 'id', MySqlType::Bigint, 'default: 1 → 2']), [
            "ALTER TABLE `orders` {$replace}", 'ALTER TABLE `customers` MODIFY COLUMN `id` BIGINT NOT NULL',
        ]];
        yield 'other columns change' => [self::altered(['orders', 'id', MySqlType::Bigint, 'type: int → bigint'], ['invoices', 'customer_id', MySqlType::Bigint, 'type: int → bigint'], ['customers', 'number', MySqlType::Bigint, 'type: int → bigint']), [
            "ALTER TABLE `orders` {$replace}",
            'ALTER TABLE `orders` MODIFY COLUMN `id` BIGINT NOT NULL',
            'ALTER TABLE `invoices` MODIFY COLUMN `customer_id` BIGINT NOT NULL',
            'ALTER TABLE `customers` MODIFY COLUMN `number` BIGINT NOT NULL',
        ]];
        $made = new SchemaDiff();
        $made->addCreateTable(new TableDefinition('customers'));
        $made->addAddColumn('orders', new ColumnDefinition(name: 'note', type: MySqlType::Bigint, phpType: 'int'));
        yield 'the table it points at is made by the same sync' => [$made, [
            "CREATE TABLE `customers` (\n\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'ALTER TABLE `orders` ADD COLUMN `note` BIGINT NOT NULL',
            "ALTER TABLE `orders` {$replace}",
        ]];
    }

    /**
     * A new key on a column that keeps its old type until --allow-destructive: MySQL refuses a key between two types.
     *
     * @param array{string, string, MySqlType, string} $altered
     */
    #[Test]
    #[TestWith([['customers', 'ID', MySqlType::Bigint, 'type: int → bigint'], true, true, 'the change waits for the old key'])]
    #[TestWith([['customers', 'id', MySqlType::Bigint, 'type: int → bigint'], false, false, 'nothing holds the change back'])]
    #[TestWith([['customers', 'id', MySqlType::Int, 'type: bigint → int'], false, true, 'the change itself needs the flag'])]
    #[TestWith([['invoices', 'Customer_id', MySqlType::Int, 'type: bigint → int'], false, true, 'so does that of its own column'])]
    #[TestWith([['invoices', 'customer_id', MySqlType::Bigint, 'type: int → bigint'], false, false, 'that of its own column does not'])]
    #[TestWith([['customers', 'id', MySqlType::Bigint, 'auto_increment: no → yes'], true, false, 'what waits is not the type'])]
    #[TestWith([['customers', 'number', MySqlType::Int, 'type: bigint → int'], false, false, 'another column'])]
    #[TestWith([['Customers', 'id', MySqlType::Int, 'type: bigint → int'], false, false, 'another table'])]
    public function a_new_key_waits_for_the_types_of_its_columns(array $altered, bool $withAReplacedKey, bool $waits, string $why): void
    {
        $diff = self::altered($altered);
        $diff->addForeignKey(new ForeignKeyDefinition('invoices', 'customer_id', 'customers', 'id', ForeignKeyAction::Cascade, ForeignKeyAction::Restrict));
        if ($withAReplacedKey) {
            $diff->addReplacedForeignKey('fk_old', new ForeignKeyDefinition('orders', 'customer_id', 'customers', 'id', ForeignKeyAction::Cascade, ForeignKeyAction::Restrict, 'fk_new'), ['ON DELETE: X → Y'], ['customers', 'id']);
        }

        $operations = (new SyncEngine($this->createStub(DatabaseAdapterInterface::class)))->buildPlan($diff)->getOperations();
        $new = $operations[count($operations) - 1];

        self::assertStringStartsWith("Add FK constraint 'fk_invoices_customer_id'", $new->description, 'after the columns');
        self::assertSame($waits, $new->isDestructive, $why);
    }

    /** Left out of the plan as one that waits, the key would be skipped without a word and the rest be done (review, orm#171). */
    #[Test]
    public function sqlite_refuses_the_plan_for_a_new_key_though_the_type_of_its_column_waits(): void
    {
        $diff = self::altered(['invoices', 'customer_id', MySqlType::Bigint, 'type: text → integer']);
        $diff->addCreateTable(new TableDefinition('labels'));
        $diff->addForeignKey(new ForeignKeyDefinition('invoices', 'customer_id', 'customers', 'id', ForeignKeyAction::Cascade, ForeignKeyAction::Restrict));
        $engine = new SyncEngine(new SqliteAdapter('sqlite::memory:'));

        $refused = $engine->buildPlan($diff)->getRefusedOperations();

        self::assertSame(["Add FK constraint 'fk_invoices_customer_id' on 'invoices'.customer_id → 'customers'.id"], array_column($refused, 'description'));
    }

    /** What is said of the statement names both changes: it is what a person sees where the statement is refused. */
    #[Test]
    public function a_column_changed_with_its_key_is_said_with_it(): void
    {
        $diff = new SchemaDiff();
        $diff->addAlterColumn('orders', new ColumnDefinition(name: 'customer_id', type: MySqlType::Bigint, phpType: 'int'), ['type: int → bigint']);
        $diff->addReplacedForeignKey('fk_old', new ForeignKeyDefinition('orders', 'customer_id', 'customers', 'id', ForeignKeyAction::Cascade, ForeignKeyAction::Restrict, 'fk_new'), ['ON DELETE: X → Y'], ['buyers', 'number']);

        [$only] = (new SyncEngine($this->createStub(DatabaseAdapterInterface::class)))->buildPlan($diff)->getOperations();

        self::assertSame("Alter column 'customer_id' in 'orders': type: int → bigint; replace FK constraint 'fk_old' on 'orders'.customer_id with 'fk_new': ON DELETE: X → Y", $only->description);
        self::assertSame('customer_id', $only->hasToHaveValue);
    }
}
