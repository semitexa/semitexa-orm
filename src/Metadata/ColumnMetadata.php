<?php

declare(strict_types=1);

namespace Semitexa\Orm\Metadata;

use Semitexa\Orm\Adapter\DatabaseType;
use Semitexa\Orm\Domain\Model\ColumnDefinition;

final readonly class ColumnMetadata
{
    public function __construct(
        public string $propertyName,
        public string $columnName,
        public DatabaseType $type,
        public string $phpType,
        public bool $nullable,
        public ?int $length = null,
        public ?int $precision = null,
        public ?int $scale = null,
        public mixed $default = null,
        public bool $isPrimaryKey = false,
        public ?string $primaryKeyStrategy = null,
    ) {}

    /** Whether the column holds words, which a collation compares and sorts: not JSON, an enum or bytes. */
    public function isText(): bool
    {
        return $this->type instanceof \BackedEnum && in_array($this->type->value, ['varchar', 'char', 'text', 'mediumtext', 'longtext'], true);
    }

    /** The column as TypeCaster reads it, to cast a value for this column. */
    public function toDefinition(): ColumnDefinition
    {
        return new ColumnDefinition(
            name: $this->columnName,
            type: $this->type,
            phpType: $this->phpType,
            nullable: $this->nullable,
            length: $this->length,
            precision: $this->precision,
            scale: $this->scale,
            default: $this->default,
            isPrimaryKey: $this->isPrimaryKey,
            pkStrategy: $this->primaryKeyStrategy ?? 'auto',
            propertyName: $this->propertyName,
        );
    }
}
