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
     * The same key under a name that no other key comes to. The usual one can be another's too:
     * user.profile_image_id and user_profile.image_id are both fk_user_profile_image_id.
     */
    public function namedApart(): self
    {
        // MySQL has room for 64 characters, and one column whatever the case of its name. Neither part can hold a null byte.
        $name = mb_substr("fk_{$this->table}_{$this->column}", 0, 55) . '_' . substr(hash('sha256', $this->table . "\0" . strtolower($this->column)), 0, 8);

        return new self($this->table, $this->column, $this->referencedTable, $this->referencedColumn, $this->onDelete, $this->onUpdate, $name);
    }
}
