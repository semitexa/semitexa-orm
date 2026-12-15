<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\QueryResult;
use Semitexa\Orm\Adapter\ServerCapability;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Application\Service\Transaction\SingleConnectionAdapter;
use Semitexa\Orm\Domain\Model\DbIndexState;
use Semitexa\Orm\Domain\Model\IndexDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;
use Semitexa\Orm\Tests\Unit\Schema\FkAwareComparatorStub;

/**
 * A unique index recreated under its name with every column it had and more
 * (a key that gains owner_id) loses no data and cannot fail: every row unique
 * under the narrower key is unique under the wider one. Sync plans it as safe,
 * so a plain update applies it; anything else about an index stays destructive.
 */
final class UniqueIndexWideningTest extends TestCase
{
    #[Test]
    public function a_unique_key_that_gains_columns_is_marked_widened(): void
    {
        $diff = self::compare(
            new IndexDefinition(['tenant_id', 'owner_id', 'kind', 'title_key'], true, 'uniq_node'),
            new DbIndexState('uniq_node', ['tenant_id', 'kind', 'title_key'], true),
        );

        self::assertSame(['nodes' => ['uniq_node']], $diff->getDropIndexes());
        self::assertTrue($diff->isUniqueIndexWidened('nodes', 'uniq_node'));
    }

    #[Test]
    public function narrowing_a_unique_key_or_making_an_index_unique_is_not(): void
    {
        $narrowed = self::compare(
            new IndexDefinition(['tenant_id', 'kind'], true, 'uniq_node'),
            new DbIndexState('uniq_node', ['tenant_id', 'kind', 'title_key'], true),
        );
        self::assertFalse($narrowed->isUniqueIndexWidened('nodes', 'uniq_node'), 'a narrower key can be violated by rows already there');

        $madeUnique = self::compare(
            new IndexDefinition(['tenant_id', 'owner_id', 'kind'], true, 'idx_node'),
            new DbIndexState('idx_node', ['tenant_id', 'kind'], false),
        );
        self::assertFalse($madeUnique->isUniqueIndexWidened('nodes', 'idx_node'), 'a new uniqueness can be violated');

        $swapped = self::compare(
            new IndexDefinition(['tenant_id', 'owner_id'], true, 'uniq_node'),
            new DbIndexState('uniq_node', ['tenant_id', 'kind'], true),
        );
        self::assertFalse($swapped->isUniqueIndexWidened('nodes', 'uniq_node'), 'a column dropped from the key');
    }

    #[Test]
    public function sync_plans_a_widened_key_as_safe_and_any_other_recreation_as_destructive(): void
    {
        $widened = self::compare(
            new IndexDefinition(['tenant_id', 'owner_id', 'title_key'], true, 'uniq_node'),
            new DbIndexState('uniq_node', ['tenant_id', 'title_key'], true),
        );
        $narrowed = self::compare(
            new IndexDefinition(['tenant_id'], true, 'uniq_node'),
            new DbIndexState('uniq_node', ['tenant_id', 'title_key'], true),
        );

        foreach (['mysql' => self::mysql(), 'sqlite' => new SingleConnectionAdapter(new \PDO('sqlite::memory:'), '3.40')] as $dialect => $adapter) {
            $engine = new SyncEngine($adapter);
            self::assertSame([false], self::destructiveFlags($engine->buildPlan($widened)->getOperations()), $dialect . ': widened');
            self::assertContains(true, self::destructiveFlags($engine->buildPlan($narrowed)->getOperations()), $dialect . ': narrowed');
        }
    }

    private static function compare(IndexDefinition $code, DbIndexState $db): SchemaDiff
    {
        $diff = new SchemaDiff();
        (new FkAwareComparatorStub([]))->runCompareIndexes('nodes', [$code], [$db], $diff);

        return $diff;
    }

    /**
     * @param iterable<\Semitexa\Orm\Domain\Model\DdlOperation> $operations
     * @return list<bool>
     */
    private static function destructiveFlags(iterable $operations): array
    {
        $flags = [];
        foreach ($operations as $operation) {
            $flags[] = $operation->isDestructive;
        }

        // SQLite recreates in two statements (DROP then CREATE): one flag for the pair.
        return array_values(array_unique($flags));
    }

    /** An adapter that does not name its dialect: sync plans MySQL for it. */
    private static function mysql(): DatabaseAdapterInterface
    {
        return new class implements DatabaseAdapterInterface {
            public function supports(ServerCapability $capability): bool
            {
                return true;
            }

            public function getServerVersion(): string
            {
                return '8.0.36';
            }

            public function execute(string $sql, array $params = []): QueryResult
            {
                throw new \LogicException('planning only');
            }

            public function query(string $sql): QueryResult
            {
                throw new \LogicException('planning only');
            }

            public function lastInsertId(): string
            {
                return '';
            }
        };
    }
}
