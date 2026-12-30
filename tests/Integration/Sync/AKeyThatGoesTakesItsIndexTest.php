<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Sync;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\MySqlType;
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
     * @param list<string> $byHand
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
            $this->orm->getAdapter()->execute($sql);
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
    }

    /** It serves the key of another table as well, which this sync leaves alone. MySQL refuses to drop it (1553). */
    #[Test]
    public function an_index_that_another_key_points_at_does_not_go_with_this_one(): void
    {
        $this->sync(UnkeyedBookOfAShelf::class);
        [$key] = $this->keys();
        $this->orm->getAdapter()->execute('CREATE UNIQUE INDEX by_hand ON unkeyed_book (shelf_id)');
        $this->orm->getAdapter()->execute('CREATE TABLE ' . self::FOREIGN . ' (id INT PRIMARY KEY, shelf BIGINT, FOREIGN KEY (shelf) REFERENCES unkeyed_book (shelf_id))');

        self::assertSame(["Drop FK constraint '{$key}' from 'unkeyed_book'"], $this->sync(UnkeyedBook::class, allowDestructive: true));
        self::assertSame([[], ['by_hand']], [$this->keys(), $this->indexes()]);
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
     * @return list<string> what was done
     */
    private function sync(string $book, bool $allowDestructive = false): array
    {
        $discovery = $this->createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn([UnkeyedShelf::class, $book]);
        // The code knows these tables: any other of a shared database would read as one to mark for a drop.
        $others = array_diff($this->column('SELECT TABLE_NAME AS v FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'), self::TABLES);
        $comparator = new SchemaComparator($this->orm->getAdapter(), $this->column('SELECT DATABASE() AS v')[0] ?? '', $others);
        $engine = $this->orm->getSyncEngine();
        $plan = $engine->buildPlan($comparator->compare((new SchemaCollector($discovery, 'mysql'))->collect()));

        return array_values(array_map(static fn (DdlOperation $done): string => $done->description, $engine->execute($plan, $allowDestructive)));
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
