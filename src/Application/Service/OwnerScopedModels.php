<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service;

use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\OwnerScoped;
use Semitexa\Orm\Metadata\ResourceModelMetadata;
use Semitexa\Orm\Metadata\ResourceModelMetadataRegistry;

/**
 * Every #[OwnerScoped] resource model of the application, with its owner
 * column: what holds one account's rows. Erasing or exporting an account
 * reads this list, so a new owner-scoped store is covered the day it is
 * declared, not when someone remembers to add it.
 *
 * @api
 */
final class OwnerScopedModels
{
    public function __construct(
        private readonly ?ClassDiscovery $classDiscovery = null,
        private readonly ?ResourceModelMetadataRegistry $metadata = null,
    ) {}

    /**
     * Keyed by resource model class, sorted, so a listing reads the same twice.
     *
     * @return array<class-string, ResourceModelMetadata>
     */
    public function all(): array
    {
        $discovery = $this->classDiscovery ?? new ClassDiscovery();
        $registry = $this->metadata ?? ResourceModelMetadataRegistry::default();
        $models = [];
        foreach ($discovery->findClassesWithAttribute(FromTable::class) as $class) {
            if (!class_exists($class) || (new \ReflectionClass($class))->getAttributes(OwnerScoped::class) === []) {
                continue;
            }
            $models[$class] = $registry->for($class);
        }
        ksort($models);

        return $models;
    }
}
