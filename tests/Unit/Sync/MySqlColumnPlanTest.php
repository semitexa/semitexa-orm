<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Domain\Model\DbColumnState;
use Semitexa\Orm\Domain\Model\DdlOperation;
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
     * @param list<array{string, string}> $does
     * @param list<string> $sql what follows ALTER TABLE `orders`
     */
    #[Test]
    #[TestWith([[], [self::MARK_AND_EMPTY], ["MODIFY COLUMN `x` varchar(32) NULL DEFAULT NULL COMMENT 'SEMITEXA_DEPRECATED'"]])]
    #[TestWith([['nullable' => true], [self::MARK], ["MODIFY COLUMN `x` varchar(32) NULL DEFAULT NULL COMMENT 'SEMITEXA_DEPRECATED'"]])]
    #[TestWith([['nullable' => true, 'default' => "it's"], [self::MARK], ["MODIFY COLUMN `x` varchar(32) NULL DEFAULT 'it''s' COMMENT 'SEMITEXA_DEPRECATED'"]])]
    #[TestWith([['default' => ''], [self::MARK], ["MODIFY COLUMN `x` varchar(32) NOT NULL DEFAULT '' COMMENT 'SEMITEXA_DEPRECATED'"]])]
    #[TestWith([['key' => true], [self::MARK], ["MODIFY COLUMN `x` varchar(32) NOT NULL COMMENT 'SEMITEXA_DEPRECATED'"]])]
    #[TestWith([['counts' => true], [self::MARK], ["MODIFY COLUMN `x` varchar(32) NOT NULL AUTO_INCREMENT COMMENT 'SEMITEXA_DEPRECATED'"]])]
    #[TestWith([['marked' => true], [self::EMPTY, self::DROP], ["MODIFY COLUMN `x` varchar(32) NULL DEFAULT NULL COMMENT 'SEMITEXA_DEPRECATED'", 'DROP COLUMN `x`']])]
    #[TestWith([['marked' => true, 'nullable' => true], [self::DROP], ['DROP COLUMN `x`']])]
    #[TestWith([['marked' => true, 'default' => 'new'], [self::DROP], ['DROP COLUMN `x`']])]
    #[TestWith([['marked' => true, 'key' => true], [self::DROP], ['DROP COLUMN `x`']])]
    public function a_column_the_code_no_longer_has_takes_a_row_without_it(array $is, array $does, array $sql): void
    {
        $diff = new SchemaDiff();
        $comment = $is['marked'] ?? false ? 'SEMITEXA_DEPRECATED' : 'a word of the owner';
        $diff->addDropColumn('orders', 'x', $comment, new DbColumnState('x', 'varchar', 'varchar(32)', $is['nullable'] ?? false, $is['default'] ?? null, $is['key'] ?? false, $is['counts'] ?? false, 32, null, null, $comment));

        // An adapter that does not name its dialect is a MySQL one.
        $plan = (new SyncEngine($this->createStub(DatabaseAdapterInterface::class)))->buildPlan($diff);

        self::assertSame($does, array_map(static fn (DdlOperation $operation): array => [$operation->description, $operation->isDestructive ? 'destructive' : 'safe'], $plan->getOperations()));
        self::assertSame(array_map(static fn (string $statement): string => 'ALTER TABLE `orders` ' . $statement, $sql), $plan->toSqlStatements(true));
    }
}
