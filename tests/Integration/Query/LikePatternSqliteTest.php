<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Query;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Query\LikePattern;

/**
 * On SQLite a backslash-escaped term matched nothing: SQLite's LIKE has no
 * default escape character (tk-orm-like-escape-has-no-escape-clause-on-sqlite).
 * A LikePattern and its ESCAPE '!' find exactly the literal rows on a real
 * SQLite database.
 */
final class LikePatternSqliteTest extends TestCase
{
    private SqliteAdapter $db;

    protected function setUp(): void
    {
        $this->db = new SqliteAdapter('sqlite::memory:');
        $this->db->execute('CREATE TABLE notes (v VARCHAR(32) NOT NULL)');
        foreach (['50%', '500', 'a_b', 'axb', 'a!b', 'ab'] as $v) {
            $this->db->execute('INSERT INTO notes (v) VALUES (:v)', ['v' => $v]);
        }
    }

    /** @return list<string> */
    private function matching(LikePattern $pattern): array
    {
        $rows = $this->db->execute(
            "SELECT v FROM notes WHERE v LIKE :p ESCAPE '" . LikePattern::ESCAPE . "' ORDER BY v",
            ['p' => $pattern->pattern],
        )->rows;

        return array_values(array_map(static fn (array $row): string => (string) $row['v'], $rows));
    }

    #[Test]
    public function wildcards_in_the_term_match_only_themselves(): void
    {
        self::assertSame(['50%'], $this->matching(LikePattern::contains('50%')));
        self::assertSame(['a_b'], $this->matching(LikePattern::contains('a_b')));
        self::assertSame(['a!b'], $this->matching(LikePattern::contains('a!b')), 'the escape character itself is literal too');
    }

    #[Test]
    public function the_anchored_forms_match_at_their_end_only(): void
    {
        self::assertSame(['50%', '500'], $this->matching(LikePattern::startsWith('50')));
        self::assertSame(['a!b', 'a_b', 'ab', 'axb'], $this->matching(LikePattern::startsWith('a')));
        self::assertSame(['50%'], $this->matching(LikePattern::endsWith('0%')));
    }

    #[Test]
    public function the_old_backslash_escape_matched_nothing_on_sqlite(): void
    {
        // What CollectionQueryCompiler used to send: the reason for this change.
        $rows = $this->db->execute('SELECT v FROM notes WHERE v LIKE :p', ['p' => '%50\\%%'])->rows;

        self::assertSame([], $rows);
    }
}
