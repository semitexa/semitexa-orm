<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Application\Service\Schema\SqliteSchemaComparator;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\ManyToMany;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Exception\ConstraintViolationException;

#[FromTable(name: 'chat_users')]
final readonly class ChatUserModel
{
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
    ) {}
}

/** Members and banned users: two pivots of the same two columns. */
#[FromTable(name: 'chat_groups')]
final readonly class ChatGroupModel
{
    /**
     * @param list<ChatUserModel> $members
     * @param list<ChatUserModel> $banned
     */
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[ManyToMany(target: ChatUserModel::class, pivotTable: 'chat_members', foreignKey: 'group_id', relatedKey: 'user_id')]
        public array $members = [],
        #[ManyToMany(target: ChatUserModel::class, pivotTable: 'chat_banned', foreignKey: 'group_id', relatedKey: 'user_id')]
        public array $banned = [],
    ) {}
}

#[FromTable(name: 'chat_rooms')]
#[Index(columns: ['status'], name: 'idx_status')]
final readonly class ChatRoomModel
{
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: MySqlType::Int)]
        public int $status,
    ) {}
}

#[FromTable(name: 'chat_calls')]
#[Index(columns: ['status'], name: 'IDX_status')]
final readonly class ChatCallModel
{
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: MySqlType::Int)]
        public int $status,
    ) {}
}

/** The name of an index is one for a whole SQLite database (tk-orm-sqlite-two-pivots-of-the-same-columns-cannot-be-made). */
final class SqliteIndexNamesTest extends TestCase
{
    private SqliteAdapter $database;

    protected function setUp(): void
    {
        $this->database = new SqliteAdapter('sqlite::memory:');
    }

    #[Test]
    public function two_pivots_of_the_same_columns_are_both_made(): void
    {
        $this->sync();

        self::assertSame(['chat_banned', 'chat_members'], $this->tablesWithAPairOnce());
        self::assertSame([], $this->plan());
    }

    /** One pivot was made by an older version, under the name without its table: it keeps the index, and the other is made. */
    #[Test]
    #[TestWith(['chat_members'])]
    #[TestWith(['chat_banned'])]
    public function a_pivot_made_before_keeps_its_index(string $made): void
    {
        $this->sync();
        $other = $made === 'chat_members' ? 'chat_banned' : 'chat_members';
        $this->database->execute("DROP TABLE {$other}");
        $this->database->execute("DROP INDEX uniq_{$made}_group_id_user_id");
        $this->database->execute("CREATE UNIQUE INDEX uniq_group_id_user_id ON {$made} (group_id, user_id)");

        self::assertSame([], array_values(array_filter($this->plan(), static fn (DdlOperation $operation): bool => $operation->tableName === $made)));
        $this->sync();

        self::assertSame(['chat_banned', 'chat_members'], $this->tablesWithAPairOnce());
        self::assertSame([], $this->plan());
    }

    #[Test]
    public function one_name_given_to_the_indexes_of_two_tables_is_said_before_the_sync(): void
    {
        self::assertSame(
            ["Tables 'chat_calls' and 'chat_rooms' each declare an index named 'idx_status'."
                . ' In this database the name of an index is one for all tables: give each its own.'],
            $this->errors('sqlite', [ChatRoomModel::class, ChatCallModel::class]),
        );
        self::assertSame([], $this->errors('mysql', [ChatRoomModel::class, ChatCallModel::class]), 'there a name belongs to its table');
        self::assertSame([], $this->errors('sqlite', [ChatRoomModel::class, ChatGroupModel::class, ChatUserModel::class]));
    }

    /** MySQL has it per table, so nothing is renamed there. */
    #[Test]
    public function the_index_of_a_pivot_has_the_name_on_mysql_that_it_had(): void
    {
        $tables = $this->collector('mysql', [ChatGroupModel::class, ChatUserModel::class])->collect();

        self::assertSame('uniq_group_id_user_id', $tables['chat_members']->getIndexes()[0]->name);
        self::assertSame('uniq_group_id_user_id', $tables['chat_banned']->getIndexes()[0]->name);
    }

    private function sync(): void
    {
        foreach ($this->plan() as $operation) {
            $this->database->execute($operation->sql);
        }
    }

    /** @return DdlOperation[] */
    private function plan(): array
    {
        $collector = $this->collector('sqlite', [ChatGroupModel::class, ChatUserModel::class]);
        $schema = $collector->collect();
        self::assertSame([], $collector->getErrors());

        return (new SyncEngine($this->database))->buildPlan((new SqliteSchemaComparator($this->database))->compare($schema))->getOperations();
    }

    /** @return list<string> the pivots that refuse the same pair a second time */
    private function tablesWithAPairOnce(): array
    {
        $this->database->execute('INSERT INTO chat_groups (id) VALUES (1)');
        $this->database->execute('INSERT INTO chat_users (id) VALUES (2)');
        $refuse = [];
        foreach (['chat_banned', 'chat_members'] as $pivot) {
            $this->database->execute("INSERT INTO {$pivot} (group_id, user_id) VALUES (1, 2)");
            try {
                $this->database->execute("INSERT INTO {$pivot} (group_id, user_id) VALUES (1, 2)");
            } catch (ConstraintViolationException $e) {
                self::assertStringContainsString('UNIQUE', $e->getMessage());
                $refuse[] = $pivot;
            }
        }

        return $refuse;
    }

    /**
     * @param list<class-string> $models
     * @return list<string>
     */
    private function errors(string $driver, array $models): array
    {
        $collector = $this->collector($driver, $models);
        $collector->collect();

        return array_values($collector->getErrors());
    }

    /** @param list<class-string> $models */
    private function collector(string $driver, array $models): SchemaCollector
    {
        $discovery = self::createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn($models);

        return new SchemaCollector(classDiscovery: $discovery, driver: $driver);
    }
}
