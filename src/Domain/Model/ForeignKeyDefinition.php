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
     * The same key under a name of its own. The usual one can be another's too: user.profile_image_id and
     * user_profile.image_id are both fk_user_profile_image_id. When this one is taken as well, $mark gives the next.
     */
    public function namedApart(int $mark = 1): self
    {
        // Neither part can hold a null byte.
        $of = $this->table . "\0" . $this->column . ($mark > 1 ? "\0{$mark}" : '');

        return $this->named($this->beforeTheMark() . substr(hash('sha256', $of), 0, 8));
    }

    public function named(string $name): self
    {
        return new self($this->table, $this->column, $this->referencedTable, $this->referencedColumn, $this->onDelete, $this->onUpdate, $name);
    }

    /** Whether a key of this table and column has a name given here: the usual one, or one apart with whatever mark. */
    public function canBeNamed(string $name): bool
    {
        return strcasecmp($name, "fk_{$this->table}_{$this->column}") === 0
            || preg_match('/^' . preg_quote($this->beforeTheMark(), '/') . '[0-9a-f]{8}$/iD', $name) === 1;
    }

    /** MySQL has room for 64 characters. */
    private function beforeTheMark(): string
    {
        return mb_substr("fk_{$this->table}_{$this->column}", 0, 55) . '_';
    }
}
