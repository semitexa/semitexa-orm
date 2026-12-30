<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Query;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Resource\CollectionCriteria;
use Semitexa\Core\Resource\CollectionPaginationPolicy;
use Semitexa\Core\Resource\Filter\CollectionFilterRequest;
use Semitexa\Core\Resource\Pagination\CollectionPageRequest;
use Semitexa\Core\Resource\Sort\CollectionSortRequest;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelHydrator;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelRelationLoader;
use Semitexa\Orm\Metadata\ColumnRef;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\CollectionQueryCompiler;
use Semitexa\Orm\Query\DeleteQuery;
use Semitexa\Orm\Query\Direction;
use Semitexa\Orm\Query\LikePattern;
use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\Query\ResourceModelQuery;
use Semitexa\Orm\Query\UpdateQuery;
use Semitexa\Orm\Tests\Fixture\Query\PlaceResourceModel;
use Semitexa\Orm\Tests\Support\RequiresDatabase;

/**
 * Search and order through the ORM: the same rows, asked the same way, on SQLite and on MySQL with
 * the collation orm:sync gives its tables. On SQLite a search for `музей` missed `Музей`, and `Є`,
 * `І`, `Ї`, `Ґ` stood outside the alphabet (tk-orm-sqlite-cyrillic).
 */
final class TextIsReadAlikeOnBothDatabasesTest extends TestCase
{
    use RequiresDatabase;

    private const NAMES = [
        'Музей', 'музей', 'МУЗЕЙ', 'Єнот', 'єнот', 'Іній', 'Їжак', 'їжак', 'Ґанок', 'ґанок', 'Гай', 'Яблуко',
        'Абрикос', 'Ель', 'Жук', 'Щука', 'Йод', 'Іва', 'Дім', "М'ята", 'Apple', 'apple', 'Éclair', 'eclair', '10', '2',
    ];

    private ?OrmManager $mysql = null;
    private DatabaseAdapterInterface $db;
    private string $file = '';

    /** @return array<string, array{string}> */
    public static function databases(): array
    {
        return ['SQLite' => ['sqlite'], 'MySQL' => ['mysql']];
    }

    protected function tearDown(): void
    {
        try {
            $this->mysql?->getAdapter()->execute('DROP TABLE IF EXISTS text_places');
        } finally {
            $this->mysql?->shutdown();
            $this->mysql = null;
            foreach ($this->file === '' ? [] : ['', '-wal', '-shm'] as $suffix) {
                @unlink($this->file . $suffix);
            }
        }
    }

    /** @param list<string> $names */
    private function given(string $driver, array $names = self::NAMES): void
    {
        if ($driver === 'mysql') {
            $this->mysql = self::mysqlOrm('the other half of the comparison');
            $this->db = $this->mysql->getAdapter();
            $this->db->execute('DROP TABLE IF EXISTS text_places');
            $this->db->execute('CREATE TABLE text_places (id VARCHAR(36) PRIMARY KEY, name VARCHAR(100) NOT NULL, about TEXT NULL, code VARCHAR(100) NOT NULL,'
                . ' UNIQUE KEY uniq_code (code), KEY idx_name (name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        } else {
            $this->file = sys_get_temp_dir() . '/semitexa-text-' . bin2hex(random_bytes(6)) . '.sqlite';
            $this->db = new SqliteAdapter('sqlite:' . $this->file);
            $this->db->execute('CREATE TABLE text_places (id TEXT PRIMARY KEY, name TEXT NOT NULL, about TEXT NULL, code TEXT NOT NULL)');
            $this->db->execute('CREATE UNIQUE INDEX uniq_code ON text_places (code)');
            $this->db->execute('CREATE INDEX idx_name ON text_places (name)');
        }
        foreach ($names as $i => $name) {
            $this->db->execute('INSERT INTO text_places (id, name, about, code) VALUES (:id, :name, :about, :code)', [
                'id' => sprintf('p%03d', $i), 'name' => $name, 'about' => $i % 2 === 0 ? 'Опис: ' . $name : null, 'code' => 'c' . $i,
            ]);
        }
    }

    private function query(): ResourceModelQuery
    {
        $hydrator = new ResourceModelHydrator();

        return new ResourceModelQuery(PlaceResourceModel::class, $this->db, $hydrator, new ResourceModelRelationLoader($this->db, $hydrator));
    }

    private static function column(string $property): ColumnRef
    {
        return ColumnRef::for(PlaceResourceModel::class, $property);
    }

    /** @return list<string> in the order they were written */
    private function namesOf(ResourceModelQuery $query): array
    {
        return self::names($query->orderBy(self::column('id'), Direction::Asc)->fetchAll());
    }

    /**
     * @param iterable<object> $rows
     * @return list<string>
     */
    private static function names(iterable $rows): array
    {
        $names = [];
        foreach ($rows as $row) {
            self::assertInstanceOf(PlaceResourceModel::class, $row);
            $names[] = $row->name;
        }

        return $names;
    }

    #[Test]
    #[DataProvider('databases')]
    public function a_search_finds_a_word_whatever_the_case_of_its_letters(string $driver): void
    {
        $this->given($driver);
        $contains = fn (string $term): array => $this->namesOf($this->query()->whereLike(self::column('name'), LikePattern::contains($term)));

        self::assertSame(['Музей', 'музей', 'МУЗЕЙ'], $contains('музей'));
        self::assertSame(['Музей', 'музей', 'МУЗЕЙ'], $contains('УЗЕ'));
        self::assertSame(['Єнот', 'єнот'], $contains('Єнот'));
        self::assertSame(['Їжак', 'їжак'], $contains('ЇЖ'));
        self::assertSame(['Ґанок', 'ґанок', 'Гай'], $contains('га'), 'ґ is г to the collation');
        self::assertSame(['Абрикос'], $contains('и'), 'и is neither і nor й');
        self::assertSame(['Іній', 'Іва', 'Дім'], $contains('і'), 'and і is not ї');
        self::assertSame(["М'ята"], $contains("м'я"));
        self::assertSame(['Éclair', 'eclair'], $contains('ECLAIR'));
        self::assertSame([], $contains('музеї'));
    }

    #[Test]
    #[DataProvider('databases')]
    public function the_other_forms_of_a_search_read_letters_the_same_way(string $driver): void
    {
        $this->given($driver);
        $name = self::column('name');

        self::assertSame(['Музей', 'музей', 'МУЗЕЙ'], $this->namesOf($this->query()->whereLike($name, LikePattern::startsWith('муз'))));
        self::assertSame(['Музей', 'музей', 'МУЗЕЙ'], $this->namesOf($this->query()->whereLike($name, LikePattern::endsWith('ЗЕЙ'))));
        self::assertSame(['Музей', 'музей', 'МУЗЕЙ'], $this->namesOf($this->query()->whereLike($name, 'му_ей')));
        self::assertSame(count(self::NAMES) - 3, count($this->query()->whereNotLike($name, LikePattern::contains('музей'))->fetchAll()));
        self::assertSame(['Музей', 'МУЗЕЙ'], $this->namesOf($this->query()->whereLike(self::column('about'), LikePattern::contains('опис: музей'))), 'a NULL is no match');
        self::assertSame(['Іва'], $this->namesOf($this->query()->whereAnyLike([$name, self::column('code')], LikePattern::contains('іва'))));
        $this->db->execute("INSERT INTO text_places (id, name, code) VALUES ('z1', '100% Музей', 'z1'), ('z2', '1000 музеїв', 'z2')");
        foreach (['' => '%МУЗЕЙ', '\\' => '100\\% муз%', '!' => '100!% МУЗ%'] as $escape => $pattern) {
            $like = DialectResolver::for($this->db)->textLike('name', '?', $escape);
            self::assertSame($escape === '' ? ['Музей', 'музей', 'МУЗЕЙ', '100% Музей'] : ['100% Музей'], self::names($this->query()->whereRaw($like, [$pattern])->orderBy(self::column('id'), Direction::Asc)->fetchAll()), "raw SQL that asks the dialect, '{$escape}'");
        }
    }

    /** What a search shows is what a delete by the same words removes. */
    #[Test]
    #[DataProvider('databases')]
    public function an_update_and_a_delete_find_what_a_search_finds(string $driver): void
    {
        $this->given($driver);

        self::assertSame(3, (new UpdateQuery('text_places', $this->db))->whereLike('name', '%музей%')->executeWhere(['about' => 'знайдено']));
        self::assertSame(['Музей', 'музей', 'МУЗЕЙ'], $this->namesOf($this->query()->whereLike(self::column('about'), 'ЗНАЙДЕНО')));
        self::assertSame(count(self::NAMES) - 3, (new DeleteQuery('text_places', $this->db))->where('name', 'not like', '%Музей%')->executeWhere());
        self::assertSame(3, $this->query()->count());
    }

    #[Test]
    #[DataProvider('databases')]
    public function rows_stand_in_the_order_of_the_alphabet(string $driver): void
    {
        $this->given($driver);
        $order = [
            '10', '2', 'Apple', 'apple', 'Éclair', 'eclair', 'Абрикос', 'Гай', 'Ґанок', 'ґанок', 'Дім', 'Ель', 'Єнот', 'єнот', 'Жук',
            'Іва', 'Іній', 'Їжак', 'їжак', 'Йод', "М'ята", 'Музей', 'музей', 'МУЗЕЙ', 'Щука', 'Яблуко',
        ];
        $by = fn (Direction $direction): array => self::names(
            $this->query()->orderBy(self::column('name'), $direction)->orderBy(self::column('id'), $direction)->fetchAll(),
        );

        self::assertSame($order, $by(Direction::Asc));
        self::assertSame(array_reverse($order), $by(Direction::Desc));
    }

    #[Test]
    #[DataProvider('databases')]
    public function a_null_stands_before_every_text(string $driver): void
    {
        $this->given($driver, ['Яблуко', 'Їжак', 'Абрикос']);

        self::assertSame(['Їжак', 'Абрикос', 'Яблуко'], self::names($this->query()->orderBy(self::column('about'), Direction::Asc)->fetchAll()));
    }

    #[Test]
    #[DataProvider('databases')]
    public function pages_of_a_sorted_list_lose_no_row_and_repeat_none(string $driver): void
    {
        $this->given($driver);
        $whole = self::names($this->query()->orderBy(self::column('name'), Direction::Asc)->orderBy(self::column('id'), Direction::Asc)->fetchAll());
        self::assertCount(26, $whole);

        $numbered = [];
        for ($page = 1; $page <= 7; $page++) {
            $numbered = [...$numbered, ...self::names($this->query()->orderBy(self::column('name'), Direction::Asc)->paginate($page, 4)->items)];
        }
        self::assertSame($whole, $numbered, 'pages by number');
        self::assertSame($whole, $this->byCursor('name'), 'pages by cursor');
        self::assertSame(
            self::names($this->query()->orderBy(self::column('name'), Direction::Desc)->orderBy(self::column('id'), Direction::Asc)->fetchAll()),
            $this->byCursor('-name'),
            'pages by cursor, from the end of the alphabet',
        );
    }

    /** @return list<string> every page of 4 in turn, each from the cursor of the one before */
    private function byCursor(string $sort): array
    {
        $policy = new CollectionPaginationPolicy(mode: CollectionPaginationPolicy::MODE_AUTO, defaultPerPage: 4, perPageOptions: [4], maxPerPage: 4, countThreshold: 1);
        $names = [];
        $cursor = null;
        for ($page = 0; $page < 20; $page++) {
            $window = (new CollectionQueryCompiler())->compile(
                new CollectionCriteria(
                    page: CollectionPageRequest::fromQueryParams(null, null, 4, 4),
                    sort: CollectionSortRequest::fromQueryParam($sort, ['name']),
                    filter: CollectionFilterRequest::fromQueryParam(null, []),
                    q: null,
                    searchFields: ['name'],
                    cursor: $cursor,
                    policy: $policy,
                    pageWasRequested: false,
                ),
                $this->query(),
                ['id' => 'id', 'name' => 'name'],
            );
            $names = [...$names, ...self::names($window->items)];
            $cursor = $window->cursorPage?->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $names;
    }

    #[Test]
    #[DataProvider('databases')]
    public function groups_and_distinct_values_stand_in_the_same_order(string $driver): void
    {
        $this->given($driver, ['Яблуко', 'Їжак', 'Єнот', 'Іва', 'Ґанок', 'Абрикос']);

        self::assertSame(['Абрикос', 'Ґанок', 'Єнот', 'Іва', 'Їжак', 'Яблуко'], $this->query()->aggregate()->distinctValues(self::column('name')));
        self::assertSame(['Абрикос', 'Ґанок', 'Єнот', 'Іва', 'Їжак', 'Яблуко'], array_keys($this->query()->countBy(self::column('name'))));
        self::assertSame(
            ['Абрикос', 'Ґанок', 'Єнот', 'Іва', 'Їжак', 'Яблуко'],
            array_keys($this->query()->whereNotNull(self::column('id'))->aggregate()->sumBy(self::column('name'), self::column('about'))),
        );
    }

    /** What SQLite does otherwise and is left as it was: it compares bytes, and an existing database may hold both. */
    #[Test]
    public function equality_a_unique_index_and_groups_still_tell_the_case_apart_on_sqlite(): void
    {
        $this->given('sqlite', ['Музей', 'музей', 'Код']);

        self::assertSame(['музей'], $this->namesOf($this->query()->where(self::column('name'), Operator::Equals, 'музей')));
        self::assertSame(['музей'], $this->namesOf($this->query()->whereIn(self::column('name'), ['музей'])));
        self::assertSame(['Код', 'Музей', 'музей'], $this->query()->aggregate()->distinctValues(self::column('name')));
        $this->db->execute("UPDATE text_places SET about = CASE id WHEN 'p000' THEN 'музей' WHEN 'p001' THEN 'Музей' ELSE 'МУЗЕЙ' END");
        self::assertSame(['МУЗЕЙ', 'Музей', 'музей'], $this->query()->aggregate()->distinctValues(self::column('about')), 'spellings of one word stand by their bytes, not as they were written');
        $this->db->execute("INSERT INTO text_places (id, name, code) VALUES ('u1', 'x', 'Код'), ('u2', 'x', 'код')");
        self::assertSame(2, $this->query()->whereLike(self::column('code'), 'КОД')->count());
    }

    #[Test]
    public function the_file_stays_one_that_any_program_opens(): void
    {
        $this->given('sqlite');
        self::assertCount(3, $this->query()->whereLike(self::column('name'), 'музей')->fetchAll());

        $plain = new \PDO('sqlite:' . $this->file, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $all = static fn (string $sql): array => ($plain->query($sql) ?: throw new \RuntimeException($sql))->fetchAll(\PDO::FETCH_COLUMN);

        self::assertSame(['ok'], $all('PRAGMA integrity_check'));
        $schema = implode("\n", $all('SELECT sql FROM sqlite_master WHERE sql IS NOT NULL'));
        self::assertStringContainsString('text_places', $schema);
        self::assertStringNotContainsString('semitexa_', $schema);
        self::assertStringNotContainsString('COLLATE', $schema);
        $plain->exec("INSERT INTO text_places (id, name, code) VALUES ('z', 'Музей', 'z')");
        $plain->exec('REINDEX');
        self::assertCount(4, $this->query()->whereLike(self::column('name'), 'музей')->fetchAll(), 'and what it wrote is found here');
    }

    #[Test]
    public function an_equal_value_and_the_primary_key_are_still_looked_up_in_their_indexes(): void
    {
        $this->given('sqlite');
        $plan = fn (ResourceModelQuery $query): string => implode(' | ', array_column($this->db->execute('EXPLAIN QUERY PLAN ' . $query->toSql(), $query->toParams())->rows, 'detail'));

        self::assertStringContainsString('USING INDEX idx_name (name=?)', $plan($this->query()->where(self::column('name'), Operator::Equals, 'Музей')));
        self::assertStringContainsString('USING INDEX uniq_code (code=?)', $plan($this->query()->where(self::column('code'), Operator::Equals, 'c1')));
        $byTheKey = $plan($this->query()->orderBy(self::column('id'), Direction::Desc));
        self::assertStringContainsString('text_places', $byTheKey);
        self::assertStringNotContainsString('TEMP B-TREE', $byTheKey, 'rows by the key come from its index');
    }
}
