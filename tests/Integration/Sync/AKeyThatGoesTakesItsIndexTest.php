<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Sync;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Application\Service\Schema\SchemaComparator;
use Semitexa\Orm\Attribute\BelongsTo;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Support\RequiresDatabase;

#[FromTable(name: 'unkeyed_shelf')]
final readonly class UnkeyedShelf
{
    public function __construct(#[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id) {}
}

#[FromTable(name: 'unkeyed_shelf')]
final readonly class UnkeyedShelfInARoom
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'room', type: MySqlType::Int)] public int $room = 0,
    ) {}
}

#[FromTable(name: 'unkeyed_book')]
final readonly class UnkeyedBookOfAShelf
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint)] public int $shelf_id = 0,
        #[Column(name: 'place', type: MySqlType::Int)] public int $place = 0,
        #[BelongsTo(target: UnkeyedShelf::class, foreignKey: 'shelf_id')] public ?UnkeyedShelf $shelf = null,
    ) {}
}

#[FromTable(name: 'unkeyed_book')]
final readonly class UnkeyedBook
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint)] public int $shelf_id = 0,
        #[Column(name: 'place', type: MySqlType::Int)] public int $place = 0,
    ) {}
}

#[FromTable(name: 'unkeyed_book')]
#[Index(columns: ['shelf_id'], name: 'idx_shelf')]
final readonly class UnkeyedBookFoundByItsShelf
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint)] public int $shelf_id = 0,
        #[Column(name: 'place', type: MySqlType::Int)] public int $place = 0,
    ) {}
}

#[FromTable(name: 'unkeyed_book')]
#[Index(columns: ['shelf_id', 'place'], name: 'idx_place')]
final readonly class UnkeyedBookFoundByItsPlace
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint)] public int $shelf_id = 0,
        #[Column(name: 'place', type: MySqlType::Int)] public int $place = 0,
    ) {}
}

#[FromTable(name: 'unkeyed_book')]
#[Index(columns: ['shelf_id'], unique: true, name: 'uniq_shelf')]
final readonly class UnkeyedBookAloneOnItsShelf
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint)] public int $shelf_id = 0,
        #[Column(name: 'place', type: MySqlType::Int)] public int $place = 0,
    ) {}
}

#[FromTable(name: 'unkeyed_book')]
#[Index(columns: ['place', 'shelf_id'], unique: true, name: 'uniq_turned')]
final readonly class UnkeyedBookAloneInItsPlace
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint)] public int $shelf_id = 0,
        #[Column(name: 'place', type: MySqlType::Int)] public int $place = 0,
    ) {}
}

/**
 * tk-orm-index-of-a-key-that-goes-is-dropped-a-sync-later: the sync that dropped a key left its index, since a key rested
 * on it, and the next one dropped it. What MySQL does by itself with an index it has made for a key is why this needs MySQL.
 */
final class AKeyThatGoesTakesItsIndexTest extends TestCase
{
    use RequiresDatabase;

    private const array TABLES = ['unkeyed_book', 'unkeyed_shelf'];
    /** Of somebody else: the sync is told to leave it. */
    private const string FOREIGN = 'unkeyed_of_others';

    private OrmManager $orm;

    protected function setUp(): void
    {
        $this->orm = self::mysqlOrm('SQLite drops no key of a table that is there');
        $this->dropAll();
    }

    protected function tearDown(): void
    {
        if (isset($this->orm)) {
            $this->dropAll();
            $this->orm->shutdown();
        }
    }

    /**
     * @param class-string $after
     * @param list<string> $byHand done between the two, {key} as below
     * @param list<string> $does {key}: the name of the key, and of the index MySQL makes for it
     * @param list<string> $left
     */
    #[Test]
    #[DataProvider('cases')]
    public function one_sync_drops_the_key_and_what_it_rested_on(string $after, array $byHand, array $does, array $left): void
    {
        $this->sync(UnkeyedBookOfAShelf::class);
        $key = $this->keys()[0] ?? '';
        foreach ($byHand as $sql) {
            $this->orm->getAdapter()->execute(str_replace('{key}', SqlIdentifier::quote($key, '`'), $sql));
        }

        self::assertSame(array_map(static fn (string $what): string => str_replace('{key}', $key, $what), $does), $this->sync($after, allowDestructive: true));

        self::assertSame([], $this->keys());
        self::assertSame($left, $this->indexes());
        self::assertSame([], $this->sync($after, allowDestructive: true), 'nothing is left to do');
    }

    /** @return iterable<string, array{class-string, list<string>, list<string>, list<string>}> */
    public static function cases(): iterable
    {
        $key = "Drop FK constraint '{key}' from 'unkeyed_book'";
        $made = "Drop index '{key}' from 'unkeyed_book'";
        $byHand = "Drop index 'by_hand' from 'unkeyed_book'";
        $hand = 'CREATE INDEX by_hand ON unkeyed_book (shelf_id)';

        yield 'the one MySQL made for the key' => [UnkeyedBook::class, [], [$key, $made], []];
        yield 'the one a hand made for it' => [UnkeyedBook::class, [$hand], [$key, $byHand], []];
        yield 'one of more columns' => [UnkeyedBook::class, ['CREATE INDEX by_hand ON unkeyed_book (shelf_id, place)'], [$key, $byHand], []];
        // MySQL takes the one it made away when the declared one is added, and a DROP after that finds nothing (1091).
        yield 'and one of its columns is declared' => [UnkeyedBookFoundByItsShelf::class, [], [$key, $made, "Add index 'idx_shelf' on 'unkeyed_book'"], ['idx_shelf']];
        yield 'and one is declared that begins with its columns' => [UnkeyedBookFoundByItsPlace::class, [], [$key, $made, "Add index 'idx_place' on 'unkeyed_book'"], ['idx_place']];
        // No two books may get one shelf in between, so here the new one is there first. MySQL makes no unique one by itself.
        yield 'and a unique one gets another name' => [
            UnkeyedBookAloneOnItsShelf::class, ['CREATE UNIQUE INDEX by_hand ON unkeyed_book (shelf_id)'], [$key, "Add index 'uniq_shelf' on 'unkeyed_book'", $byHand], ['uniq_shelf'],
        ];

        // What a sync left that dropped the key alone. MySQL still knows whose the index is.
        $gone = 'ALTER TABLE unkeyed_book DROP FOREIGN KEY {key}';
        yield 'the key went before' => [UnkeyedBook::class, [$gone], [$made], []];
        yield 'the key went before, and one of its columns is declared' => [UnkeyedBookFoundByItsShelf::class, [$gone], [$made, "Add index 'idx_shelf' on 'unkeyed_book'"], ['idx_shelf']];
        yield 'the key went before, and one is declared that begins with its columns' => [UnkeyedBookFoundByItsPlace::class, [$gone], [$made, "Add index 'idx_place' on 'unkeyed_book'"], ['idx_place']];
    }

    /**
     * tk-orm-index-that-another-table-points-at-stops-the-sync. The other table is not the code's, so its key stays, and
     * MySQL drops no index that is the last to be what the key points at (1553): the sync stopped there, each time.
     *
     * @param class-string $after
     * @param list<string> $byHand
     * @param list<string> $does
     * @param list<string> $left
     */
    #[Test]
    #[DataProvider('pointedAt')]
    public function what_a_key_of_another_table_points_at_stays_and_the_rest_is_done(string $after, string $pointsAt, array $byHand, array $does, array $left, bool $strict = true): void
    {
        $this->sync(UnkeyedBook::class);
        foreach ($byHand as $sql) {
            $this->orm->getAdapter()->execute($sql);
        }
        $this->pointAt($pointsAt, $strict);

        self::assertSame($does, $this->sync($after, allowDestructive: true));

        self::assertSame($left, $this->indexes());
        self::assertSame([], $this->sync($after, allowDestructive: true), 'nothing is left to do');
        self::assertCount(1, $this->column("SELECT CONSTRAINT_NAME AS v FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = '" . self::FOREIGN . "'"));
    }

    /** @return iterable<string, array{0: class-string, 1: string, 2: list<string>, 3: list<string>, 4: list<string>, 5?: bool}> */
    public static function pointedAt(): iterable
    {
        $parent = 'CREATE UNIQUE INDEX by_hand ON unkeyed_book (shelf_id)';
        $drop = static fn (string $name): string => "Drop index '{$name}' from 'unkeyed_book'";
        $add = static fn (string $name): string => "Add index '{$name}' on 'unkeyed_book'";

        yield 'the last one' => [UnkeyedBook::class, 'shelf_id', [$parent], [], ['by_hand']];
        yield 'beside others that go' => [
            UnkeyedBook::class, 'shelf_id', [$parent, 'CREATE INDEX a_plain ON unkeyed_book (shelf_id)', 'CREATE UNIQUE INDEX a_wider ON unkeyed_book (shelf_id, place)'], [$drop('a_plain'), $drop('a_wider')], ['by_hand'],
        ];
        yield 'one of two alike' => [UnkeyedBook::class, 'shelf_id', [$parent, 'CREATE UNIQUE INDEX second ON unkeyed_book (shelf_id)'], [$drop('second')], ['by_hand']];
        yield 'of two columns in their order' => [
            UnkeyedBook::class, 'shelf_id, place', ['CREATE UNIQUE INDEX by_hand ON unkeyed_book (shelf_id, place)', 'CREATE UNIQUE INDEX a_turned ON unkeyed_book (place, shelf_id)'], [$drop('a_turned')], ['by_hand'],
        ];
        yield 'one not unique is declared' => [UnkeyedBookFoundByItsShelf::class, 'shelf_id', [$parent], [$add('idx_shelf')], ['by_hand', 'idx_shelf']];
        yield 'a unique one is declared, and is there first' => [UnkeyedBookAloneOnItsShelf::class, 'shelf_id', [$parent], [$add('uniq_shelf'), $drop('by_hand')], ['uniq_shelf']];
        yield 'the declared name is on other columns' => [
            UnkeyedBookAloneOnItsShelf::class, 'shelf_id', [$parent, 'CREATE UNIQUE INDEX uniq_shelf ON unkeyed_book (place)'], ["Recreate index 'uniq_shelf' on 'unkeyed_book'", $drop('by_hand')], ['uniq_shelf'],
        ];
        yield 'and the one that had them is not the last' => [
            UnkeyedBookFoundByItsPlace::class, 'shelf_id', ['CREATE UNIQUE INDEX idx_place ON unkeyed_book (shelf_id)', 'CREATE UNIQUE INDEX second ON unkeyed_book (shelf_id)'], ["Recreate index 'idx_place' on 'unkeyed_book'"], ['idx_place', 'second'],
        ];
        yield 'a unique one is declared of its columns in another order' => [
            UnkeyedBookAloneInItsPlace::class, 'shelf_id, place', ['CREATE UNIQUE INDEX by_hand ON unkeyed_book (shelf_id, place)'], [$add('uniq_turned')], ['by_hand', 'uniq_turned'],
        ];
        // restrict_fk_on_non_standard_key = OFF, or MySQL before 8.4: the key points at whatever index its columns lead.
        $plain = 'CREATE INDEX by_hand ON unkeyed_book (shelf_id)';
        yield 'none is unique' => [UnkeyedBook::class, 'shelf_id', [$plain, 'CREATE UNIQUE INDEX wider ON unkeyed_book (shelf_id, place)'], [], ['by_hand', 'wider'], false];
        yield 'none is unique, and one is declared' => [UnkeyedBookAloneOnItsShelf::class, 'shelf_id', [$plain], [$add('uniq_shelf'), $drop('by_hand')], ['uniq_shelf'], false];
        yield 'the primary key is what it points at' => [UnkeyedBook::class, 'id', ['CREATE INDEX by_hand ON unkeyed_book (id, place)'], [$drop('by_hand')], []];
    }

    /** The key that points at it goes as well, so nothing needs it afterwards. */
    #[Test]
    public function what_only_a_key_that_goes_points_at_goes_with_it(): void
    {
        $this->sync(UnkeyedBook::class);
        $this->orm->getAdapter()->execute('CREATE UNIQUE INDEX by_hand ON unkeyed_book (shelf_id)');
        $this->orm->getAdapter()->execute('ALTER TABLE unkeyed_shelf ADD CONSTRAINT to_the_book FOREIGN KEY (id) REFERENCES unkeyed_book (shelf_id)');

        self::assertSame(["Drop FK constraint 'to_the_book' from 'unkeyed_shelf'", "Drop index 'by_hand' from 'unkeyed_book'"], $this->sync(UnkeyedBook::class, allowDestructive: true));
        self::assertSame([], $this->sync(UnkeyedBook::class, allowDestructive: true), 'nothing is left to do');
    }

    /** One that is there already is what a key to come rests on. Dropped after the key was made, it stopped the sync: 1553, or 1091 for one MySQL had made. */
    #[Test]
    public function an_index_that_is_there_before_the_key_stays_for_it(): void
    {
        $this->sync(UnkeyedBook::class);
        $this->orm->getAdapter()->execute('CREATE INDEX by_hand ON unkeyed_book (shelf_id)');
        $made = $this->sync(UnkeyedBookOfAShelf::class, allowDestructive: true);
        self::assertCount(1, $made, implode('; ', $made));
        self::assertSame(['by_hand'], $this->indexes());
        self::assertSame([], $this->sync(UnkeyedBookOfAShelf::class, allowDestructive: true), 'nothing is left to do');

        $keys = $this->keys();
        $dropTheKey = 'ALTER TABLE unkeyed_book DROP FOREIGN KEY ' . SqlIdentifier::quote($keys[0] ?? '', '`');
        $this->orm->getAdapter()->execute($dropTheKey . ', DROP INDEX by_hand');
        self::assertSame($made, $this->sync(UnkeyedBookOfAShelf::class, allowDestructive: true));
        $this->orm->getAdapter()->execute($dropTheKey);
        self::assertSame($keys, $this->indexes(), 'the one MySQL had made for it is left');
        self::assertSame($made, $this->sync(UnkeyedBookOfAShelf::class, allowDestructive: true));
        self::assertSame([], $this->sync(UnkeyedBookOfAShelf::class, allowDestructive: true), 'nothing is left to do');
    }

    /**
     * To the comparison a key of two columns that has the name of the declared one is that one, by the last of them: it
     * stays, and what it rests on at both ends with it. Under another name it goes, and all of that too.
     *
     * @param list<string> $does {key} as above
     */
    #[Test]
    #[TestWith([true, ["Drop index 'another' from 'unkeyed_book'", "Drop index 'another' from 'unkeyed_shelf'"]])]
    #[TestWith([false, [
        "Drop FK constraint 'by_hand' from 'unkeyed_book'", "Add FK constraint '{key}' on 'unkeyed_book'.shelf_id → 'unkeyed_shelf'.id",
        "Drop index 'another' from 'unkeyed_book'", "Drop index 'by_hand' from 'unkeyed_book'", "Drop index 'another' from 'unkeyed_shelf'", "Drop index 'by_hand' from 'unkeyed_shelf'",
    ]])]
    public function what_a_key_of_two_columns_rests_on_stays_and_goes_with_it(bool $itsName, array $does): void
    {
        $this->sync(UnkeyedBookOfAShelf::class, shelf: UnkeyedShelfInARoom::class);
        $key = $this->keys()[0] ?? '';
        $name = SqlIdentifier::quote($key, '`');
        foreach ([
            "ALTER TABLE unkeyed_book DROP FOREIGN KEY {$name}, DROP INDEX {$name}, ADD INDEX by_hand (place, shelf_id), ADD INDEX another (place)",
            'ALTER TABLE unkeyed_shelf ADD UNIQUE INDEX by_hand (room, id), ADD INDEX another (room)',
            'ALTER TABLE unkeyed_book ADD CONSTRAINT ' . ($itsName ? $name : 'by_hand') . ' FOREIGN KEY (place, shelf_id) REFERENCES unkeyed_shelf (room, id) ON DELETE RESTRICT ON UPDATE RESTRICT',
        ] as $sql) {
            $this->orm->getAdapter()->execute($sql);
        }
        $sync = fn (): array => $this->sync(UnkeyedBookOfAShelf::class, allowDestructive: true, shelf: UnkeyedShelfInARoom::class);

        self::assertSame(array_map(static fn (string $what): string => str_replace('{key}', $key, $what), $does), $sync());
        self::assertSame([], $sync(), 'nothing is left to do');
    }

    /** Without the flag the key stays, and so does what it rests on. */
    #[Test]
    public function a_sync_that_may_not_drop_the_key_leaves_its_index(): void
    {
        $this->sync(UnkeyedBookOfAShelf::class);
        [$keys, $indexes] = [$this->keys(), $this->indexes()];
        self::assertCount(1, $keys);

        self::assertSame([], $this->sync(UnkeyedBook::class));
        self::assertSame([$keys, $indexes], [$this->keys(), $this->indexes()]);

        self::assertSame(["Add index 'idx_shelf' on 'unkeyed_book'"], $this->sync(UnkeyedBookFoundByItsShelf::class));
        self::assertSame([$keys, ['idx_shelf']], [$this->keys(), $this->indexes()]);
        self::assertSame(["Drop FK constraint '{$keys[0]}' from 'unkeyed_book'"], $this->sync(UnkeyedBookFoundByItsShelf::class, allowDestructive: true));
        self::assertSame([], $this->sync(UnkeyedBookFoundByItsShelf::class, allowDestructive: true), 'nothing is left to do');
    }

    /** Two keys on one column rest on one index: the one in the code needs it when the other has gone. */
    #[Test]
    public function an_index_that_a_key_of_the_code_rests_on_stays(): void
    {
        $this->sync(UnkeyedBookOfAShelf::class);
        $keys = $this->keys();
        $this->orm->getAdapter()->execute('CREATE TABLE ' . self::FOREIGN . ' (id BIGINT PRIMARY KEY)');
        $this->orm->getAdapter()->execute('ALTER TABLE unkeyed_book ADD CONSTRAINT by_hand FOREIGN KEY (shelf_id) REFERENCES ' . self::FOREIGN . ' (id)');
        $indexes = $this->indexes();
        self::assertCount(1, $indexes);

        self::assertSame(["Drop FK constraint 'by_hand' from 'unkeyed_book'"], $this->sync(UnkeyedBookOfAShelf::class, allowDestructive: true));
        self::assertSame([$keys, $indexes], [$this->keys(), $this->indexes()]);
        self::assertSame([], $this->sync(UnkeyedBookOfAShelf::class, allowDestructive: true), 'nothing is left to do');
    }

    /** The key a hand made goes, and the one the code declares comes in its place. The index is MySQL's to change. */
    #[Test]
    public function an_index_that_a_key_to_come_will_rest_on_is_left_to_it(): void
    {
        $this->sync(UnkeyedBook::class);
        $this->orm->getAdapter()->execute('ALTER TABLE unkeyed_book ADD CONSTRAINT by_hand FOREIGN KEY (shelf_id) REFERENCES unkeyed_shelf (id)');
        self::assertSame(['by_hand'], $this->indexes());

        $done = $this->sync(UnkeyedBookOfAShelf::class, allowDestructive: true);

        self::assertCount(2, $done, 'one key goes and one comes: ' . implode('; ', $done));
        self::assertCount(1, $this->keys());
        self::assertSame($this->keys(), $this->indexes());
        self::assertSame([], $this->sync(UnkeyedBookOfAShelf::class, allowDestructive: true), 'nothing is left to do');
    }

    /**
     * @param class-string $book
     * @param class-string $shelf
     * @return list<string> what was done
     */
    private function sync(string $book, bool $allowDestructive = false, string $shelf = UnkeyedShelf::class): array
    {
        $discovery = $this->createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn([$shelf, $book]);
        // The code knows these tables: any other of a shared database would read as one to mark for a drop.
        $others = array_diff($this->column('SELECT TABLE_NAME AS v FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'), self::TABLES);
        $comparator = new SchemaComparator($this->orm->getAdapter(), $this->column('SELECT DATABASE() AS v')[0] ?? '', $others);
        $engine = $this->orm->getSyncEngine();
        $plan = $engine->buildPlan($comparator->compare((new SchemaCollector($discovery, 'mysql'))->collect()));

        return array_values(array_map(static fn (DdlOperation $done): string => $done->description, $engine->execute($plan, $allowDestructive)));
    }

    private function pointAt(string $columns, bool $strict): void
    {
        $sql = 'CREATE TABLE ' . self::FOREIGN . " (n INT PRIMARY KEY, id BIGINT, shelf_id BIGINT, place INT, FOREIGN KEY ({$columns}) REFERENCES unkeyed_book ({$columns}))";
        $of = "SHOW VARIABLES LIKE 'restrict_fk_on_non_standard_key'";
        if ($strict || $this->orm->getAdapter()->query($of)->fetchAll() === []) {
            $this->orm->getAdapter()->execute($sql);

            return;
        }
        // Asked of one connection, so on that one: DDL ends a transaction, and a run() of its own would find it gone.
        $pool = $this->orm->getPool();
        $connection = $pool->pop();
        try {
            $connection->exec('SET SESSION restrict_fk_on_non_standard_key = OFF');
            $connection->exec($sql);
        } finally {
            $connection->exec('SET SESSION restrict_fk_on_non_standard_key = DEFAULT');
            $pool->push($connection);
        }
    }

    /** @return list<string> */
    private function keys(): array
    {
        return $this->column("SELECT CONSTRAINT_NAME AS v FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'unkeyed_book' ORDER BY v");
    }

    /** @return list<string> */
    private function indexes(): array
    {
        return $this->column("SELECT DISTINCT INDEX_NAME AS v FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'unkeyed_book' AND INDEX_NAME <> 'PRIMARY' ORDER BY v");
    }

    private function dropAll(): void
    {
        // The keys go either way between them, so all three in one statement.
        $this->orm->getAdapter()->execute('DROP TABLE IF EXISTS ' . implode(', ', [self::FOREIGN, ...self::TABLES]));
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        return array_map(static fn (array $row): string => is_string($row['v']) ? $row['v'] : '', array_values($this->orm->getAdapter()->query($sql)->fetchAll()));
    }
}
