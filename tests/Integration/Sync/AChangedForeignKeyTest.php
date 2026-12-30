<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Sync;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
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
use Semitexa\Orm\Domain\Enum\ForeignKeyAction;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Exception\ConstraintViolationException;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Support\RequiresDatabase;

#[FromTable(name: 'rekeyed_shelf')]
final readonly class RekeyedShelf
{
    public function __construct(#[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id) {}
}

#[FromTable(name: 'rekeyed_room')]
final readonly class RekeyedRoom
{
    public function __construct(#[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id) {}
}

#[FromTable(name: 'rekeyed_shelf')]
final readonly class RekeyedSmallShelf
{
    public function __construct(#[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Int)] public ?int $id) {}
}

#[FromTable(name: 'rekeyed_shelf')]
final readonly class RekeyedShelfNumberedByHand
{
    public function __construct(#[PrimaryKey(strategy: 'manual')] #[Column(type: MySqlType::Bigint)] public ?int $id) {}
}

#[FromTable(name: 'rekeyed_book')]
final readonly class RekeyedBookOfASmallShelf
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Int)] public int $shelf_id = 0,
        #[BelongsTo(target: RekeyedSmallShelf::class, foreignKey: 'shelf_id')] public ?RekeyedSmallShelf $shelf = null,
    ) {}
}

/** RESTRICT: its shelf has to be given. */
#[FromTable(name: 'rekeyed_book')]
final readonly class RekeyedBook
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint)] public int $shelf_id = 0,
        #[BelongsTo(target: RekeyedShelf::class, foreignKey: 'shelf_id')] public ?RekeyedShelf $shelf = null,
    ) {}
}

/** SET NULL: it may be without a shelf. */
#[FromTable(name: 'rekeyed_book')]
final readonly class RekeyedBookMayLieAbout
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint, nullable: true)] public ?int $shelf_id = null,
        #[BelongsTo(target: RekeyedShelf::class, foreignKey: 'shelf_id')] public ?RekeyedShelf $shelf = null,
    ) {}
}

#[FromTable(name: 'rekeyed_book')]
final readonly class RekeyedBookGoesWithItsShelf
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint)] public int $shelf_id = 0,
        #[BelongsTo(target: RekeyedShelf::class, foreignKey: 'shelf_id', onDelete: ForeignKeyAction::Cascade)] public ?RekeyedShelf $shelf = null,
    ) {}
}

#[FromTable(name: 'rekeyed_book')]
final readonly class RekeyedBookOfARoom
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint)] public int $shelf_id = 0,
        #[BelongsTo(target: RekeyedRoom::class, foreignKey: 'shelf_id')] public ?RekeyedRoom $shelf = null,
    ) {}
}

#[FromTable(name: 'rekeyed_book')]
#[Index(columns: ['shelf_id'], name: 'idx_book_shelf')]
final readonly class RekeyedBookFoundByItsShelf
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint)] public int $shelf_id = 0,
        #[BelongsTo(target: RekeyedShelf::class, foreignKey: 'shelf_id')] public ?RekeyedShelf $shelf = null,
    ) {}
}

/** Its key rests on an index with a name that another one takes in the version after it. */
#[FromTable(name: 'rekeyed_book')]
#[Index(columns: ['shelf_id'], name: 'idx_book_place')]
final readonly class RekeyedBookWithAPlace
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint)] public int $shelf_id = 0,
        #[Column(name: 'place', type: MySqlType::Int)] public int $place = 0,
        #[BelongsTo(target: RekeyedShelf::class, foreignKey: 'shelf_id')] public ?RekeyedShelf $shelf = null,
    ) {}
}

#[FromTable(name: 'rekeyed_book')]
#[Index(columns: ['place'], name: 'idx_book_place')]
#[Index(columns: ['shelf_id'], name: 'idx_book_shelf')]
final readonly class RekeyedBookWithAPlaceOfItsOwn
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint)] public int $shelf_id = 0,
        #[Column(name: 'place', type: MySqlType::Int)] public int $place = 0,
        #[BelongsTo(target: RekeyedShelf::class, foreignKey: 'shelf_id')] public ?RekeyedShelf $shelf = null,
    ) {}
}

#[FromTable(name: 'rekeyed_note')]
final readonly class RekeyedNote
{
    public function __construct(#[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id) {}
}

#[FromTable(name: 'rekeyed_note')]
final readonly class RekeyedNoteOnAShelf
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'shelf_id', type: MySqlType::Bigint, nullable: true)] public ?int $shelf_id = null,
        #[BelongsTo(target: RekeyedShelf::class, foreignKey: 'shelf_id')] public ?RekeyedShelf $shelf = null,
    ) {}
}

/**
 * One release later a relation says something else of its key, and the table is there with its rows. orm:sync passes
 * without --allow-destructive, as the deploy runs it. It dropped nothing then and added the new key under a name that
 * was taken: "1826 Duplicate foreign key constraint name", and whatever was planned after it was not done.
 */
final class AChangedForeignKeyTest extends TestCase
{
    use RequiresDatabase;

    private const TABLES = ['rekeyed_note', 'rekeyed_book', 'rekeyed_shelf', 'rekeyed_room'];

    private OrmManager $orm;

    protected function setUp(): void
    {
        $this->orm = self::mysqlOrm('SQLite changes no key of a table that is there');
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
     * The key rests on an index of the same column, and MySQL refuses to drop that one (1553): every sync with
     * --allow-destructive stopped there. It takes the one it made for the key away by itself; one that a hand made stays.
     *
     * @param list<string> $left
     */
    #[Test]
    #[TestWith([null, ['idx_book_shelf']])]
    #[TestWith(['CREATE INDEX by_hand ON rekeyed_book (SHELF_ID)', ['by_hand', 'idx_book_shelf']])]
    public function an_index_declared_for_the_column_of_a_key_is_made_beside_the_one_the_key_rests_on(?string $first, array $left): void
    {
        $this->sync(RekeyedBook::class);
        $first === null || $this->orm->getAdapter()->execute($first);

        self::assertSame(["Add index 'idx_book_shelf' on 'rekeyed_book'"], $this->sync(RekeyedBookFoundByItsShelf::class, allowDestructive: true));
        self::assertSame($left, $this->column("SELECT INDEX_NAME AS v FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rekeyed_book' AND INDEX_NAME <> 'PRIMARY' ORDER BY INDEX_NAME"));
        self::assertSame([], $this->sync(RekeyedBookFoundByItsShelf::class, allowDestructive: true), 'nothing is left to do');
    }

    /** MySQL refuses to replace it (1553) until the other one is there: every sync with --allow-destructive stopped at it. */
    #[Test]
    public function the_index_a_key_rests_on_changes_its_columns_when_another_one_serves_the_key(): void
    {
        $this->sync(RekeyedBookWithAPlace::class);

        self::assertSame(
            ["Add index 'idx_book_shelf' on 'rekeyed_book'", "Recreate index 'idx_book_place' on 'rekeyed_book'"],
            $this->sync(RekeyedBookWithAPlaceOfItsOwn::class, allowDestructive: true),
        );
        self::assertSame(
            ['idx_book_place:place', 'idx_book_shelf:shelf_id'],
            $this->column("SELECT CONCAT(INDEX_NAME, ':', COLUMN_NAME) AS v FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rekeyed_book' AND INDEX_NAME <> 'PRIMARY' ORDER BY INDEX_NAME"),
        );
        self::assertSame([], $this->sync(RekeyedBookWithAPlaceOfItsOwn::class, allowDestructive: true), 'nothing is left to do');
    }

    /**
     * @param class-string $before
     * @param class-string $after
     * @param list<string> $does
     */
    #[Test]
    #[DataProvider('changes')]
    public function a_sync_as_a_deploy_runs_it_puts_the_new_one_in_its_place(string $before, string $after, array $does, string $rule): void
    {
        $this->sync($before);
        $this->put('rekeyed_shelf', 'rekeyed_room');
        $this->orm->getAdapter()->execute('INSERT INTO rekeyed_book (id, shelf_id) VALUES (1, 7)');
        [$name, , $was] = $this->key();
        self::assertNotSame($rule, $was);

        $done = $this->sync($after);
        [$newName, $target, $is] = $this->key();

        self::assertSame($rule, $is);
        self::assertSame($after === RekeyedBookOfARoom::class ? 'rekeyed_room' : 'rekeyed_shelf', $target);
        self::assertSame(array_map(static fn (string $what): string => strtr($what, ['{old}' => $name, '{new}' => $newName]), $does), $done);
        self::assertNotSame($name, $newName);
        self::assertSame(['1:7'], $this->books());
        self::assertSame([], $this->sync($after, allowDestructive: true), 'nothing is left to do');

        // And back, to the name it had: the version before can be put in place again.
        $this->sync($before);
        self::assertSame([$name, 'rekeyed_shelf', $was], $this->key());
        self::assertSame([], $this->sync($before, allowDestructive: true));
    }

    /** @return iterable<string, array{class-string, class-string, list<string>, string}> */
    public static function changes(): iterable
    {
        $replace = "Replace FK constraint '{old}' on 'rekeyed_book'.shelf_id with '{new}': ";

        yield 'another ON DELETE' => [RekeyedBook::class, RekeyedBookGoesWithItsShelf::class, [$replace . 'ON DELETE: RESTRICT → CASCADE'], 'CASCADE'];
        yield 'its column may be empty now' => [RekeyedBook::class, RekeyedBookMayLieAbout::class, [
            "Alter column 'shelf_id' in 'rekeyed_book': nullable: NOT NULL → NULL; r" . substr($replace, 1) . 'ON DELETE: RESTRICT → SET NULL, ON UPDATE: RESTRICT → SET NULL',
        ], 'SET NULL'];
        yield 'its column has to have a value now' => [RekeyedBookMayLieAbout::class, RekeyedBook::class, [
            "Alter column 'shelf_id' in 'rekeyed_book': nullable: NULL → NOT NULL; r" . substr($replace, 1) . 'ON DELETE: SET NULL → RESTRICT, ON UPDATE: SET NULL → RESTRICT',
        ], 'RESTRICT'];
        yield 'another table, and rows that agree' => [RekeyedBookGoesWithItsShelf::class, RekeyedBookOfARoom::class, [$replace . 'to: rekeyed_shelf.id → rekeyed_room.id, ON DELETE: CASCADE → RESTRICT'], 'RESTRICT'];
    }

    #[Test]
    public function rows_that_the_new_one_refuses_leave_the_old_one_there_and_are_named_as_the_reason(): void
    {
        $this->sync(RekeyedBook::class);
        $this->put('rekeyed_shelf');
        $this->orm->getAdapter()->execute('INSERT INTO rekeyed_book (id, shelf_id) VALUES (1, 7)');
        $before = $this->key();

        try {
            $this->sync(RekeyedBookOfARoom::class);
            self::fail('no room has the id of that shelf');
        } catch (ConstraintViolationException $e) {
            self::assertStringContainsString("Replace FK constraint '{$before[0]}' on 'rekeyed_book'.shelf_id with", $e->getMessage());
            self::assertStringContainsString('a foreign key constraint fails', $e->getMessage());
        }

        self::assertSame(['fk_rekeyed_book_shelf_id', 'rekeyed_shelf', 'RESTRICT'], $before);
        self::assertSame($before, $this->key());

        $this->put('rekeyed_room');
        $this->sync(RekeyedBookOfARoom::class);
        self::assertSame('rekeyed_room', $this->key()[1]);
    }

    /** The column of the key gets another type with it. In three statements the old key was gone when the rows refused the new one. */
    #[Test]
    public function rows_that_refuse_the_new_one_leave_the_old_one_there_also_where_its_column_changes(): void
    {
        $this->sync(RekeyedBookOfASmallShelf::class, shelf: RekeyedSmallShelf::class);
        $this->put('rekeyed_shelf');
        $this->orm->getAdapter()->execute('INSERT INTO rekeyed_book (id, shelf_id) VALUES (1, 7)');
        $before = $this->key();

        try {
            $this->sync(RekeyedBookOfARoom::class, shelf: RekeyedSmallShelf::class);
            self::fail('no room has the id of that shelf');
        } catch (ConstraintViolationException $e) {
            self::assertStringContainsString("Alter column 'shelf_id' in 'rekeyed_book': type: int → bigint; replace FK constraint '{$before[0]}' on 'rekeyed_book'.shelf_id with", $e->getMessage());
        }

        self::assertSame($before, $this->key());
        self::assertSame(['int'], $this->column("SELECT DATA_TYPE AS v FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rekeyed_book' AND COLUMN_NAME = 'shelf_id'"));

        $this->put('rekeyed_room');
        $this->sync(RekeyedBookOfARoom::class, shelf: RekeyedSmallShelf::class);
        self::assertSame('rekeyed_room', $this->key()[1]);
        self::assertSame([], $this->sync(RekeyedBookOfARoom::class, allowDestructive: true, shelf: RekeyedSmallShelf::class));
    }

    /** A row without a shelf, and the shelf has to be given from now on: the message names the column, as without a key. */
    #[Test]
    public function a_row_without_a_value_refuses_the_column_and_leaves_the_key_as_it_was(): void
    {
        $this->sync(RekeyedBookMayLieAbout::class);
        $this->orm->getAdapter()->execute('INSERT INTO rekeyed_book (id, shelf_id) VALUES (1, NULL)');
        $before = $this->key();

        try {
            $this->sync(RekeyedBook::class);
            self::fail('a book lies about');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString("'shelf_id'", $e->getMessage());
        }

        self::assertSame($before, $this->key());
    }

    /**
     * The other end of the key gets another type, or numbers its rows from now on. In MySQL that takes the key away first,
     * and the two tables are two statements: a deploy leaves both alone and does the rest, a sync that is let drop does it all.
     *
     * @param class-string $book
     * @param class-string $shelf
     */
    #[Test]
    #[TestWith([RekeyedBookOfASmallShelf::class, RekeyedSmallShelf::class])]
    #[TestWith([RekeyedBook::class, RekeyedShelfNumberedByHand::class])]
    public function a_key_whose_other_end_changes_goes_only_when_that_is_allowed(string $book, string $shelf): void
    {
        $this->sync($book, shelf: $shelf);
        $this->put('rekeyed_shelf');
        $this->orm->getAdapter()->execute('INSERT INTO rekeyed_book (id, shelf_id) VALUES (1, 7)');
        $before = $this->key();

        self::assertSame([], $this->sync(RekeyedBookGoesWithItsShelf::class), 'MySQL changes neither under a key (3780, 1833)');
        self::assertSame($before, $this->key());

        $this->sync(RekeyedBookGoesWithItsShelf::class, allowDestructive: true);
        self::assertSame(['rekeyed_shelf', 'CASCADE'], array_slice($this->key(), 1));
        self::assertSame(['1:7'], $this->books());
        self::assertSame([], $this->sync(RekeyedBookGoesWithItsShelf::class, allowDestructive: true));
    }

    /** A new key on a column that keeps its old type for now was tried all the same: MySQL refused it, and what is planned after it was not done. */
    #[Test]
    public function a_new_key_on_a_column_whose_change_waits_waits_with_it(): void
    {
        $this->sync(RekeyedBookOfASmallShelf::class, shelf: RekeyedSmallShelf::class, note: RekeyedNote::class);
        $this->put('rekeyed_shelf');
        $this->orm->getAdapter()->execute('INSERT INTO rekeyed_book (id, shelf_id) VALUES (1, 7)');

        self::assertSame(["Add column 'shelf_id' to 'rekeyed_note'"], $this->sync(RekeyedBookGoesWithItsShelf::class, note: RekeyedNoteOnAShelf::class));

        $all = $this->sync(RekeyedBookGoesWithItsShelf::class, allowDestructive: true, note: RekeyedNoteOnAShelf::class);
        self::assertContains("Add FK constraint 'fk_rekeyed_note_shelf_id' on 'rekeyed_note'.shelf_id → 'rekeyed_shelf'.id", $all);
        self::assertSame([], $this->sync(RekeyedBookGoesWithItsShelf::class, allowDestructive: true, note: RekeyedNoteOnAShelf::class));
    }

    /** The column it points at grows, and nothing stands in the way: both are done without the flag. */
    #[Test]
    public function a_new_key_on_a_column_whose_change_is_done_is_made(): void
    {
        $this->sync(RekeyedBookOfARoom::class, shelf: RekeyedSmallShelf::class, note: RekeyedNote::class);

        self::assertSame(
            ["Add column 'shelf_id' to 'rekeyed_note'", "Alter column 'id' in 'rekeyed_shelf': type: int → bigint", "Add FK constraint 'fk_rekeyed_note_shelf_id' on 'rekeyed_note'.shelf_id → 'rekeyed_shelf'.id"],
            $this->sync(RekeyedBookOfARoom::class, note: RekeyedNoteOnAShelf::class),
        );
    }

    /**
     * @param class-string $book
     * @param class-string $shelf
     * @param class-string|null $note
     * @return list<string> what was done
     */
    private function sync(string $book, bool $allowDestructive = false, string $shelf = RekeyedShelf::class, ?string $note = null): array
    {
        $discovery = $this->createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn([$shelf, RekeyedRoom::class, $book, ...($note === null ? [] : [$note])]);
        // The code knows these tables: any other of a shared database would read as one to mark for a drop.
        $others = array_diff($this->column('SELECT TABLE_NAME AS v FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'), self::TABLES);
        $comparator = new SchemaComparator($this->orm->getAdapter(), $this->column('SELECT DATABASE() AS v')[0] ?? '', $others);
        $engine = $this->orm->getSyncEngine();
        $plan = $engine->buildPlan($comparator->compare((new SchemaCollector($discovery, 'mysql'))->collect()));

        return array_values(array_map(static fn (DdlOperation $done): string => $done->description, $engine->execute($plan, $allowDestructive)));
    }

    /** @return array{string, string, string} the only key of the books: its name, its table, its ON DELETE */
    private function key(): array
    {
        $keys = $this->column("SELECT CONCAT_WS(' ', CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE) AS v FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'rekeyed_book'");
        self::assertCount(1, $keys);
        $parts = explode(' ', $keys[0], 3);
        self::assertCount(3, $parts);

        return [$parts[0], $parts[1] ?? '', $parts[2] ?? ''];
    }

    private function put(string ...$tables): void
    {
        foreach ($tables as $table) {
            $this->orm->getAdapter()->execute("INSERT INTO {$table} (id) VALUES (7)");
        }
    }

    /** @return list<string> */
    private function books(): array
    {
        return $this->column("SELECT CONCAT(id, ':', shelf_id) AS v FROM rekeyed_book");
    }

    private function dropAll(): void
    {
        foreach (self::TABLES as $table) {
            $this->orm->getAdapter()->execute("DROP TABLE IF EXISTS {$table}");
        }
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        return array_map(static fn (array $row): string => is_string($row['v']) ? $row['v'] : '', array_values($this->orm->getAdapter()->query($sql)->fetchAll()));
    }
}
