<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Query;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\PrimaryKey;

#[FromTable(name: 'text_places')]
#[Index(columns: ['code'], unique: true)]
final readonly class PlaceResourceModel
{
    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,
        #[Column(type: MySqlType::Varchar, length: 100)]
        public string $name,
        #[Column(type: MySqlType::Text)]
        public ?string $about,
        #[Column(type: MySqlType::Varchar, length: 100)]
        public string $code,
    ) {}
}
