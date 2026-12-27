<?php

declare(strict_types=1);

namespace Semitexa\Orm\Domain\Model;

use Semitexa\Orm\Domain\Enum\ForeignKeyAction;


final readonly class ForeignKeyDefinition
{
    public function __construct(
        /** Table that owns the FK column */
        public string $table,
        /** FK column name in the owning table */
        public string $column,
        /** Referenced table */
        public string $referencedTable,
        /** Referenced column (usually the PK) */
        public string $referencedColumn,
        public ForeignKeyAction $onDelete,
        public ForeignKeyAction $onUpdate,
        /** For a key whose usual name another one has */
        private ?string $nameApart = null,
    ) {}

    /** Constraint name: fk_{table}_{column} */
    public function constraintName(): string
    {
        return $this->nameApart ?? "fk_{$this->table}_{$this->column}";
    }

    /**
     * The same key under each name it can have, in the order they are tried. The usual one can be another's too:
     * user.profile_image_id and user_profile.image_id are both fk_user_profile_image_id. The next hardly ever is.
     *
     * @return non-empty-list<self>
     */
    public function underEachName(): array
    {
        return [$this, $this->namedApart(), $this->namedApart(2)];
    }

    public function namedApart(int $mark = 1): self
    {
        // MySQL has room for 64 characters, and one column whatever the case of its name. Neither part can hold a null byte.
        $of = $this->table . "\0" . strtolower($this->column) . ($mark > 1 ? "\0{$mark}" : '');
        $name = mb_substr("fk_{$this->table}_{$this->column}", 0, 55) . '_' . substr(hash('sha256', $of), 0, 8);

        return new self($this->table, $this->column, $this->referencedTable, $this->referencedColumn, $this->onDelete, $this->onUpdate, $name);
    }
}
