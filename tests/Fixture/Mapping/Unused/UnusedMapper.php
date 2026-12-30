<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Mapping\Unused;

use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;

#[AsMapper(resourceModel: UnusedResource::class, domainModel: UnusedModel::class)]
final class UnusedMapper implements ResourceModelMapperInterface
{
    public function toDomain(object $resourceModel): object
    {
        return new UnusedModel();
    }

    public function toSourceModel(object $domainModel): object
    {
        return new UnusedResource();
    }
}
