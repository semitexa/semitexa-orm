<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Query;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\DeleteQuery;

/**
 * DeleteQuery is the single delete path used by AggregateWriteEngine — row
 * deletes, cascade-owned relation cleanup and pivot resync all go through it
 * instead of hand-built DELETE strings. Exercised against a real in-memory
 * SQLite driver so the generated SQL is proven to execute, not just to look
 * right.
 */
final class DeleteQueryTest extends TestCase
{
    private DatabaseAdapterInterface $adapter;

    protected function setUp(): void
    {
        $this->adapter = (new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true)))->getAdapter();
        $this->adapter->execute('CREATE TABLE widget (id INTEGER PRIMARY KEY, owner_id TEXT NOT NULL, label TEXT NOT NULL)');
        foreach ([
            [1, 'alice', 'first'],
            [2, 'alice', 'second'],
            [3, 'bob', 'third'],
        ] as [$id, $owner, $label]) {
            $this->adapter->execute(
                'INSERT INTO widget (id, owner_id, label) VALUES (:id, :owner, :label)',
                ['id' => $id, 'owner' => $owner, 'label' => $label],
            );
        }
    }

    /** @return list<int> */
    private function remainingIds(): array
    {
        $rows = $this->adapter->query('SELECT id FROM widget ORDER BY id')->rows;

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    #[Test]
    public function execute_deletes_the_single_row_matching_the_column(): void
    {
        (new DeleteQuery('widget', $this->adapter))->execute('id', 2);

        self::assertSame([1, 3], $this->remainingIds());
    }

    #[Test]
    public function execute_is_not_limited_to_primary_keys_and_deletes_every_match(): void
    {
        // The cascade-owned and pivot paths call execute() with a foreign key,
        // so a non-unique column must delete the whole matching set.
        (new DeleteQuery('widget', $this->adapter))->execute('owner_id', 'alice');

        self::assertSame([3], $this->remainingIds());
    }

    #[Test]
    public function execute_narrows_further_when_conditions_were_already_staged(): void
    {
        (new DeleteQuery('widget', $this->adapter))
            ->where('label', '=', 'second')
            ->execute('owner_id', 'alice');

        self::assertSame([1, 3], $this->remainingIds());
    }

    #[Test]
    public function repeated_execute_calls_on_one_instance_stay_independent(): void
    {
        // execute() stages an equality condition; if it kept it, the second
        // call would read WHERE owner_id = 'alice' AND owner_id = 'bob' and
        // delete nothing.
        $query = new DeleteQuery('widget', $this->adapter);
        $query->execute('owner_id', 'alice');
        $query->execute('owner_id', 'bob');

        self::assertSame([], $this->remainingIds());
    }

    #[Test]
    public function execute_where_applies_the_staged_conditions(): void
    {
        (new DeleteQuery('widget', $this->adapter))
            ->whereIn('id', [1, 3])
            ->executeWhere();

        self::assertSame([2], $this->remainingIds());
    }

    #[Test]
    public function execute_where_refuses_to_delete_the_whole_table(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('requires at least one WHERE condition');

        (new DeleteQuery('widget', $this->adapter))->executeWhere();
    }

    #[Test]
    public function execute_where_leaves_the_table_untouched_when_it_refuses(): void
    {
        try {
            (new DeleteQuery('widget', $this->adapter))->executeWhere();
        } catch (\LogicException) {
            // expected — the guard must fire before any statement is issued
        }

        self::assertSame([1, 2, 3], $this->remainingIds());
    }

    #[Test]
    public function a_backticked_column_cannot_break_out_of_its_identifier(): void
    {
        // execute() used to interpolate the column straight into the SQL while
        // where() escaped it; both paths now share the escaping. Unescaped this
        // reads as `id` OR `1` = :p — an always-true predicate that empties the
        // table. Escaped it is one nonsense identifier and the statement fails.
        $threw = false;
        try {
            (new DeleteQuery('widget', $this->adapter))->execute('id` OR `1', 1);
        } catch (\Throwable) {
            $threw = true;
        }

        self::assertTrue($threw, 'A broken-out identifier must not produce a runnable statement.');
        self::assertSame([1, 2, 3], $this->remainingIds(), 'No row may be deleted by an injected predicate.');
    }

    #[Test]
    public function a_backticked_table_cannot_break_out_of_its_identifier(): void
    {
        $threw = false;
        try {
            (new DeleteQuery('widget` WHERE 1=1 --', $this->adapter))->execute('id', 1);
        } catch (\Throwable) {
            $threw = true;
        }

        self::assertTrue($threw, 'A broken-out table name must not produce a runnable statement.');
        self::assertSame([1, 2, 3], $this->remainingIds(), 'No row may be deleted through the table identifier.');
    }
    #[Test]
    public function execute_keeps_staged_or_conditions_grouped(): void
    {
        // Staged `label = 'first' OR label = 'third'` narrowed by owner_id
        // must mean (A OR B) AND owner — not A OR (B AND owner), which also
        // deleted Alice's row 1.
        (new DeleteQuery('widget', $this->adapter))
            ->where('label', '=', 'first')
            ->orWhere('label', '=', 'third')
            ->execute('owner_id', 'bob');

        self::assertSame([1, 2], $this->remainingIds());
    }

    #[Test]
    public function a_raw_fragment_with_or_cannot_escape_the_other_conditions(): void
    {
        (new DeleteQuery('widget', $this->adapter))
            ->where('owner_id', '=', 'alice')
            ->whereRaw('label = ? OR label = ?', ['first', 'third'])
            ->executeWhere();

        // Bob's row 3 matches the raw fragment but not the owner condition.
        self::assertSame([2, 3], $this->remainingIds());
    }

    #[Test]
    public function raw_placeholders_inside_string_literals_are_not_bound(): void
    {
        $this->adapter->execute("UPDATE widget SET label = 'what?' WHERE id = 2");

        (new DeleteQuery('widget', $this->adapter))
            ->whereRaw("label = 'what?' AND owner_id = ?", ['alice'])
            ->executeWhere();

        self::assertSame([1, 3], $this->remainingIds());
    }

    #[Test]
    public function an_empty_in_list_deletes_nothing_and_an_empty_not_in_list_alone_is_refused(): void
    {
        // `IN ()` is invalid SQL on MySQL (SQLite happens to accept it, so the
        // statement text is checked too); an empty list is a valid input.
        $statements = [];
        $spy = new class ($this->adapter, $statements) implements DatabaseAdapterInterface {
            /** @param list<string> $statements */
            public function __construct(private DatabaseAdapterInterface $inner, private array &$statements) {}

            public function execute(string $sql, array $params = []): \Semitexa\Orm\Adapter\QueryResult
            {
                $this->statements[] = $sql;

                return $this->inner->execute($sql, $params);
            }

            public function supports(\Semitexa\Orm\Adapter\ServerCapability $capability): bool
            {
                return $this->inner->supports($capability);
            }

            public function getServerVersion(): string
            {
                return $this->inner->getServerVersion();
            }

            public function query(string $sql): \Semitexa\Orm\Adapter\QueryResult
            {
                return $this->inner->query($sql);
            }

            public function lastInsertId(): string
            {
                return $this->inner->lastInsertId();
            }
        };

        (new DeleteQuery('widget', $spy))->whereIn('id', [])->executeWhere();
        self::assertSame([1, 2, 3], $this->remainingIds());

        // An empty NOT IN excludes nothing: alone it would delete every row.
        try {
            (new DeleteQuery('widget', $spy))->whereNotIn('id', [])->executeWhere();
            self::fail('An empty NOT IN alone deleted the table.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('would write every row', $e->getMessage());
        }
        self::assertSame([1, 2, 3], $this->remainingIds());

        // Beside a condition of its own it excludes nothing and narrows nothing.
        (new DeleteQuery('widget', $spy))->where('owner_id', '=', 'bob')->whereNotIn('id', [])->executeWhere();
        self::assertSame([1, 2], $this->remainingIds());

        foreach ($statements as $sql) {
            self::assertStringNotContainsString('IN ()', $sql);
        }
        self::assertCount(2, $statements);
    }

    #[Test]
    public function an_empty_not_in_as_a_whole_or_branch_is_refused(): void
    {
        try {
            (new DeleteQuery('widget', $this->adapter))
                ->where('owner_id', '=', 'bob')
                ->orWhere('owner_id', '=', 'carol')
                ->whereNotIn('id', [])
                ->executeWhere();
        } catch (\LogicException $e) {
            self::fail('A NOT IN ANDed with a condition is not a whole branch: ' . $e->getMessage());
        }
        self::assertSame([1, 2], $this->remainingIds());

        // `1 = 1 OR owner_id = 'alice'`: the first branch is only the empty list, so every row.
        $this->expectException(\LogicException::class);
        (new DeleteQuery('widget', $this->adapter))->whereNotIn('id', [])->orWhere('owner_id', '=', 'alice')->executeWhere();
    }

    #[Test]
    public function every_row_stated_with_where_raw_is_still_a_choice(): void
    {
        self::assertSame(3, (new DeleteQuery('widget', $this->adapter))->whereRaw('1 = 1')->executeWhere());
        self::assertSame([], $this->remainingIds());
    }

    #[Test]
    public function a_delete_says_how_many_rows_it_took(): void
    {
        self::assertSame(2, (new DeleteQuery('widget', $this->adapter))->where('owner_id', '=', 'alice')->executeWhere());
        self::assertSame(0, (new DeleteQuery('widget', $this->adapter))->where('owner_id', '=', 'nobody')->executeWhere());
        self::assertSame(1, (new DeleteQuery('widget', $this->adapter))->execute('id', 3));
    }

    /** SQLite has no DELETE ... LIMIT in this build: the rows go through rowid. */
    #[Test]
    public function a_limited_delete_purges_in_batches_until_less_than_a_batch_is_left(): void
    {
        $batches = [];
        do {
            $deleted = (new DeleteQuery('widget', $this->adapter))->where('id', '>', 0)->limit(2)->executeWhere();
            $batches[] = $deleted;
        } while ($deleted === 2);

        self::assertSame([2, 1], $batches);
        self::assertSame([], $this->remainingIds());
    }

    #[Test]
    public function a_generated_column_named_rowid_is_seen_too(): void
    {
        $this->adapter->execute("CREATE TABLE gen (kind TEXT NOT NULL, rowid TEXT GENERATED ALWAYS AS ('same') VIRTUAL)");
        $this->adapter->execute("INSERT INTO gen (kind) VALUES ('old'), ('old'), ('keep')");

        self::assertSame(1, (new DeleteQuery('gen', $this->adapter))->where('kind', '=', 'old')->limit(1)->executeWhere());
        self::assertSame(['keep', 'old'], array_column($this->adapter->query('SELECT kind FROM gen ORDER BY kind')->rows, 'kind'));
    }

    /** A column named rowid is that column, not the row id: the limit must still hold, and the WHERE too. */
    #[Test]
    public function a_table_declaring_a_rowid_column_still_deletes_only_the_limit(): void
    {
        $this->adapter->execute('CREATE TABLE tagged (rowid TEXT NOT NULL, kind TEXT NOT NULL)');
        $this->adapter->execute("INSERT INTO tagged VALUES ('same', 'old'), ('same', 'old'), ('same', 'keep')");

        self::assertSame(1, (new DeleteQuery('tagged', $this->adapter))->where('kind', '=', 'old')->limit(1)->executeWhere());
        self::assertSame(['keep', 'old'], array_column($this->adapter->query('SELECT kind FROM tagged ORDER BY kind')->rows, 'kind'));
    }

    #[Test]
    public function a_table_declaring_every_row_id_name_is_refused_a_limit(): void
    {
        $this->adapter->execute('CREATE TABLE odd (rowid TEXT, _rowid_ TEXT, oid TEXT)');
        $this->adapter->execute("INSERT INTO odd VALUES ('a', 'b', 'x')");

        try {
            (new DeleteQuery('odd', $this->adapter))->where('oid', '=', 'x')->limit(1)->executeWhere();
            self::fail('a table declaring every row id name took a limited delete');
        } catch (\LogicException $e) {
            self::assertSame('limit() on SQLite needs the row id, and odd declares columns named rowid, _rowid_ and oid.', $e->getMessage());
        }
        self::assertSame([['oid' => 'x']], $this->adapter->query('SELECT oid FROM odd')->rows, 'refused before anything was deleted');
    }

    #[Test]
    public function a_limit_takes_at_least_one_row(): void
    {
        $this->expectExceptionMessage('limit() takes at least one row.');
        (new DeleteQuery('widget', $this->adapter))->limit(0);
    }

    #[Test]
    public function execute_keeps_the_builder_s_limit(): void
    {
        self::assertSame(1, (new DeleteQuery('widget', $this->adapter))->limit(1)->execute('owner_id', 'alice'));
        self::assertCount(2, $this->remainingIds());
    }

    /** Where the server has DELETE ... LIMIT (MySQL), the statement is the plain one. */
    #[Test]
    public function on_a_server_with_delete_limit_the_limit_is_native(): void
    {
        $recording = new class implements DatabaseAdapterInterface {
            /** @var list<string> */
            public array $sql = [];

            public function supports(\Semitexa\Orm\Adapter\ServerCapability $capability): bool
            {
                return $capability === \Semitexa\Orm\Adapter\ServerCapability::DeleteLimit;
            }

            public function getServerVersion(): string
            {
                return '8.0.40';
            }

            public function execute(string $sql, array $params = []): \Semitexa\Orm\Adapter\QueryResult
            {
                $this->sql[] = $sql;

                return new \Semitexa\Orm\Adapter\QueryResult(rows: [], rowCount: 3, lastInsertId: '0');
            }

            public function query(string $sql): \Semitexa\Orm\Adapter\QueryResult
            {
                return $this->execute($sql);
            }

            public function lastInsertId(): string
            {
                return '0';
            }
        };

        self::assertSame(3, (new DeleteQuery('widget', $recording))->where('owner_id', '=', 'alice')->limit(500)->executeWhere());
        self::assertSame(['DELETE FROM `widget` WHERE `owner_id` = :p_owner_id_1 LIMIT 500'], $recording->sql);
    }
}
