<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Application\Service\Sync\SeedRunner;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\Connection;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;

/** Review, orm#155: a seed runner seeds the resources of its own connection, no other's. */
final class SeedRunnerConnectionTest extends TestCase
{
    #[Test]
    public function a_resource_of_another_connection_is_not_seeded_through_this_one(): void
    {
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        try {
            $db = $orm->getAdapter();
            // Only the default connection's table exists here, as after orm:sync --connection default.
            $db->execute('CREATE TABLE seed_conn_default (id VARCHAR(16) PRIMARY KEY)');
            $discovery = new class extends ClassDiscovery {
                public function __construct()
                {
                }

                public function findClassesWithAttribute(string $attributeClass): array
                {
                    return $attributeClass === FromTable::class ? [SeedConnDefaultModel::class, SeedConnAnalyticsModel::class] : [];
                }
            };

            $results = (new SeedRunner($db, $discovery))->run();

            self::assertSame(['seed_conn_default' => ['inserted' => 1, 'updated' => 0, 'unchanged' => 0]], $results);
        } finally {
            $orm->shutdown();
        }
    }
}

#[FromTable(name: 'seed_conn_default')]
final readonly class SeedConnDefaultModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 16)]
        public string $id,
    ) {}

    /** @return list<self> */
    public static function defaults(): array
    {
        return [new self('d1')];
    }
}

#[FromTable(name: 'seed_conn_analytics')]
#[Connection('analytics')]
final readonly class SeedConnAnalyticsModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 16)]
        public string $id,
    ) {}

    /** @return list<self> */
    public static function defaults(): array
    {
        // Another connection's defaults are not even asked for (review, orm#155).
        throw new \LogicException('defaults() of another connection was called');
    }
}
