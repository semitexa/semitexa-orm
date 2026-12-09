<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Persistence;

use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;

#[AsMapper(resourceModel: KeyOnlyResourceModel::class, domainModel: KeyOnly::class)]
final class KeyOnlyMapper implements ResourceModelMapperInterface
{
    public function toDomain(object $resourceModel): object
    {
        $resourceModel instanceof KeyOnlyResourceModel || throw new \InvalidArgumentException('Unexpected resource model.');

        return new KeyOnly($resourceModel->id);
    }

    public function toSourceModel(object $domainModel): object
    {
        $domainModel instanceof KeyOnly || throw new \InvalidArgumentException('Unexpected domain model.');

        return new KeyOnlyResourceModel($domainModel->getId());
    }
}
