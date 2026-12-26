<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\QueryResult;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Domain\Model\DbColumnState;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Domain\Model\ExecutionPlan;
use Semitexa\Orm\Domain\Model\SchemaDiff;

/**
 * A column goes from MySQL in two steps: marked first, dropped by a later sync. In between the code stores rows that
 * have no value for it, and a column that demands one refused them all (1364) though the sync had passed.
 */
final class MySqlColumnPlanTest extends TestCase
{
    private const MARK = ["Mark column 'x' in 'orders' as deprecated (two-phase drop, phase 1)", 'safe'];
    private const MARK_AND_EMPTY = ["Mark column 'x' in 'orders' as deprecated (two-phase drop, phase 1) and let it be empty", 'safe'];
    private const EMPTY = ["Let deprecated column 'x' in 'orders' be empty: the code has no such column any more", 'safe'];
    private const DROP = ["Drop deprecated column 'x' from 'orders' (two-phase drop, phase 2)", 'destructive'];

    /**
     * @param array{nullable?: bool, default?: string, key?: bool, counts?: bool, marked?: bool} $is
     * @param string $said how the database says that it is defined
     * @param list<array{string, string}> $does
     * @param list<string> $sql what follows ALTER TABLE `orders`
     */
    #[Test]
    #[TestWith([[], 'varchar(32) NOT NULL', [self::MARK_AND_EMPTY], ["MODIFY COLUMN `x` varchar(32) NULL COMMENT 'SEMITEXA_DEPRECATED'"]])]
    #[TestWith([['nullable' => true], 'varchar(32) DEFAULT NULL', [self::MARK], ["MODIFY COLUMN `x` varchar(32) DEFAULT NULL COMMENT 'SEMITEXA_DEPRECATED'"]])]
    #[TestWith([['default' => ''], "varchar(32) NOT NULL DEFAULT ''", [self::MARK], ["MODIFY COLUMN `x` varchar(32) NOT NULL DEFAULT '' COMMENT 'SEMITEXA_DEPRECATED'"]])]
    #[TestWith([['key' => true], 'varchar(32) NOT NULL', [self::MARK], ["MODIFY COLUMN `x` varchar(32) NOT NULL COMMENT 'SEMITEXA_DEPRECATED'"]])]
    #[TestWith([['counts' => true], 'int NOT NULL AUTO_INCREMENT', [self::MARK], ["MODIFY COLUMN `x` int NOT NULL AUTO_INCREMENT COMMENT 'SEMITEXA_DEPRECATED'"]])]
    #[TestWith([['marked' => true], "varchar(32) NOT NULL COMMENT 'SEMITEXA_DEPRECATED'", [self::EMPTY, self::DROP], ["MODIFY COLUMN `x` varchar(32) NULL COMMENT 'SEMITEXA_DEPRECATED'", 'DROP COLUMN `x`']])]
    #[TestWith([['marked' => true, 'nullable' => true], 'not asked for', [self::DROP], ['DROP COLUMN `x`']])]
    #[TestWith([['marked' => true, 'default' => 'new'], 'not asked for', [self::DROP], ['DROP COLUMN `x`']])]
    #[TestWith([['marked' => true, 'key' => true], 'not asked for', [self::DROP], ['DROP COLUMN `x`']])]
    public function a_column_the_code_no_longer_has_takes_a_row_without_it(array $is, string $said, array $does, array $sql): void
    {
        $plan = $this->plan($is, "  `x` {$said}");

        self::assertSame($does, array_map(static fn (DdlOperation $operation): array => [$operation->description, $operation->isDestructive ? 'destructive' : 'safe'], $plan->getOperations()));
        self::assertSame(array_map(static fn (string $statement): string => 'ALTER TABLE `orders` ' . $statement, $sql), $plan->toSqlStatements(true));
    }

    /**
     * MODIFY COLUMN sets the whole definition anew. Told the type, NULL and the default alone, it took a column's
     * collation and its ON UPDATE away, and refused CURRENT_TIMESTAMP in quotes (1067), and the sync with it.
     */
    #[Test]
    #[TestWith(["varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT 'it''s \\\\ a NOT NULL, `x`'", 'varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL'])]
    #[TestWith(["enum('a NOT NULL','b COMMENT ''c''','d(') NOT NULL COMMENT 'v'", "enum('a NOT NULL','b COMMENT ''c''','d(') NULL"])]
    #[TestWith(['datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)', 'datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)', 'CURRENT_TIMESTAMP(6)'])]
    #[TestWith(["varchar(40) NOT NULL DEFAULT (concat(_utf8mb4'a\\'b, ',_utf8mb4') NOT NULL'))", "varchar(40) NOT NULL DEFAULT (concat(_utf8mb4'a\\'b, ',_utf8mb4') NOT NULL'))", 'concat'])]
    #[TestWith(['int GENERATED ALWAYS AS ((`a NOT NULL` + 1)) STORED NOT NULL', 'int GENERATED ALWAYS AS ((`a NOT NULL` + 1)) STORED NULL'])]
    #[TestWith(['point NOT NULL /*!80003 SRID 4326 */', 'point NULL /*!80003 SRID 4326 */'])]
    public function the_rest_of_its_definition_is_as_it_was(string $said, string $definition, ?string $default = null): void
    {
        $is = $default === null ? [] : ['default' => $default];
        $expected = ["ALTER TABLE `orders` MODIFY COLUMN `x` {$definition} COMMENT 'SEMITEXA_DEPRECATED'"];

        self::assertSame($expected, $this->plan($is, "  `x` {$said}")->toSqlStatements(true));
        self::assertSame($expected, $this->plan($is, "  \"x\" {$said}")->toSqlStatements(true), 'names in double quotes: ANSI_QUOTES');
    }

    /** One that is not there, and a table of which the database says nothing. */
    #[Test]
    #[TestWith(['  `xx` varchar(32) NOT NULL'])]
    #[TestWith([null])]
    public function a_column_the_database_says_nothing_of_stops_the_sync(?string $line): void
    {
        $this->expectExceptionObject(new \RuntimeException("SHOW CREATE TABLE does not say how column 'x' of 'orders' is defined, so it cannot be marked as one that the code no longer has."));

        $this->plan([], $line);
    }

    /** @param array{nullable?: bool, default?: string, key?: bool, counts?: bool, marked?: bool} $is */
    private function plan(array $is, ?string $line): ExecutionPlan
    {
        $diff = new SchemaDiff();
        $comment = $is['marked'] ?? false ? 'SEMITEXA_DEPRECATED' : 'a word of the owner';
        $diff->addDropColumn('orders', 'x', $comment, new DbColumnState('x', 'varchar', 'varchar(32)', $is['nullable'] ?? false, $is['default'] ?? null, $is['key'] ?? false, $is['counts'] ?? false, 32, null, null, $comment));
        $adapter = $this->createStub(DatabaseAdapterInterface::class); // one that does not name its dialect is a MySQL one
        $adapter->method('execute')->willReturnCallback(static fn (string $sql): QueryResult => $sql === 'SHOW CREATE TABLE `orders`'
            ? new QueryResult($line === null ? [] : [['Table' => 'orders', 'Create Table' => "CREATE TABLE `orders` (\n  `id` int NOT NULL COMMENT 'not `x` int',\n{$line},\n  `y` int NOT NULL COMMENT 'v',\n  KEY `x` (`x`)\n) ENGINE=InnoDB"]], $line === null ? 0 : 1, '0')
            : throw new \LogicException("Not a question of this plan: {$sql}"));

        return (new SyncEngine($adapter))->buildPlan($diff);
    }
}
