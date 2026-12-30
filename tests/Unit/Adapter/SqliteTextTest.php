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
use Swoole\Coroutine;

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
            'a real number with an exponent' => ['1e-7', "'1.0e-07'", 1],
            'and with more digits than PHP writes' => ['123456789.123456', "'%.123456'", 1],
            'a number for a pattern' => ["'1.0e-07'", '1e-7', 1],
            'a real number, with an escape' => ['1e-7', "'1.0e-07'", 1, '!'],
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

    /** A regular expression has room for so many classes, and a class may name forty letters, or every accent there is. */
    #[Test]
    public function a_pattern_has_whatever_letters_it_likes(): void
    {
        foreach (['a', 'я', "\u{301}", '漢'] as $letter) {
            foreach ([50, 90, 100, 500, 1500, 10_000] as $length) {
                $written = str_repeat($letter, $length - 1);
                self::assertTrue(UnicodeCi::like("%{$written}Ї%", "а{$written}їя"), "{$length} of {$letter}");
                self::assertFalse(UnicodeCi::like("%{$written}Ї%", "а{$written}ія"), "{$length} of {$letter}");
            }
        }

        UnicodeCi::load();
        /** @var array<string, string> $weights */
        $weights = (new \ReflectionProperty(UnicodeCi::class, 'weights'))->getValue();
        $others = array_count_values($weights);
        arsort($others);
        $letters = array_diff(array_map(strval(...), array_replace($others, array_flip($weights))), ['%', '_']);
        self::assertGreaterThan(2000, count($letters));
        foreach ([499, count($letters)] as $count) {
            $written = implode('', array_slice($letters, 0, $count));
            self::assertTrue(UnicodeCi::like($written . '%', $written . '!'), "{$count} letters");
            self::assertFalse(UnicodeCi::like($written . '%', mb_substr($written, 0, -1) . '!!'), "{$count} letters, and the last is another");
        }
    }

    /** By classes or by letters, a pattern finds the same. */
    #[Test]
    public function a_long_pattern_finds_what_a_short_one_does(): void
    {
        foreach ([10, 2000] as $length) {
            $long = str_repeat('Є', $length);
            $as = str_repeat('є', $length);
            foreach ([
                'the same letters' => ['Ґ7é[', 'г7E['],
                'any character' => ['_', '漢'],
                'an accent on its own for another' => ["\u{301}", "\u{302}"],
                'the wildcards as they are' => ['!%!_!!', '%_!'],
                'characters with a weight that is computed' => ['漢한', '漢한'],
            ] as $what => [$pattern, $text]) {
                self::assertTrue(UnicodeCi::like("%{$long}{$pattern}%", "а{$as}{$text}я", '!'), "{$what}, {$length}");
                self::assertTrue(UnicodeCi::like("{$pattern}{$long}", "{$text}{$as}", '!'), "{$what} at the beginning, {$length}");
            }
            foreach (['another letter' => ['Ї', 'і'], 'no accent' => ["\u{301}", 'а'], 'another computed weight' => ['漢', '한'], 'a wildcard that is escaped' => ['!_', 'а']] as $what => [$pattern, $text]) {
                self::assertFalse(UnicodeCi::like("%{$long}{$pattern}%", "а{$as}{$text}я", '!'), "{$what}, {$length}");
            }
        }
    }

    /** Read piece by piece, a long text has no character cut in two: what is left of one would be another. */
    #[Test]
    public function a_character_where_two_pieces_of_a_text_meet_is_whole(): void
    {
        $accents = str_repeat("\u{301}", 1022);
        foreach (['я', '漢', '🎉'] as $character) {
            for ($before = 0; $before < 4; $before++) {
                $text = str_repeat('x', $before) . $character . 'я';
                self::assertGreaterThan(0, strcmp(UnicodeCi::key($text), UnicodeCi::key('')));
                self::assertSame(UnicodeCi::key($text), UnicodeCi::key($accents . $text), "{$before} letters, then {$character}");
                for ($broken = 1; $broken < 6; $broken++) {
                    self::assertSame(
                        UnicodeCi::key(str_repeat('x', $before) . $character . str_repeat("\u{FFFD}", $broken) . 'я'),
                        UnicodeCi::key($accents . str_repeat('x', $before) . $character . str_repeat("\x80", $broken) . 'я'),
                        "{$before} letters, then {$character} and {$broken} bytes that belong to nothing",
                    );
                }
                self::assertTrue(UnicodeCi::like('%' . $text . str_repeat('Ю', 1000), $accents . $text . str_repeat('ю', 1000)), "{$before} letters, then {$character}");
            }
        }
    }

    /**
     * PCRE does not compile an expression of so many classes: this took 5.7 seconds, where SQLite's own LIKE takes
     * 0.3 and one by letters 0.02.
     */
    #[Test]
    public function a_long_term_that_almost_matches_everywhere_does_not_hold_the_worker(): void
    {
        $text = str_repeat(str_repeat('a', 8999) . 'b', 5);
        $started = hrtime(true);
        self::assertFalse(UnicodeCi::like('%' . str_repeat('a', 9000) . 'b%', $text));
        self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
    }

    /** SQLite keeps whatever bytes it is given. */
    #[Test]
    public function bytes_that_are_no_text_are_compared_and_sorted_all_the_same(): void
    {
        self::assertSame(1, $this->value("semitexa_text_like(CAST(x'D0BCFFD183' AS TEXT), 'М%У')"));
        self::assertSame(0, $this->value("semitexa_text_like(CAST(x'D0BCFFD183' AS TEXT), 'М?У')"), 'a broken byte is no question mark');
        self::assertSame(UnicodeCi::key("м\u{FFFD}у"), $this->value("semitexa_text_order(CAST(x'D0BCFFD183' AS TEXT))"));
        self::assertNotSame(UnicodeCi::key('му'), UnicodeCi::key("м\xFFу"));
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

    /** As many weights for every text, whatever its letters take in bytes and whatever stands between them. */
    #[Test]
    public function a_long_text_is_sorted_by_its_first_1024_weights(): void
    {
        foreach (['e', 'é', 'я', "e\u{301}"] as $letter) {
            $text = str_repeat($letter, 1023);
            self::assertLessThan(0, strcmp(UnicodeCi::key($text . 'а'), UnicodeCi::key($text . 'б')), $letter);
            $full = UnicodeCi::key($text . $letter);
            self::assertSame(1025, mb_strlen($full, 'UTF-8'), "{$letter}: 1024 weights, and the space a text goes on in");
            self::assertSame([$full, $full], [UnicodeCi::key($text . $letter . 'а'), UnicodeCi::key($text . $letter . 'б')], $letter);
        }
        $full = UnicodeCi::key(str_repeat('e', 1024));
        self::assertSame([$full, $full], [UnicodeCi::key(str_repeat('e', 5000)), UnicodeCi::key(str_repeat('É', 5000))]);
        self::assertLessThan(0, strcmp(UnicodeCi::key(str_repeat("\u{301}", 5000) . 'а'), UnicodeCi::key(str_repeat("\u{301}", 5000) . 'б')));
        $full = UnicodeCi::key(str_repeat("\u{FFFD}", 1024));
        self::assertSame(1025, mb_strlen($full, 'UTF-8'));
        self::assertSame($full, UnicodeCi::key(str_repeat("\x80", 5000)), 'and one that is no text at all');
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
        $seen = null;
        try {
            Coroutine\run(static function () use ($file, &$seen): void {
                $adapter = new SqliteAdapter('sqlite:' . $file);
                $adapter->writeTurn()->take();
                try {
                    $own = $adapter->transactionPdo();
                    $statement = $own->query("SELECT semitexa_text_like('Їжак', 'їжак')");
                    $seen = [$own === $adapter->getPdo(), $statement === false ? null : $statement->fetchColumn()];
                } catch (\Throwable $failure) {
                    $seen = $failure->getMessage();
                } finally {
                    $adapter->writeTurn()->give();
                }
            });
        } finally {
            array_map(static fn (string $suffix): bool => @unlink($file . $suffix), ['', '-wal', '-shm']);
        }
        self::assertSame([false, 1], $seen, 'a connection of its own, and the function is there');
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
