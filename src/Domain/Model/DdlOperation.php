<?php

declare(strict_types=1);

namespace Semitexa\Orm\Domain\Model;

use Semitexa\Orm\Domain\Enum\DdlOperationType;

readonly class DdlOperation
{
    /** @param ?string $hasToHaveValue the column that no row may leave empty once this has run */
    public function __construct(
        public string $sql,
        public DdlOperationType $type,
        public string $tableName,
        public bool $isDestructive,
        public string $description,
        public ?string $hasToHaveValue = null,
    ) {}

    /** A change SQLite makes in no existing table: the plan names it in place of a statement, and the sync refuses such a plan whole. */
    public function isRefused(): bool
    {
        return str_starts_with($this->sql, '-- SQLITE_');
    }
}
