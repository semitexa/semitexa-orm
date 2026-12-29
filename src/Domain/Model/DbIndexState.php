<?php

declare(strict_types=1);

namespace Semitexa\Orm\Domain\Model;

readonly class DbIndexState
{
    /**
     * @param string[] $columns
     * @param bool $partial it has a WHERE or an expression, so it does not speak of these columns alone; no model can declare one
     */
    public function __construct(
        public string $name,
        public array $columns,
        public bool $unique,
        public bool $partial = false,
    ) {}
}
