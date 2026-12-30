<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Mapping;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Application\Service\Mapping\MapperRegistry;
use Semitexa\Orm\Exception\InvalidMapperDeclarationException;
use Semitexa\Orm\Tests\Fixture\Mapping\Unused\MapperOfAMissingModel;
use Semitexa\Orm\Tests\Fixture\Mapping\Unused\UnusedMapper;
use Semitexa\Orm\Tests\Fixture\Mapping\Unused\UnusedModel;
use Semitexa\Orm\Tests\Fixture\Mapping\Unused\UnusedResource;

/**
 * Every worker builds the registry at its start for all installed packages: a model nothing has
 * mapped yet stays a name in it, and its code takes no memory.
 */
final class RegistryLoadsNoModelTest extends TestCase
{
    /** @var array<string, string> what discovery knew before */
    private array $classMap = [];

    private ClassDiscovery $discovery;

    protected function setUp(): void
    {
        $this->discovery = new ClassDiscovery();
        $this->classMap = $this->discovery->getClassMap();
    }

    #[Test]
    public function a_model_the_class_map_knows_is_loaded_when_it_is_first_mapped(): void
    {
        $this->discoveryKnows([UnusedResource::class, UnusedModel::class]);
        $registry = new MapperRegistry($this->discovery);

        $registry->build(mapperClasses: [UnusedMapper::class]);

        self::assertSame(UnusedMapper::class, $registry->definitionFor(UnusedResource::class, UnusedModel::class)->mapperClass);
        self::assertFalse(class_exists(UnusedResource::class, false), 'the resource model was loaded to build the registry');
        self::assertFalse(class_exists(UnusedModel::class, false), 'the domain model was loaded to build the registry');

        self::assertInstanceOf(UnusedModel::class, $registry->mapToDomain(new UnusedResource(), UnusedModel::class));
    }

    #[Test]
    public function a_mapper_of_a_model_nobody_has_is_refused_when_the_registry_is_built(): void
    {
        $registry = new MapperRegistry($this->discovery);

        $this->expectException(InvalidMapperDeclarationException::class);
        $this->expectExceptionMessage('declares missing domain model Semitexa\\Orm\\Tests\\Fixture\\Mapping\\Unused\\NoSuchModel');

        $registry->build(mapperClasses: [MapperOfAMissingModel::class]);
    }

    /** A map may name a class whose file is gone by now. */
    #[Test]
    public function a_model_the_class_map_knows_and_nobody_has_is_refused_when_it_is_mapped(): void
    {
        $this->discoveryKnows([\stdClass::class, 'Semitexa\\Orm\\Tests\\Fixture\\Mapping\\Unused\\NoSuchModel']);
        $registry = new MapperRegistry($this->discovery);
        $registry->build(mapperClasses: [MapperOfAMissingModel::class]);

        $this->expectException(InvalidMapperDeclarationException::class);
        $this->expectExceptionMessage('declares missing domain model');

        $registry->mapperFor(\stdClass::class, 'Semitexa\\Orm\\Tests\\Fixture\\Mapping\\Unused\\NoSuchModel');
    }

    /** @param list<string> $classes */
    private function discoveryKnows(array $classes): void
    {
        (new \ReflectionProperty(ClassDiscovery::class, 'classMap'))
            ->setValue($this->discovery, $this->classMap + array_fill_keys($classes, __FILE__));
    }
}
