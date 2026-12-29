<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Schema;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;

/** Says otherwise of its table than {@see NoteOfTwoModel}; of `open` it says the same in another way. */
#[FromTable(name: 'notes_of_two')]
final readonly class NoteOfTwoSliceModel
{
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(name: 'made_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $madeAt,
        #[Column(type: MySqlType::Varchar, length: 64)]
        public ?string $title,
        #[Column(type: MySqlType::Varchar, length: 8)]
        public string $state,
        #[Column(type: MySqlType::Varchar, length: 8)]
        public string $code,
        #[Column(type: MySqlType::Boolean, default: 0)]
        public bool $open,
        #[Column(type: MySqlType::Int, default: '0')]
        public int $rank,
        #[Column(type: MySqlType::Int)]
        public int $pages,
        #[Column(type: MySqlType::Varchar, length: 64)]
        public ?string $tenant_id,
    ) {}
}
