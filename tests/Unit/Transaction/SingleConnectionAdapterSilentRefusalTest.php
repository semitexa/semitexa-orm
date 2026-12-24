<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Transaction;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\Transaction\SingleConnectionAdapter;
use Semitexa\Orm\Exception\ConstraintViolationException;

/**
 * A connection in ERRMODE_SILENT says no by answering false. The adapter takes any PDO, and read that as
 * a statement done with no rows: a write refused inside a transaction was committed over (review, orm#145).
 */
final class SingleConnectionAdapterSilentRefusalTest extends TestCase
{
    #[Test]
    public function a_statement_refused_without_a_throw_is_an_error(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
        $adapter = new SingleConnectionAdapter($pdo, '3.45.0');
        $adapter->query('CREATE TABLE seats (id INTEGER PRIMARY KEY)');

        self::assertSame(1, $adapter->execute('INSERT INTO seats (id) VALUES (:id)', ['id' => 7])->rowCount);
        try {
            $adapter->execute('INSERT INTO seats (id) VALUES (:id)', ['id' => 7]);
            $refused = null;
        } catch (\Throwable $refused) {
        }

        self::assertInstanceOf(ConstraintViolationException::class, $refused, 'classified as on a connection that throws');
        self::assertStringContainsString('UNIQUE constraint failed: seats.id', $refused->getMessage());
    }
}
