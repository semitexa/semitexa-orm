<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Mapping;

use Semitexa\Orm\Domain\Model\MapperDefinition;

use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;
use Semitexa\Orm\Exception\DuplicateMapperException;
use Semitexa\Orm\Exception\InvalidMapperDeclarationException;
use Semitexa\Orm\Exception\MissingMapperException;

/**
 * The mappers this application declares, keyed by the PAIR they map.
 *
 * ## The key is the pair, and that is not incidental
 *
 * `resourceModel` alone is not the key, and neither is `domainModel`. One row
 * shape legitimately becomes more than one domain model — the full record and a
 * summary, say — and one domain model is legitimately persisted in more than one
 * table. Both are ordinary, and both are why {@see DuplicateMapperException} is
 * raised for a repeated PAIR and for nothing else.
 *
 * So there is no `mapperFor(string $resourceModelClass)`, and adding one would
 * not be a missing convenience: it is a question this registry cannot answer.
 * With two mappers on one resource, such a helper has to pick, and picking
 * silently is how the wrong domain model reaches a caller that asked for
 * neither. Every lookup here takes both halves, and every caller has both —
 * `mapToDomain()` is given the resource INSTANCE and the domain class,
 * `mapToSourceModel()` the domain instance and the resource class.
 *
 * ## Built from names
 *
 * A worker builds this at its start, for every mapper of every installed package, and most of
 * their models are never used on a given site. A model the class map knows is therefore not loaded
 * here: with sealed code nothing else loads it, and the models of every package are 1.3 MB of each
 * worker. {@see mapperFor()} looks at the class itself when the pair is first mapped.
 */
final class MapperRegistry
{
    /** @var array<string, MapperDefinition> */
    private array $definitionsByPair = [];

    /** @var array<class-string, ResourceModelMapperInterface> */
    private array $instancesByMapperClass = [];

    public function __construct(
        private readonly ?ClassDiscovery $classDiscovery = null,
    ) {}

    /**
     * @param list<class-string>|null $mapperClasses
     * @param list<class-string>|null $domainModelClasses
     */
    public function build(?array $mapperClasses = null, ?array $domainModelClasses = null): void
    {
        $discovery = $this->classDiscovery();
        $mapperClasses ??= $discovery->findClassesWithAttribute(AsMapper::class);
        /** @var list<class-string> $mapperClasses */

        // One whose file was read and did not load is asked for again below, and says why.
        $known = array_diff_key($discovery->getClassMap(), $discovery->unloadableClasses());
        $definitionsByPair = [];

        foreach ($mapperClasses as $mapperClass) {
            $definition = $this->extractMapperDefinition($mapperClass, $known);
            $key = $definition->key();

            if (isset($definitionsByPair[$key])) {
                throw new DuplicateMapperException(sprintf(
                    'Duplicate mapper declarations for %s <-> %s: %s and %s.',
                    $definition->resourceModelClass,
                    $definition->domainModelClass,
                    $definitionsByPair[$key]->mapperClass,
                    $definition->mapperClass,
                ));
            }

            $definitionsByPair[$key] = $definition;
        }

        $this->definitionsByPair = $definitionsByPair;
        /** @var array<class-string, ResourceModelMapperInterface> $instancesByMapperClass */
        $instancesByMapperClass = [];
        $this->instancesByMapperClass = $instancesByMapperClass;
    }

    public function definitionFor(string $resourceModelClass, string $domainModelClass): MapperDefinition
    {
        $key = $resourceModelClass . "\0" . $domainModelClass;
        if (!isset($this->definitionsByPair[$key])) {
            throw new MissingMapperException(sprintf(
                'No mapper registered for resource model %s and domain model %s. '
                . 'Create a final class implementing %s and annotate it '
                . '#[AsMapper(resourceModel: %s::class, domainModel: %s::class)]. '
                . 'The two classes must differ: the resource is one database\'s shape '
                . '(snake_case columns, #[FromTable], MySqlType) and the domain model is '
                . 'the business one, which is what lets another database carry the same '
                . 'record. Naming the resource on both sides is rejected by '
                . 'semitexa.noOpMapper — give the record a domain model instead.',
                $resourceModelClass,
                $domainModelClass,
                ResourceModelMapperInterface::class,
                $resourceModelClass,
                $domainModelClass,
            ));
        }

        return $this->definitionsByPair[$key];
    }

    public function mapperFor(string $resourceModelClass, string $domainModelClass): ResourceModelMapperInterface
    {
        $definition = $this->definitionFor($resourceModelClass, $domainModelClass);

        if (!isset($this->instancesByMapperClass[$definition->mapperClass])) {
            self::requireModels($definition);
            /** @var ResourceModelMapperInterface $mapper */
            $mapper = new ($definition->mapperClass)();
            $this->instancesByMapperClass[$definition->mapperClass] = $mapper;
        }

        return $this->instancesByMapperClass[$definition->mapperClass];
    }

    public function mapToDomain(object $resourceModel, string $domainModelClass): object
    {
        return $this->mapperFor($resourceModel::class, $domainModelClass)->toDomain($resourceModel);
    }

    public function mapToSourceModel(object $domainModel, string $resourceModelClass): object
    {
        $definition = $this->definitionFor($resourceModelClass, $domainModel::class);

        return $this->mapperFor($definition->resourceModelClass, $definition->domainModelClass)->toSourceModel($domainModel);
    }

    /**
     * @return array<string, MapperDefinition>
     */
    public function all(): array
    {
        return $this->definitionsByPair;
    }

    /**
     * @param class-string $mapperClass
     * @param array<class-string, string> $known the class map: what is in it is there, and need not be loaded to see that
     */
    private function extractMapperDefinition(string $mapperClass, array $known): MapperDefinition
    {
        $ref = new \ReflectionClass($mapperClass);
        $attrs = $ref->getAttributes(AsMapper::class);
        if ($attrs === []) {
            throw new InvalidMapperDeclarationException(sprintf(
                'Mapper class %s is missing #[AsMapper].',
                $mapperClass,
            ));
        }

        if (!$ref->implementsInterface(ResourceModelMapperInterface::class)) {
            throw new InvalidMapperDeclarationException(sprintf(
                'Mapper class %s must implement %s.',
                $mapperClass,
                ResourceModelMapperInterface::class,
            ));
        }

        // A class carrying TWO #[AsMapper] declarations. AsMapper is
        // #[Attribute(Attribute::TARGET_CLASS)] — not repeatable — so PHP
        // refuses to instantiate it, which is right: the second declaration
        // would otherwise be dropped in silence by the [0] above. The bare
        // Error it raises names the attribute and nothing else, while every
        // other bad declaration in this method says which mapper and what to do.
        try {
            /** @var AsMapper $asMapper */
            $asMapper = $attrs[0]->newInstance();
        } catch (\Error $e) {
            throw new InvalidMapperDeclarationException(sprintf(
                'Mapper class %s declares #[AsMapper] %d times. It maps ONE pair; '
                . 'a resource model that becomes two domain models needs two mapper '
                . 'classes, one per pair. (%s)',
                $mapperClass,
                count($attrs),
                $e->getMessage(),
            ), previous: $e);
        }
        /** @var class-string $resourceModelClass */
        $resourceModelClass = $asMapper->resourceModel;
        /** @var class-string $domainModelClass */
        $domainModelClass = $asMapper->domainModel;

        $definition = new MapperDefinition(
            mapperClass: $mapperClass,
            resourceModelClass: $resourceModelClass,
            domainModelClass: $domainModelClass,
        );
        if (!isset($known[$resourceModelClass], $known[$domainModelClass])) {
            self::requireModels($definition);
        }

        return $definition;
    }

    /** @throws InvalidMapperDeclarationException when a model the mapper names is no class */
    private static function requireModels(MapperDefinition $definition): void
    {
        foreach (['resource model' => $definition->resourceModelClass, 'domain model' => $definition->domainModelClass] as $what => $class) {
            if (!class_exists($class)) {
                throw new InvalidMapperDeclarationException(sprintf(
                    'Mapper %s declares missing %s %s.',
                    $definition->mapperClass,
                    $what,
                    $class,
                ));
            }
        }
    }

    private function classDiscovery(): ClassDiscovery
    {
        return $this->classDiscovery ?? new ClassDiscovery();
    }
}
