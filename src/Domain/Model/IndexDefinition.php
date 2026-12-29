<?php

declare(strict_types=1);

namespace Semitexa\Orm\Domain\Model;

readonly class IndexDefinition
{
    /**
     * @param array<string> $columns
     * @param bool $namedByUs nobody wrote $name, and it is not the one it was: an index of the same columns that has another name already keeps it
     */
    public function __construct(
        public array $columns,
        public bool $unique = false,
        public ?string $name = null,
        public bool $namedByUs = false,
    ) {}

    public function nameIn(string $table): string
    {
        return $this->name ?? ($this->unique ? 'uniq' : 'idx') . '_' . $table . '_' . implode('_', $this->columns);
    }
}
