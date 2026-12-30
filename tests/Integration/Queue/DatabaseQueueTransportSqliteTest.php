<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Queue;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\Queue\DatabaseQueueTransport;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;

/**
 * The transport on SQLite, which DatabaseQueueTransportTest (MySQL here)
 * never ran: ids went back to the database raw, as text, which SQLite never
 * finds equal to the stored blob — nothing was claimed, acknowledged or
 * requeued.
 */
final class DatabaseQueueTransportSqliteTest extends TestCase
{
    private OrmManager $orm;
    private DatabaseQueueTransport $transport;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE queue_messages (
                id BLOB PRIMARY KEY,
                queue_name TEXT NOT NULL,
                payload TEXT NOT NULL,
                status TEXT NOT NULL,
                attempt_count INTEGER NOT NULL DEFAULT 0,
                max_attempts INTEGER NOT NULL DEFAULT 5,
                lease_owner TEXT NULL,
                lease_expires_at TEXT NULL,
                last_error TEXT NULL,
                queued_at TEXT NOT NULL
            )',
        );
        $this->transport = new DatabaseQueueTransport();
        (new \ReflectionProperty(DatabaseQueueTransport::class, 'orm'))->setValue($this->transport, $this->orm);
    }

    #[Test]
    public function a_message_is_claimed_and_acknowledged(): void
    {
        $this->transport->publish('jobs', 'a');

        $received = [];
        self::assertTrue($this->transport->consumeOne('jobs', function (string $p) use (&$received): void {
            $received[] = $p;
        }));

        self::assertSame(['a'], $received);
        self::assertSame([], $this->rows(), 'acknowledged: the row is gone');
    }

    /**
     * The database's clock judges what is due, not the worker's: a worker
     * whose clock ran ahead took a message before its time, and leases others
     * still held. A zone fourteen hours ahead stands in for that clock.
     */
    #[Test]
    public function a_worker_whose_clock_runs_ahead_does_not_take_a_message_before_it_is_due(): void
    {
        $this->orm->getAdapter()->execute("INSERT INTO queue_messages (id, queue_name, payload, status, queued_at) VALUES (UNHEX('00112233445566778899aabbccddeeff'), 'jobs', 'later', 'queued', datetime('now', '+60 seconds'))");
        $zone = date_default_timezone_get();
        date_default_timezone_set('Pacific/Kiritimati');
        try {
            $taken = $this->transport->consumeOne('jobs', static function (): void {
            });
        } finally {
            date_default_timezone_set($zone);
        }

        self::assertFalse($taken, 'due in a minute by the database clock');
    }

    /** Nothing removed dead letters, and the table only grew. */
    #[Test]
    public function dead_letters_older_than_the_retention_go_and_live_messages_stay(): void
    {
        $db = $this->orm->getAdapter();
        $old = date('Y-m-d H:i:s', time() - 15 * 86400);
        $recent = date('Y-m-d H:i:s', time() - 86400);
        foreach ([
            ['jobs.failed', 'queued', $old, 'dlq-old'],
            ['jobs.failed', 'queued', $recent, 'dlq-recent'],
            ['jobs', 'failed', $old, 'failed-old'],
            ['jobs', 'queued', $old, 'live-old'],
            ['other.failed', 'queued', $old, 'other-queue'],
        ] as [$queue, $status, $at, $payload]) {
            // As the transport writes ids: a blob, which a raw bound string is not on SQLite.
            $db->execute('INSERT INTO queue_messages (id, queue_name, payload, status, queued_at) VALUES (UNHEX(:id), :q, :p, :s, :at)', ['id' => bin2hex(random_bytes(16)), 'q' => $queue, 'p' => $payload, 's' => $status, 'at' => $at]);
        }
        $previous = getenv('QUEUE_DEAD_LETTER_RETENTION_DAYS');
        putenv('QUEUE_DEAD_LETTER_RETENTION_DAYS=14');
        try {
            self::assertSame(2, $this->transport->pruneDeadLetters('jobs'));
            putenv('QUEUE_DEAD_LETTER_RETENTION_DAYS=0');
            self::assertSame(0, $this->transport->pruneDeadLetters('other'), '0 keeps them');
        } finally {
            putenv($previous === false ? 'QUEUE_DEAD_LETTER_RETENTION_DAYS' : 'QUEUE_DEAD_LETTER_RETENTION_DAYS=' . $previous);
        }

        $left = array_column($this->orm->getAdapter()->execute('SELECT payload FROM queue_messages')->rows, 'payload');
        sort($left);
        self::assertSame(['dlq-recent', 'live-old', 'other-queue'], $left, 'a queued message is never a dead letter, whatever its age');
    }

    /** The column is UTC; parsed in PHP's zone, the time moved by the zone's offset. */
    #[Test]
    public function a_dead_letter_reads_its_time_as_utc_whatever_the_php_zone(): void
    {
        $this->orm->getAdapter()->execute("INSERT INTO queue_messages (id, queue_name, payload, status, last_error, queued_at) VALUES (UNHEX('00112233445566778899aabbccddeeff'), 'jobs', '{}', 'failed', 'boom', '2026-10-27 10:00:00')");
        $zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        try {
            $letters = $this->transport->deadLetters('jobs');
        } finally {
            date_default_timezone_set($zone);
        }

        self::assertCount(1, $letters);
        self::assertSame('2026-10-27T10:00:00+00:00', $letters[0]->failedAt?->format(\DATE_ATOM));
    }

    #[Test]
    public function a_failed_run_is_requeued_with_its_error(): void
    {
        $this->transport->publish('jobs', 'a');

        $this->transport->consumeOne('jobs', static function (): void {
            throw new \RuntimeException('boom');
        });

        $row = $this->rows()[0] ?? [];
        self::assertSame('queued', $row['status'] ?? null);
        self::assertSame(1, (int) ($row['attempt_count'] ?? 0));
        self::assertStringContainsString('boom', (string) ($row['last_error'] ?? ''));
    }

    /**
     * The sweep of another consumer failed the message while its last attempt still ran, past the
     * lease; the attempt then ended in an error, and that is what the dead letter has to say.
     */
    #[Test]
    public function a_last_attempt_that_fails_after_its_lease_ran_out_leaves_its_own_error(): void
    {
        $this->transport->publish('jobs', 'a');
        $this->orm->getAdapter()->execute('UPDATE queue_messages SET max_attempts = 1');

        $this->transport->consumeOne('jobs', function (): void {
            $this->sweptByAnotherConsumer();

            throw new \RuntimeException('boom');
        });

        self::assertSame(['failed'], array_column($this->rows(), 'status'));
        self::assertStringContainsString('boom', (string) $this->rows()[0]['last_error']);

        // An attempt that is not the last one has nothing to say about a message it lost.
        $this->orm->getAdapter()->execute("UPDATE queue_messages SET status = 'queued', attempt_count = 0, max_attempts = 5");
        $this->transport->consumeOne('jobs', function (): void {
            $this->orm->getAdapter()->execute('UPDATE queue_messages SET max_attempts = 1');
            $this->sweptByAnotherConsumer();

            throw new \RuntimeException('late');
        });
        self::assertStringContainsString('lease ran out', (string) $this->rows()[0]['last_error']);
    }

    /** The first consumer throws after the message was retried and failed again: the newer reason stays. */
    #[Test]
    public function a_late_error_does_not_replace_the_error_of_a_later_retry(): void
    {
        $this->transport->publish('jobs', 'a');
        $this->orm->getAdapter()->execute('UPDATE queue_messages SET max_attempts = 1');

        $this->transport->consumeOne('jobs', function (): void {
            $other = $this->sweptByAnotherConsumer();
            self::assertTrue($other->retryDeadLetter('jobs', $other->deadLetters('jobs')[0]->id));
            $other->consumeOne('jobs', static function (): void {
                throw new \RuntimeException('of the retry');
            });

            throw new \RuntimeException('of the first attempt');
        });

        self::assertSame(['failed'], array_column($this->rows(), 'status'));
        self::assertStringContainsString('of the retry', (string) $this->rows()[0]['last_error']);
    }

    /** The lease is over, and another consumer that finds nothing to take fails the message: the real sweep. */
    private function sweptByAnotherConsumer(): DatabaseQueueTransport
    {
        $this->orm->getAdapter()->execute("UPDATE queue_messages SET lease_expires_at = datetime('now', '-1 hour')");
        $other = new DatabaseQueueTransport();
        (new \ReflectionProperty(DatabaseQueueTransport::class, 'orm'))->setValue($other, $this->orm);
        self::assertFalse($other->consumeOne('jobs', static function (): void {
        }));
        self::assertSame(['failed'], array_column($this->rows(), 'status'));

        return $other;
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(): array
    {
        return $this->orm->getAdapter()->execute('SELECT status, attempt_count, last_error FROM queue_messages')->rows;
    }
}
