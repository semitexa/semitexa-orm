<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Sync;

use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Attribute\Connection;
use Semitexa\Orm\Attribute\FromTable;

class SeedRunner
{
    public function __construct(
        private readonly DatabaseAdapterInterface $adapter,
        private ?ClassDiscovery $classDiscovery = null,
        /** The connection $adapter writes to: a resource of another one is not seeded through it. */
        private readonly string $connection = 'default',
    ) {}

    /**
     * Discover all Resource classes with defaults() method,
     * call defaults() on each, and upsert the returned instances.
     *
     * @return array<string, array{inserted: int, updated: int, unchanged: int}>
     *         Keyed by table name
     */
    public function run(): array
    {
        $classes = $this->classDiscovery()->findClassesWithAttribute(FromTable::class);
        $upsert = new SmartUpsert($this->adapter);

        $results = [];

        foreach ($classes as $className) {
            if (!method_exists($className, 'defaults')) {
                continue;
            }

            $ref = new \ReflectionClass($className);
            // Its table lives on another connection, which this adapter does not reach: seeded
            // here it failed on a missing table, and its defaults() is not even asked (review,
            // orm#155).
            $connection = $ref->getAttributes(Connection::class);
            if (($connection !== [] ? $connection[0]->newInstance()->name : 'default') !== $this->connection) {
                continue;
            }

            $defaults = $className::defaults();

            if ($defaults === []) {
                continue;
            }
            $fromTableAttrs = $ref->getAttributes(FromTable::class);

            if ($fromTableAttrs === []) {
                continue;
            }

            /** @var FromTable $fromTable */
            $fromTable = $fromTableAttrs[0]->newInstance();
            $tableName = $fromTable->name;

            $stats = $upsert->upsert($defaults);

            if (!isset($results[$tableName])) {
                $results[$tableName] = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
            }

            $results[$tableName]['inserted'] += $stats['inserted'];
            $results[$tableName]['updated'] += $stats['updated'];
            $results[$tableName]['unchanged'] += $stats['unchanged'];
        }

        return $results;
    }

    private function classDiscovery(): ClassDiscovery
    {
        return $this->classDiscovery ??= new ClassDiscovery();
    }
}
