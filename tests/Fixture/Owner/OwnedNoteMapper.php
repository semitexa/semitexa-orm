<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Owner;

use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;

#[AsMapper(resourceModel: OwnedNoteResource::class, domainModel: OwnedNote::class)]
final class OwnedNoteMapper implements ResourceModelMapperInterface
{
    public function toDomain(object $resourceModel): object
    {
        $resourceModel instanceof OwnedNoteResource || throw new \InvalidArgumentException('Unexpected resource model.');

        return new OwnedNote($resourceModel->id, $resourceModel->tenantId, $resourceModel->ownerId, $resourceModel->body);
    }

    public function toSourceModel(object $domainModel): object
    {
        $domainModel instanceof OwnedNote || throw new \InvalidArgumentException('Unexpected domain model.');

        return new OwnedNoteResource($domainModel->getId(), $domainModel->getTenantId(), $domainModel->getOwnerId(), $domainModel->getBody());
    }
}
