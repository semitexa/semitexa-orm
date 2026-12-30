<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Mapping\Unused;

use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;

#[AsMapper(resourceModel: \stdClass::class, domainModel: 'Semitexa\\Orm\\Tests\\Fixture\\Mapping\\Unused\\NoSuchModel')]
final class MapperOfAMissingModel implements ResourceModelMapperInterface
{
    public function toDomain(object $resourceModel): object
    {
        return new \stdClass();
    }

    public function toSourceModel(object $domainModel): object
    {
        return new \stdClass();
    }
}
