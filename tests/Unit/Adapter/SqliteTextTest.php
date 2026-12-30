<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Adapter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\MysqlDialect;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Adapter\SqliteDialect;
use Semitexa\Orm\Adapter\UnicodeCi;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelHydrator;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelRelationLoader;
use Semitexa\Orm\Exception\ConstraintViolationException;
use Semitexa\Orm\Metadata\ColumnRef;
use Semitexa\Orm\Query\Direction;
use Semitexa\Orm\Query\ResourceModelQuery;
use Semitexa\Orm\Tests\Fixture\Collection\CollectionPingResourceModel;

/** LIKE and the order of text on a connection to SQLite, at the edges (tk-orm-sqlite-cyrillic). */
final class SqliteTextTest extends TestCase
{
    private SqliteAdapter $db;

    protected function setUp(): void
    {
        $this->db = new SqliteAdapter('sqlite::memory:');
    }

    /** @param array<string, mixed> $params */
    private function value(string $expression, array $params = []): mixed
    {
        return $this->db->execute("SELECT {$expression} AS v", $params)->rows[0]['v'] ?? null;
    }

    /** @return array<string, array{string, string, 2?: int|null, 3?: string}> what SQLite's own LIKE says of texts whose letters it knows */
    public static function likes(): array
    {
        return [
            'a NULL text' => ['NULL', "'а'", null],
            'a NULL pattern' => ["'а'", 'NULL', null],
            'a number' => ['150', "'%5%'", 1],
            'a real number' => ['1.0', "'1.0'", 1],
            'a real number with a fraction' => ['2.5', "'2._'", 1],
            'an empty text and an empty pattern' => ["''", "''", 1],
            'an empty text and any' => ["''", "'%'", 1],
            'an empty text and a character' => ["''", "'_'", 0],
            'a pattern with no wildcard is the whole text' => ["'музей'", "'узе'", 0],
            'a line end is a character' => ["'а' || char(10) || 'б'", "'а_б'", 1],
            'and % goes over it' => ["'а' || char(10) || 'б'", "'а%б'", 1],
            'and is not dropped at the end' => ["'а' || char(10)", "'а'", 0],
            'the end of the pattern is not in what was matched before' => ["'аба'", "'%аб%ба'", 0],
            'and is found behind it' => ["'абба'", "'%аб%ба'", 1],
            'nor is the beginning' => ["'аб'", "'аб%б'", 0],
            'pieces stand in their order' => ["'музей їжаків'", "'%їжак%музей%'", 0],
            'a longer end than the text' => ["'б'", "'%аб'", 0],
            'with no escape a backslash is a backslash' => ["'50%'", "'50\\%'", 0],
            'an escaped wildcard' => ["'50%'", "'50!%'", 1, '!'],
            'is that character alone' => ["'500'", "'50!%'", 0, '!'],
            'an escaped escape' => ["'а!'", "'а!!'", 1, '!'],
        ];
    }

    #[Test]
    #[DataProvider('likes')]
    public function it_answers_as_the_like_of_sqlite(string $text, string $pattern, ?int $expected, string $escape = ''): void
    {
        $clause = $escape === '' ? '' : " ESCAPE '{$escape}'";

        self::assertSame($expected, $this->value("{$text} LIKE {$pattern}{$clause}"), 'the built-in one');
        self::assertSame($expected, $this->value((new SqliteDialect())->textLike($text, $pattern, $escape)));
        self::assertSame($expected === null ? null : 1 - $expected, $this->value((new SqliteDialect())->textLike($text, $pattern, $escape, negated: true)));
    }

    /** @return iterable<string, array{string}> */
    public static function noEscapes(): iterable
    {
        yield from ['two characters' => ['!!'], 'a quote' => ["'"], 'a letter of two bytes' => ['ї'], 'a line end' => ["\n"]];
    }

    #[Test]
    #[DataProvider('noEscapes')]
    public function an_escape_that_is_no_single_character_goes_into_no_sql(string $escape): void
    {
        foreach ([new MysqlDialect(), new SqliteDialect()] as $dialect) {
            try {
                $dialect->textLike('`name`', ':name', $escape);
                self::fail($dialect->name());
            } catch (\InvalidArgumentException $refused) {
                self::assertStringContainsString('escape character', $refused->getMessage());
            }
        }
    }

    /** A regular expression over the whole pattern gave up at a text of a million letters, and the query with it. */
    #[Test]
    public function a_text_of_any_length_is_searched(): void
    {
        $text = str_repeat('аб', 1_000_000);
        self::assertTrue(UnicodeCi::like('%а%б%б%а%Г', $text . 'ґ'));
        self::assertTrue(UnicodeCi::like('%Б%', $text));
        self::assertTrue(UnicodeCi::like('аб%АБ', $text));
        self::assertFalse(UnicodeCi::like('%а%а%а%а%а%а%а%ї%', $text));
        self::assertFalse(UnicodeCi::like('%_ї', $text));
    }

    #[Test]
    public function a_pattern_that_is_too_long_is_refused_only_where_it_could_match(): void
    {
        $term = str_repeat('Музей їжаків ', 700);
        self::assertTrue(UnicodeCi::like('%' . mb_strtoupper($term) . '%', 'а' . $term . 'я'));
        self::assertFalse(UnicodeCi::like('%' . str_repeat($term, 9) . '%', 'короткий опис'), 'a long text pasted into a search finds nothing');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('10000 characters at most on SQLite, this one has 18200');
        UnicodeCi::like('%' . $term . $term . '%', $term . $term);
    }

    #[Test]
    public function a_pattern_of_too_many_different_letters_is_refused_in_words(): void
    {
        UnicodeCi::load();
        /** @var array<string, string> $weights */
        $weights = (new \ReflectionProperty(UnicodeCi::class, 'weights'))->getValue();
        $letters = implode('', array_diff(array_map(strval(...), array_flip($weights)), ['%', '_']));
        self::assertTrue(UnicodeCi::like(mb_substr($letters, 0, 1000) . '%', $letters));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('too many different letters for SQLite: ' . mb_strlen($letters));
        UnicodeCi::like($letters . $letters . '%', $letters . $letters);
    }

    /** SQLite keeps whatever bytes it is given. */
    #[Test]
    public function bytes_that_are_no_text_are_compared_and_sorted_all_the_same(): void
    {
        self::assertSame(1, $this->value("semitexa_text_like(CAST(x'D0BCFFD183' AS TEXT), 'М%У')"));
        self::assertSame(0, $this->value("semitexa_text_like(CAST(x'D0BCFFD183' AS TEXT), 'М?У')"), 'a broken byte is no question mark');
        self::assertIsString($this->value("semitexa_text_order(CAST(x'D0BCFFD183' AS TEXT))"));
        self::assertSame(ord('?'), mb_substitute_character(), 'and the setting of the process is what it was');
    }

    /** A CHECK, a view and a partial index made by SQLite's own LIKE are read by it for good: by another one the index is corrupt. */
    #[Test]
    public function the_like_of_sqlite_stays_what_a_schema_was_made_with(): void
    {
        $this->db->execute("CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT CHECK (name LIKE 'м%' OR name LIKE 'M%'))");
        $this->db->execute("CREATE INDEX partial ON t (name) WHERE name LIKE 'м%'");
        $this->db->execute("INSERT INTO t (name) VALUES ('музей'), ('мир'), ('museum')");
        try {
            $this->db->execute("INSERT INTO t (name) VALUES ('Музей')");
            self::fail('to the CHECK it is another letter');
        } catch (ConstraintViolationException $refused) {
            self::assertStringContainsString('CHECK constraint failed', $refused->getMessage());
        }
        self::assertSame(['мир', 'музей'], array_column($this->db->execute("SELECT name FROM t WHERE name LIKE 'м%' ORDER BY name")->rows, 'name'));
        self::assertSame('ok', $this->db->execute('PRAGMA integrity_check')->rows[0]['integrity_check'] ?? null);
    }

    /** Read in the middle of a statement, the file lets another coroutine run on the connection. */
    #[Test]
    public function the_letters_are_read_before_the_first_query(): void
    {
        $weights = new \ReflectionProperty(UnicodeCi::class, 'weights');
        $kept = $weights->getValue();
        $weights->setValue(null, []);
        try {
            (new SqliteAdapter('sqlite::memory:'))->getPdo();
            self::assertNotSame([], $weights->getValue());
        } finally {
            $weights->setValue(null, $kept);
        }
    }

    #[Test]
    public function what_a_text_is_sorted_by_is_text_and_a_number_or_a_null_is_left_alone(): void
    {
        self::assertTrue(mb_check_encoding(UnicodeCi::key("Музей 漢 한 🎉 \u{FFFF}"), 'UTF-8'));
        self::assertSame('text', $this->value("typeof(semitexa_text_order('漢'))"));
        self::assertSame(7, $this->value('semitexa_text_order(7)'));
        self::assertNull($this->value('semitexa_text_order(NULL)'));
        self::assertSame(UnicodeCi::key('музей'), UnicodeCi::key('МУЗЕЙ  '), 'neither the case nor a space at the end counts');
        self::assertLessThan(0, strcmp(UnicodeCi::key("а\t"), UnicodeCi::key('а')), 'a tab is lower than the spaces a text goes on in');
    }

    /** A long text is sorted by its beginning, and no character is cut in two there: what is left of one would sort as another. */
    #[Test]
    public function the_beginning_a_long_text_is_sorted_by_ends_with_a_whole_character(): void
    {
        foreach (['я' => 2, '漢' => 3, '🎉' => 4] as $character => $bytes) {
            for ($before = 0; $before < $bytes; $before++) {
                $start = str_repeat('x', $before);
                self::assertSame(
                    UnicodeCi::key($start . str_repeat($character, intdiv(4096 - $before, $bytes))),
                    UnicodeCi::key($start . str_repeat($character, 4096)),
                    "{$before} letters, then {$character}",
                );
            }
        }
        self::assertTrue(mb_check_encoding(UnicodeCi::key(str_repeat("\x80", 5000)), 'UTF-8'), 'and one that is no text at all is cut somewhere');
    }

    /** A worker keeps what it made of the last patterns, not of every search a visitor ever typed. */
    #[Test]
    public function patterns_do_not_pile_up_in_a_worker(): void
    {
        for ($i = 0; $i < 300; $i++) {
            UnicodeCi::like("%пошук {$i}%", 'пошук');
        }
        $kept = (new \ReflectionClass(UnicodeCi::class))->getStaticPropertyValue('searches');
        self::assertIsArray($kept);
        self::assertGreaterThan(0, count($kept));
        self::assertLessThanOrEqual(64, count($kept));
        self::assertTrue(UnicodeCi::like("\0аб", "\0аб"));
        self::assertTrue(UnicodeCi::like('аб', 'аб', "\0"), 'and one with an escape is not taken for another without');
    }

    #[Test]
    public function only_a_text_column_that_is_no_key_is_sorted_by_the_function(): void
    {
        $hydrator = new ResourceModelHydrator();
        $query = fn (string $property): string => (new ResourceModelQuery(CollectionPingResourceModel::class, $this->db, $hydrator, new ResourceModelRelationLoader($this->db, $hydrator)))
            ->orderBy(ColumnRef::for(CollectionPingResourceModel::class, $property), Direction::Asc)
            ->toSql();

        self::assertStringEndsWith('ORDER BY semitexa_text_order(`label`) ASC', $query('label'));
        self::assertStringEndsWith('ORDER BY `created_at` ASC', $query('created_at'), 'a date is in its order as it is, and in its index');
        self::assertStringEndsWith('ORDER BY `id` ASC', $query('id'));
    }

    #[Test]
    public function a_transaction_has_the_functions_on_its_own_connection(): void
    {
        $file = sys_get_temp_dir() . '/semitexa-text-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $statement = (new SqliteAdapter('sqlite:' . $file))->transactionPdo()->query("SELECT semitexa_text_like('Їжак', 'їжак')");
            self::assertSame(1, $statement === false ? null : $statement->fetchColumn());
        } finally {
            array_map(static fn (string $suffix): bool => @unlink($file . $suffix), ['', '-wal', '-shm']);
        }
    }

    #[Test]
    public function raw_sql_asks_the_dialect_what_to_sort_and_search_by(): void
    {
        self::assertSame("`name` LIKE :q ESCAPE '!'", (new MysqlDialect())->textLike('`name`', ':q', '!'));
        self::assertSame('`name` NOT LIKE :q', (new MysqlDialect())->textLike('`name`', ':q', negated: true));
        self::assertSame(1, $this->value((new SqliteDialect())->textLike(':name', ':q', '\\'), ['name' => '100% МУЗЕЙ', 'q' => '100\\%%музей']));
        self::assertSame('`name`', (new MysqlDialect())->textOrder('`name`'));
        $order = (new SqliteDialect())->textOrder('"v"');
        self::assertSame(
            ['Єнот', 'Іва', 'Їжак', 'Щука'],
            array_column($this->db->execute("SELECT column1 AS v FROM (VALUES ('Щука'), ('Їжак'), ('Іва'), ('Єнот')) ORDER BY {$order}")->rows, 'v'),
        );
    }
}
