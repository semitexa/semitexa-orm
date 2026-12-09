<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Persistence;

final readonly class KeyOnly
{
    public function __construct(private string $id) {}

    public function getId(): string
    {
        return $this->id;
    }
}
