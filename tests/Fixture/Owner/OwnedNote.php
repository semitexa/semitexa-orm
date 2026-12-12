<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Owner;

final readonly class OwnedNote
{
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $ownerId,
        private string $body,
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    public function getOwnerId(): string
    {
        return $this->ownerId;
    }

    public function getBody(): string
    {
        return $this->body;
    }
}
