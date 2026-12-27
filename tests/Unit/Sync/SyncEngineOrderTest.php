<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Domain\Enum\DdlOperationType;
use Semitexa\Orm\Domain\Enum\ForeignKeyAction;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Orm\Domain\Model\DbColumnState;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Domain\Model\ForeignKeyDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;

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
}
