<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Schema;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Attribute\TenantScoped;

/** One table with {@see NoteOfTwoSliceModel}: SchemaCollectorSharedColumnTest. */
#[FromTable(name: 'notes_of_two')]
#[TenantScoped(strategy: 'same_storage')]
final readonly class NoteOfTwoModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: MySqlType::Datetime)]
        public ?\DateTimeImmutable $made_at,
        #[Column(type: MySqlType::Varchar, length: 32)]
        public string $title,
        #[Column(type: MySqlType::Varchar, length: 8, default: 'new')]
        public string $state,
        #[Column(type: MySqlType::Varchar, length: 8)]
        public string $code,
        #[Column(type: MySqlType::Boolean, default: false)]
        public bool $open,
        #[Column(type: MySqlType::Int, default: 0)]
        public int $rank,
    ) {}
}
