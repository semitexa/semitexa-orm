<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Query;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\UpdateQuery;
use Semitexa\Orm\Tests\Support\RequiresDatabase;

/**
 * REGRESSION (tk-orm-mysql-rowcount-counts-changed-not-matched). MySQL counted
 * the rows an UPDATE CHANGED, SQLite the rows it MATCHED. An UPDATE that wrote
 * the stored values reported 0 on MySQL only, so a compare-and-set whose new
 * value equals the old one (SettingsStore::compareAndSet) read as a lost claim.
 * The ORM's MySQL connections now set ATTR_FOUND_ROWS: matched, on both.
 */
final class UpdateCountsMatchedRowsMysqlTest extends TestCase
{
    use RequiresDatabase;

    private OrmManager $orm;

    protected function setUp(): void
    {
        $this->orm = self::mysqlOrm('the changed-versus-matched count is MySQL\'s');
        $db = $this->orm->getAdapter();
        $db->execute('DROP TABLE IF EXISTS rowcount_settings');
        $db->execute('CREATE TABLE rowcount_settings (id VARCHAR(8) PRIMARY KEY, value VARCHAR(16) NOT NULL) ENGINE=InnoDB');
        $db->execute("INSERT INTO rowcount_settings VALUES ('a', 'on'), ('b', 'on'), ('c', 'off')");
    }

    protected function tearDown(): void
    {
        if (isset($this->orm)) {
            try {
                $this->orm->getAdapter()->execute('DROP TABLE IF EXISTS rowcount_settings');
            } finally {
                $this->orm->shutdown();
            }
        }
    }

    #[Test]
    public function an_update_that_writes_the_stored_value_counts_the_row(): void
    {
        $db = $this->orm->getAdapter();

        self::assertSame(1, (new UpdateQuery('rowcount_settings', $db))->execute(['id' => 'a', 'value' => 'on'], 'id'), 'matched, unchanged: 1, as on SQLite');
        self::assertSame(1, (new UpdateQuery('rowcount_settings', $db))->execute(['id' => 'a', 'value' => 'off'], 'id'), 'matched and changed');
        self::assertSame(0, (new UpdateQuery('rowcount_settings', $db))->execute(['id' => 'zz', 'value' => 'on'], 'id'), 'a missing row is still 0');

        // Two match, one of them already holds the value.
        self::assertSame(2, (new UpdateQuery('rowcount_settings', $db))->whereIn('id', ['b', 'c'])->executeWhere(['value' => 'on']));

        // A compare-and-set whose next value is the expected one.
        $cas = $db->execute(
            'UPDATE rowcount_settings SET value = :next WHERE id = :id AND value = :expected',
            ['next' => 'on', 'id' => 'b', 'expected' => 'on'],
        );
        self::assertSame(1, $cas->rowCount, 'the claim matched: it is won, not lost');

        $values = array_column($db->query('SELECT id, value FROM rowcount_settings ORDER BY id')->fetchAll(), 'value', 'id');
        self::assertSame(['a' => 'off', 'b' => 'on', 'c' => 'on'], $values);
    }
}
