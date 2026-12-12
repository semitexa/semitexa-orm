<?php

declare(strict_types=1);

namespace Semitexa\Orm\Metadata;

final readonly class OwnerPolicyMetadata
{
    public function __construct(
        public string $column,
    ) {}
}
