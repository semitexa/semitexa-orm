<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\BelongsTo;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\OrmManager;

#[FromTable(name: 'key_authors')]
final readonly class KeyAuthor
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
    ) {}
}

#[FromTable(name: 'key_notes')]
final readonly class KeyNote
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
    ) {}
}

/** One release later: a note has an author, and the notes that are there have none. */
#[FromTable(name: 'key_notes')]
final readonly class KeyNoteOfAnAuthor
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'author_id', type: MySqlType::Bigint, nullable: true)]
        public ?int $author_id = null,
        #[BelongsTo(target: KeyAuthor::class, foreignKey: 'author_id')]
        public ?KeyAuthor $author = null,
    ) {}
}

/** The column without the relation. */
#[FromTable(name: 'key_notes')]
final readonly class KeyNoteWithANumber
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'author_id', type: MySqlType::Bigint, nullable: true)]
        public ?int $author_id = null,
    ) {}
}

#[FromTable(name: 'key_notes')]
final readonly class KeyNoteThatNeedsAnAuthor
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'author_id', type: MySqlType::Bigint)]
        public int $author_id,
        #[BelongsTo(target: KeyAuthor::class, foreignKey: 'author_id')]
        public ?KeyAuthor $author = null,
    ) {}
}

#[FromTable(name: 'key_notes')]
final readonly class KeyNoteOfTheFirstAuthor
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'author_id', type: MySqlType::Bigint, nullable: true, default: 1)]
        public ?int $author_id = 1,
        #[BelongsTo(target: KeyAuthor::class, foreignKey: 'author_id')]
        public ?KeyAuthor $author = null,
    ) {}
}

/** The relation on the column that was there, beside a new column. */
#[FromTable(name: 'key_notes')]
final readonly class KeyNoteOfAnAuthorWithATitle
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'author_id', type: MySqlType::Bigint, nullable: true)]
        public ?int $author_id = null,
        #[Column(name: 'title', type: MySqlType::Varchar, length: 32, nullable: true)]
        public ?string $title = null,
        #[BelongsTo(target: KeyAuthor::class, foreignKey: 'author_id')]
        public ?KeyAuthor $author = null,
    ) {}
}

#[FromTable(name: 'key_drafts')]
final readonly class KeyDraft
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
    ) {}
}

/** A new column of the same name in another table, without a relation. */
#[FromTable(name: 'key_drafts')]
final readonly class KeyDraftWithANumber
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')]
        #[Column(type: MySqlType::Bigint)]
        public ?int $id,
        #[Column(name: 'author_id', type: MySqlType::Bigint, nullable: true)]
        public ?int $author_id = null,
    ) {}
}

/**
 * A class gets a relation, and with it a column. SQLite gives a foreign key to no column that is there, so the plan had it
 * apart as a change SQLite cannot make, and the whole sync was refused. A column it adds can bring its key along.
 */
final class SqliteNewColumnWithAKeyTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/semitexa-key-' . bin2hex(random_bytes(6)) . '.sqlite';
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->file . '*') ?: []);
    }

    #[Test]
    public function a_new_column_brings_its_foreign_key(): void
    {
        $this->sync([KeyNote::class]);
        $database = $this->database();
        $database->exec('INSERT INTO key_notes (id) VALUES (1)');

        // Its author is new as well: the table is made first.
        self::assertSame([
            "Create table 'key_authors'",
            "Add column 'author_id' to 'key_notes' with its foreign key to 'key_authors'",
        ], $this->sync([KeyNoteOfAnAuthor::class, KeyAuthor::class]));
        self::assertSame([], $this->sync([KeyNoteOfAnAuthor::class, KeyAuthor::class]), 'nothing is left to do');

        $database = $this->database();
        $database->exec('INSERT INTO key_authors (id) VALUES (7)');
        $database->exec('INSERT INTO key_notes (id, author_id) VALUES (2, 7)');
        $database->exec('DELETE FROM key_authors');
        $notes = $database->query('SELECT id, author_id FROM key_notes ORDER BY id');
        self::assertInstanceOf(\PDOStatement::class, $notes);
        self::assertSame([[1, null], [2, null]], $notes->fetchAll(\PDO::FETCH_NUM), 'the note stays when its author goes');

        $this->expectExceptionMessage('FOREIGN KEY constraint failed');
        $database->exec('INSERT INTO key_notes (id, author_id) VALUES (3, 8)');
    }

    #[Test]
    public function a_new_table_has_its_foreign_key(): void
    {
        $this->sync([KeyNoteOfAnAuthor::class, KeyAuthor::class]);

        $this->expectExceptionMessage('FOREIGN KEY constraint failed');
        $this->database()->exec('INSERT INTO key_notes (author_id) VALUES (8)');
    }

    /**
     * SQLite has no way to do these in place.
     *
     * @param list<class-string> $before
     * @param list<class-string> $after
     */
    #[Test]
    #[TestWith([[KeyNoteWithANumber::class], [KeyNoteOfAnAuthor::class]])]
    #[TestWith([[KeyNoteWithANumber::class], [KeyNoteOfAnAuthorWithATitle::class]])]
    #[TestWith([[KeyNoteWithANumber::class, KeyDraft::class], [KeyNoteOfAnAuthor::class, KeyDraftWithANumber::class]])]
    #[TestWith([[KeyNote::class], [KeyNoteThatNeedsAnAuthor::class]])]
    #[TestWith([[KeyNote::class], [KeyNoteOfTheFirstAuthor::class]])]
    public function another_new_foreign_key_is_refused_by_its_name(array $before, array $after): void
    {
        $this->sync([...$before, KeyAuthor::class]);

        $this->expectExceptionMessage("requires table recreation for unsupported operation: Add FK constraint 'fk_key_notes_author_id'");
        $this->sync([...$after, KeyAuthor::class]);
    }

    /**
     * @param list<class-string> $code the models of the version that runs
     * @return list<string> what was done
     */
    private function sync(array $code): array
    {
        $discovery = $this->createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn($code);
        $orm = new OrmManager($discovery, new ConnectionConfig(driver: 'sqlite', sqlitePath: $this->file));
        $engine = $orm->getSyncEngine();

        return array_values(array_map(
            static fn (DdlOperation $operation): string => $operation->description,
            $engine->execute($engine->buildPlan($orm->getSchemaComparator()->compare($orm->getSchemaCollector()->collect()))),
        ));
    }

    private function database(): \PDO
    {
        $database = new \PDO('sqlite:' . $this->file, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $database->exec('PRAGMA foreign_keys = ON');

        return $database;
    }
}
