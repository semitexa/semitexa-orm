<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Adapter\QueryResult;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;
use Semitexa\Orm\Exception\ConstraintViolationException;

/** Of a row without a value where one is demanded MySQL says three things, and none of them is that. */
final class RefusedOperationTest extends TestCase
{
    private const CHANGES = ['nullable: NULL → NOT NULL'];

    #[Test]
    #[TestWith(["SQLSTATE[01000]: Warning: 1265 Data truncated for column 'city' at row 2"])]
    #[TestWith(['SQLSTATE[22004]: Null value not allowed: 1138 Invalid use of NULL value'])]
    #[TestWith(["SQLSTATE[HY000]: General error: 1832 Cannot change column 'city': used in a foreign key constraint 'fk_orders_city'"])]
    public function rows_without_a_value_are_the_reason_whatever_mysql_says(string $said): void
    {
        $why = new \PDOException($said);

        $refused = $this->refused($why, required: true, without: 2);

        self::assertInstanceOf(ConstraintViolationException::class, $refused);
        self::assertSame("Alter column 'city' in 'orders': nullable: NULL → NOT NULL: 2 row(s) have no value for 'city'. Give them one first. {$said}", $refused->getMessage());
        self::assertSame($why, $refused->getPrevious());
    }

    #[Test]
    public function a_change_the_rows_refuse_for_another_reason_is_named(): void
    {
        $refused = $this->refused(new ConstraintViolationException('Duplicate entry', '23000', 1062), required: true, without: 0);

        self::assertInstanceOf(ConstraintViolationException::class, $refused);
        self::assertSame(["Alter column 'city' in 'orders': nullable: NULL → NOT NULL: Duplicate entry", '23000', 1062], [$refused->getMessage(), $refused->sqlState, $refused->driverCode]);
    }

    /** Also when the question itself fails: the first error is the one worth seeing. */
    #[Test]
    #[TestWith([true, 0])]
    #[TestWith([true, null])]
    #[TestWith([false, 2])]
    public function what_no_empty_row_explains_stays_as_the_driver_said_it(bool $required, ?int $without): void
    {
        $why = new \PDOException('SQLSTATE[42000]: 1067 Invalid default value');

        self::assertSame($why, $this->refused($why, $required, $without));
    }

    /** @param ?int $without how many rows have no city; null when the question about them fails too */
    private function refused(\Throwable $why, bool $required, ?int $without): \Throwable
    {
        $adapter = $this->createStub(DatabaseAdapterInterface::class);
        $adapter->method('execute')->willReturnCallback(static function (string $sql) use ($why, $without): QueryResult {
            if ($sql !== 'SELECT COUNT(*) AS n FROM `orders` WHERE `city` IS NULL') {
                throw $why;
            }

            return $without === null ? throw new \RuntimeException('MySQL server has gone away') : new QueryResult([['n' => (string) $without]], 1, '0');
        });
        $diff = new SchemaDiff();
        $diff->addAlterColumn('orders', new ColumnDefinition(name: 'city', type: MySqlType::Varchar, phpType: 'string', nullable: !$required, length: 32), self::CHANGES);
        $engine = new SyncEngine($adapter);

        try {
            $engine->execute($engine->buildPlan($diff));
        } catch (\Throwable $refused) {
            return $refused;
        }
        self::fail('The change was not refused.');
    }
}
