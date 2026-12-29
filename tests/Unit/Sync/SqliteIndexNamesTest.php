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
use Semitexa\Orm\Domain\Model\ExecutionPlan;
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

#[FromTable(name: 'chat_topics')]
#[Index(columns: ['calls_status'])]
#[Index(columns: ['status'])]
final readonly class ChatTopicModel
{
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: MySqlType::Int)]
        public int $calls_status,
        #[Column(type: MySqlType::Int)]
        public int $status,
    ) {}
}

/** Its index, that nobody named, comes out as one of chat_topics. */
#[FromTable(name: 'chat_topics_calls')]
#[Index(columns: ['status'])]
final readonly class ChatTopicCallModel
{
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: MySqlType::Int)]
        public int $status,
    ) {}
}

/** Put together of its words alone, the name of each index here is that of another one. */
#[FromTable(name: 'chats')]
#[Index(columns: ['lead_user_id', 'group_id'], unique: true)]
final readonly class ChatModel
{
    /**
     * @param list<ChatUserModel> $leads
     * @param list<ChatUserModel> $visitors
     * @param list<ChatUserModel> $chatVisitors
     * @param list<ChatUserModel> $people
     */
    public function __construct(
        #[PrimaryKey]
        #[Column(type: MySqlType::Int)]
        public int $id,
        #[Column(type: MySqlType::Int)]
        public int $lead_user_id,
        #[Column(type: MySqlType::Int)]
        public int $group_id,
        #[ManyToMany(target: ChatUserModel::class, pivotTable: 'chats_lead', foreignKey: 'user_id', relatedKey: 'group_id')]
        public array $leads = [],
        #[ManyToMany(target: ChatUserModel::class, pivotTable: 'visit', foreignKey: 'chat_user_id', relatedKey: 'group_id')]
        public array $visitors = [],
        #[ManyToMany(target: ChatUserModel::class, pivotTable: 'visit_chat', foreignKey: 'user_id', relatedKey: 'group_id')]
        public array $chatVisitors = [],
        #[ManyToMany(target: ChatUserModel::class, pivotTable: 'chat', foreignKey: 'user_id', relatedKey: 'group_id')]
        public array $people = [],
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
        $this->nameAsBefore($made, 'group_id', 'user_id');

        self::assertSame([], array_values(array_filter($this->plan(), static fn (DdlOperation $operation): bool => $operation->tableName === $made)));
        $this->sync();

        self::assertSame(['chat_banned', 'chat_members'], $this->tablesWithAPairOnce());
        self::assertSame([], $this->plan());
    }

    /** Review of orm#172. An index of a table and a pivot's, two pivots', and the older name of one with what another is called now. */
    #[Test]
    public function names_whose_words_read_alike_do_not_meet(): void
    {
        $models = [ChatModel::class, ChatUserModel::class];
        $this->sync($models);
        self::assertSame([], $this->plan($models));

        $this->nameAsBefore('visit', 'chat_user_id', 'group_id');
        $this->database->execute('DROP TABLE chat');
        self::assertNotSame([], $this->plan($models));
        $this->sync($models);
        self::assertSame([], $this->plan($models));
    }

    /** Review of orm#172: an index that lets some pairs in twice was kept for the one the pivot has to have, whatever its name. */
    #[Test]
    #[TestWith(['(group_id, user_id) WHERE group_id > 1', 'a_part'])]
    #[TestWith(['(group_id, user_id, nullif(user_id, user_id))', 'a_part'])]
    #[TestWith(['(group_id, user_id) WHERE group_id > 1', null])]
    #[TestWith(['(group_id, user_id, nullif(user_id, user_id))', null])]
    public function an_index_that_lets_a_pair_in_twice_is_not_taken_for_the_one_of_the_pivot(string $of, ?string $named): void
    {
        $this->sync();
        $own = $this->indexOf('chat_members');
        $this->database->execute("DROP INDEX {$own}");
        $this->database->execute('CREATE UNIQUE INDEX ' . ($named ?? $own) . " ON chat_members {$of}");

        $this->sync();

        self::assertSame(['chat_banned', 'chat_members'], $this->tablesWithAPairOnce());
        self::assertSame([], $this->plan());
    }

    /** Review of orm#172: the index was not dropped, being asked for by --allow-destructive alone, and to make it anew stopped all the rest. */
    #[Test]
    #[TestWith(['CREATE UNIQUE INDEX', '(group_id, user_id) WHERE group_id > 1'])]
    #[TestWith(['CREATE INDEX', '(group_id)'])]
    #[TestWith(['CREATE INDEX', '(group_id)', true])]
    public function a_sync_that_may_drop_nothing_makes_the_rest_and_leaves_such_an_index(string $make, string $of, bool $inCapitals = false): void
    {
        $this->sync();
        $own = $this->indexOf('chat_members');
        $this->database->execute("DROP INDEX {$own}");
        $own = $inCapitals ? strtoupper($own) : $own;
        $this->database->execute("{$make} {$own} ON chat_members {$of}");
        $this->database->execute('DROP TABLE chat_banned');
        $engine = new SyncEngine($this->database);

        $engine->execute($this->executionPlan());
        self::assertSame(['chat_banned'], $this->tablesWithAPairOnce());
        self::assertSame($own, $this->indexOf('chat_members'));

        $engine->execute($this->executionPlan(), allowDestructive: true);
        self::assertSame(['chat_banned', 'chat_members'], $this->tablesWithAPairOnce());
        self::assertSame([], $this->plan());
    }

    /** The database knows both by their names in any letters, so there is nothing to make, and to try stopped the sync. */
    #[Test]
    public function an_index_written_in_other_letters_is_the_one_that_is_there(): void
    {
        $this->sync();
        $own = $this->indexOf('chat_members');
        $this->database->execute("DROP INDEX {$own}");
        $this->database->execute('CREATE UNIQUE INDEX ' . strtoupper($own) . ' ON chat_members (GROUP_ID, user_id)');

        self::assertSame([], $this->plan());
    }

    #[Test]
    public function one_name_given_to_the_indexes_of_two_tables_is_said_before_the_sync(): void
    {
        self::assertSame(
            ["Tables 'chat_calls' and 'chat_rooms' each declare an index named 'idx_status'."
                . ' In this database the name of an index is one for all tables, so one of the two has to have another.'],
            $this->errors('sqlite', [ChatRoomModel::class, ChatCallModel::class]),
        );
        self::assertSame([], $this->errors('mysql', [ChatRoomModel::class, ChatCallModel::class]), 'there a name belongs to its table');
        self::assertStringContainsString("declare an index named 'idx_chat_topics_calls_status'.", implode('|', $this->errors('sqlite', [ChatTopicModel::class, ChatTopicCallModel::class])));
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

    /** Its index as a version before the table was part of the name made it. */
    private function nameAsBefore(string $pivot, string $foreignKey, string $relatedKey): void
    {
        $this->database->execute('DROP INDEX ' . $this->indexOf($pivot));
        $this->database->execute("CREATE UNIQUE INDEX uniq_{$foreignKey}_{$relatedKey} ON {$pivot} ({$foreignKey}, {$relatedKey})");
    }

    private function indexOf(string $pivot): string
    {
        $name = $this->database->execute("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = '{$pivot}' AND sql IS NOT NULL")->fetchColumn();
        self::assertIsString($name);

        return $name;
    }

    /** @param list<class-string> $models */
    private function sync(array $models = [ChatGroupModel::class, ChatUserModel::class]): void
    {
        foreach ($this->plan($models) as $operation) {
            $this->database->execute($operation->sql);
        }
    }

    /**
     * @param list<class-string> $models
     * @return DdlOperation[]
     */
    private function plan(array $models = [ChatGroupModel::class, ChatUserModel::class]): array
    {
        return $this->executionPlan($models)->getOperations();
    }

    /** @param list<class-string> $models */
    private function executionPlan(array $models = [ChatGroupModel::class, ChatUserModel::class]): ExecutionPlan
    {
        $collector = $this->collector('sqlite', $models);
        $schema = $collector->collect();
        self::assertSame([], $collector->getErrors());

        return (new SyncEngine($this->database))->buildPlan((new SqliteSchemaComparator($this->database))->compare($schema));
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
        foreach (['chat_banned', 'chat_members', 'chat_users', 'chat_groups'] as $table) {
            $this->database->execute("DELETE FROM {$table}");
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
