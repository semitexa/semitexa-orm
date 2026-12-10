<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Transaction;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\MysqlDialect;
use Semitexa\Orm\Adapter\NullConnectionPool;
use Semitexa\Orm\Adapter\SqlDialect;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Adapter\SqliteDialect;
use Semitexa\Orm\Application\Service\Transaction\TransactionManager;

/**
 * Review, orm#140: the one-held-connection path opened every transaction
 * with SQLite's BEGIN IMMEDIATE, which an adapter holding a MySQL connection
 * would refuse. It now opens with the statement the adapter's dialect gives.
 */
final class TransactionManagerHeldConnectionBeginTest extends TestCase
{
    #[Test]
    public function each_dialect_names_its_own_write_transaction(): void
    {
        self::assertSame('BEGIN IMMEDIATE', (new SqliteDialect())->beginWriteTransaction());
        self::assertSame('START TRANSACTION', (new MysqlDialect())->beginWriteTransaction());
    }

    #[Test]
    public function the_held_connection_is_opened_with_its_dialects_statement(): void
    {
        $sqlite = new BeginRecordingAdapter(new SqliteDialect());
        (new TransactionManager(new NullConnectionPool(), $sqlite))->run(static fn () => null);
        self::assertSame(['BEGIN IMMEDIATE'], $sqlite->pdo->begins);

        $mysql = new BeginRecordingAdapter(new MysqlDialect());
        $ran = (new TransactionManager(new NullConnectionPool(), $mysql))->run(static fn () => 'ran');
        self::assertSame('ran', $ran);
        self::assertSame(['START TRANSACTION'], $mysql->pdo->begins, 'never SQLite\'s BEGIN IMMEDIATE on another dialect');
    }
}

/** Records the statement a transaction is opened with; runs it as SQLite's plain BEGIN. */
final class BeginRecordingPdo extends \PDO
{
    /** @var list<string> */
    public array $begins = [];

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public function exec(string $statement): int|false
    {
        if (str_starts_with($statement, 'BEGIN') || str_starts_with($statement, 'START')) {
            $this->begins[] = $statement;

            return parent::exec('BEGIN');
        }

        return parent::exec($statement);
    }
}

/** A held-connection adapter whose dialect the test chooses. */
final class BeginRecordingAdapter extends SqliteAdapter
{
    public readonly BeginRecordingPdo $pdo;

    public function __construct(private readonly SqlDialect $chosen)
    {
        parent::__construct('sqlite::memory:');
        $this->pdo = new BeginRecordingPdo();
    }

    public function dialect(): SqlDialect
    {
        return $this->chosen;
    }

    public function getPdo(): \PDO
    {
        return $this->pdo;
    }
}
