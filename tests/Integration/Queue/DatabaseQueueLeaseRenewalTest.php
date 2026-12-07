<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Queue;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Orm\Application\Service\Queue\DatabaseQueueTransport;
use Semitexa\Orm\Application\Service\Queue\LeaseRenewal;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;

/**
 * Nothing renewed a claimed message's lease: a job that ran past it was taken
 * by a second consumer and ran twice, and the first one's guarded ack then
 * changed nothing without a word. A two-second lease stands in for the 300.
 */
final class DatabaseQueueLeaseRenewalTest extends TestCase
{
    private OrmManager $orm;
    private DatabaseQueueTransport $transport;
    private DatabaseQueueTransport $other;
    private string|false $previousLease = false;
    private mixed $previousLogger = null;
    private int $previousRuntimeHooks = 0;
    /** @var array<string, mixed>|null */
    private ?array $previousCoroutineOptions = null;

    /** @var \ArrayObject<int, array{message: string, context: array<string, mixed>}> */
    private \ArrayObject $warnings;

    protected function setUp(): void
    {
        // Before any Co\run(): the runtime hooks and coroutine options this
        // test changes are put back as found.
        $this->previousRuntimeHooks = \Swoole\Runtime::getHookFlags();
        $this->previousCoroutineOptions = \Swoole\Coroutine::getOptions();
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
        $this->transport = $this->transportOnTheSameDatabase();
        $this->other = $this->transportOnTheSameDatabase();

        $this->previousLease = getenv('QUEUE_LEASE_SECONDS');
        putenv('QUEUE_LEASE_SECONDS=2');

        $this->previousLogger = (new \ReflectionProperty(StaticLoggerBridge::class, 'logger'))->getValue();
        $this->warnings = new \ArrayObject();
        StaticLoggerBridge::set(new class ($this->warnings) implements LoggerInterface {
            /** @param \ArrayObject<int, array{message: string, context: array<string, mixed>}> $warnings */
            public function __construct(private readonly \ArrayObject $warnings) {}

            public function warning(string $message, array $context = []): void
            {
                $this->warnings->append(['message' => $message, 'context' => $context]);
            }

            public function error(string $message, array $context = []): void {}

            public function critical(string $message, array $context = []): void {}

            public function info(string $message, array $context = []): void {}

            public function notice(string $message, array $context = []): void {}

            public function debug(string $message, array $context = []): void {}
        });
    }

    protected function tearDown(): void
    {
        putenv($this->previousLease === false ? 'QUEUE_LEASE_SECONDS' : 'QUEUE_LEASE_SECONDS=' . $this->previousLease);
        (new \ReflectionProperty(StaticLoggerBridge::class, 'logger'))->setValue(null, $this->previousLogger);
        // The hooks and options found. None set (null) is Co\run()'s default,
        // which hooks everything: Coroutine::set() cannot unset an option.
        \Swoole\Runtime::setHookFlags($this->previousRuntimeHooks);
        \Swoole\Coroutine::set($this->previousCoroutineOptions ?? ['hook_flags' => SWOOLE_HOOK_ALL]);
    }

    #[Test]
    public function a_job_longer_than_its_lease_keeps_it_in_a_coroutine_and_runs_once(): void
    {
        $this->transport->publish('jobs', 'slow');
        $runs = 0;
        $stolen = false;
        $failure = null;

        \Swoole\Coroutine\run(function () use (&$runs, &$stolen, &$failure): void {
            try {
                $this->transport->consumeOne('jobs', function () use (&$runs, &$stolen): void {
                    $runs++;
                    // Four seconds on a two-second lease, a second consumer asking all the while.
                    for ($i = 0; $i < 8; $i++) {
                        \Swoole\Coroutine::sleep(0.5);
                        $stolen = $this->other->consumeOne('jobs', static function () use (&$runs): void {
                            $runs++;
                        }) || $stolen;
                    }
                });
            } catch (\Throwable $e) {
                $failure = $e;
            }
        });

        self::assertNull($failure);
        self::assertFalse($stolen, 'the lease was renewed: no second consumer could claim the message');
        self::assertSame(1, $runs);
        self::assertSame([], $this->rows(), 'its own ack still found the lease');
        self::assertCount(0, $this->warnings);
        self::assertSame([], iterator_to_array(\Swoole\Timer::list()), 'the ticker is cleared with the callback');
    }

    #[Test]
    public function a_job_longer_than_its_lease_keeps_it_in_the_cli_worker_and_runs_once(): void
    {
        self::assertSame(-1, \Swoole\Coroutine::getCid(), 'outside any coroutine, as queue:work runs');
        $this->transport->publish('jobs', 'slow');  // before the alarm is taken: a throw here leaves it as found
        $handlerBefore = pcntl_signal_get_handler(SIGALRM);
        $asyncBefore = pcntl_async_signals();
        $alarmBefore = pcntl_alarm(0);
        $alarmTakenAt = microtime(true);
        $runs = 0;
        $stolen = false;

        try {
            $this->transport->consumeOne('jobs', function () use (&$runs, &$stolen): void {
                $runs++;
                // By the clock: the alarm cuts a usleep short.
                $until = microtime(true) + 4.0;
                while (microtime(true) < $until) {
                    usleep(200_000);
                    $stolen = $this->other->consumeOne('jobs', static function () use (&$runs): void {
                        $runs++;
                    }) || $stolen;
                }
            });
            $handlerAfter = pcntl_signal_get_handler(SIGALRM);
            $asyncAfter = pcntl_async_signals();
            $alarmLeft = pcntl_alarm(0);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $handlerBefore);
            pcntl_async_signals($asyncBefore);
            self::rearm($alarmBefore, $alarmTakenAt);
        }

        self::assertFalse($stolen, 'the lease was renewed: no second consumer could claim the message');
        self::assertSame(1, $runs);
        self::assertSame([], $this->rows(), 'its own ack still found the lease');
        self::assertCount(0, $this->warnings);
        self::assertSame($handlerBefore, $handlerAfter, 'the SIGALRM handler it found is back');
        self::assertSame($asyncBefore, $asyncAfter);
        self::assertSame(0, $alarmLeft, 'no alarm is left armed');
    }

    #[Test]
    public function the_cli_renewal_gives_back_the_alarm_and_the_handler_of_its_caller(): void
    {
        $this->transport->publish('jobs', 'quick');  // before the alarm is taken: a throw here leaves it as found
        $handlerBefore = pcntl_signal_get_handler(SIGALRM);
        $asyncBefore = pcntl_async_signals();
        $alarmBefore = pcntl_alarm(0);
        $alarmTakenAt = microtime(true);
        $callers = static function (): void {
        };

        try {
            pcntl_signal(SIGALRM, $callers);
            pcntl_alarm(60);
            $this->transport->consumeOne('jobs', static function (): void {
            });
            $handlerAfter = pcntl_signal_get_handler(SIGALRM);
            $alarmLeft = pcntl_alarm(0);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $handlerBefore);
            pcntl_async_signals($asyncBefore);
            self::rearm($alarmBefore, $alarmTakenAt);
        }

        self::assertSame($callers, $handlerAfter);
        self::assertGreaterThan(50, $alarmLeft, "the caller's alarm runs on");
        self::assertLessThanOrEqual(60, $alarmLeft);
    }

    #[Test]
    public function an_ack_that_finds_the_lease_gone_says_so(): void
    {
        $this->transport->publish('jobs', 'a');
        $runs = 0;

        $this->transport->consumeOne('jobs', function () use (&$runs): void {
            $runs++;
            // The lease ran out (by hand) and another consumer took the message and finished it.
            $this->orm->getAdapter()->execute("UPDATE queue_messages SET lease_expires_at = datetime('now', '-1 seconds')");
            self::assertTrue($this->other->consumeOne('jobs', static function () use (&$runs): void {
                $runs++;
            }));
        });

        self::assertSame(2, $runs, 'the forced loss: it ran twice');
        self::assertCount(1, $this->warnings);
        $warning = $this->warnings->getArrayCopy()[0] ?? ['message' => '', 'context' => []];
        self::assertMatchesRegularExpression('/^Queue "jobs": message [0-9A-F]{32} lost its lease while its callback ran \(\d+\.\d s\)/', $warning['message']);
        self::assertSame('jobs', $warning['context']['queue'] ?? null);
        self::assertMatchesRegularExpression('/^[0-9A-F]{32}$/', self::text($warning['context']['message_id'] ?? null));
        self::assertIsFloat($warning['context']['ran_seconds'] ?? null);
        self::assertSame('orm', $warning['context']['_channel'] ?? null);
    }

    #[Test]
    public function a_renewal_that_finds_the_lease_gone_stops_and_the_nack_says_so(): void
    {
        $this->transport->publish('jobs', 'a');
        $handlerBefore = pcntl_signal_get_handler(SIGALRM);
        $asyncBefore = pcntl_async_signals();
        $alarmBefore = pcntl_alarm(0);
        $alarmTakenAt = microtime(true);
        $alarmLeft = null;
        $warnedWhileRunning = null;

        try {
            $this->transport->consumeOne('jobs', function () use (&$alarmLeft, &$warnedWhileRunning): void {
                // Another consumer holds it now, with a lease of its own.
                $this->orm->getAdapter()->execute("UPDATE queue_messages SET lease_owner = 'consumer-b', lease_expires_at = '2099-01-01 00:00:00'");
                // Two renewals' time: the first finds the lease gone, no second one is armed.
                $until = microtime(true) + 2.3;
                while (microtime(true) < $until) {
                    usleep(100_000);
                }
                $alarmLeft = pcntl_alarm(0);
                $warnedWhileRunning = count($this->warnings);
                throw new \RuntimeException('boom');
            });
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $handlerBefore);
            pcntl_async_signals($asyncBefore);
            self::rearm($alarmBefore, $alarmTakenAt);
        }

        $row = $this->rows()[0] ?? [];
        self::assertSame(['processing', 'consumer-b', '2099-01-01 00:00:00', null], [$row['status'] ?? null, $row['lease_owner'] ?? null, $row['lease_expires_at'] ?? null, $row['last_error'] ?? null], "the other consumer's row is untouched");
        self::assertSame(0, $alarmLeft, 'no further renewal is armed');
        self::assertSame(1, $warnedWhileRunning, 'said when the renewal found it, while the callback still ran');
        self::assertCount(1, $this->warnings, 'and once: the nack that changed nothing says nothing more');
        self::assertSame('renewal', $this->warnings[0]['context']['found_by'] ?? null);
        self::assertTrue($this->warnings[0]['context']['renewal_saw_the_loss'] ?? null, 'the renewal remembered the loss');
        self::assertStringContainsString('lost its lease', $this->warnings[0]['message']);
    }

    #[Test]
    public function two_renewals_in_flight_that_both_find_the_loss_report_it_once(): void
    {
        // CodeRabbit, orm#128: a slow renewal overtaken by the timer's next
        // tick; both would find the lease gone and both would report it.
        $reported = 0;
        $calls = 0;
        $renewal = new LeaseRenewal(
            static function () use (&$calls): bool {
                $calls++;
                \Swoole\Coroutine::sleep(0.05);

                return false;
            },
            60.0,
            static function () use (&$reported): void {
                $reported++;
            },
        );
        (new \ReflectionProperty(LeaseRenewal::class, 'active'))->setValue($renewal, true);
        $tick = new \ReflectionMethod(LeaseRenewal::class, 'tick');

        \Swoole\Coroutine\run(static function () use ($tick, $renewal): void {
            \Swoole\Coroutine::create(static fn () => $tick->invoke($renewal));
            \Swoole\Coroutine::create(static fn () => $tick->invoke($renewal));
        });

        self::assertTrue($renewal->lost());
        self::assertSame(1, $calls, 'the second tick did not start while the first ran');
        self::assertSame(1, $reported);
    }

    #[Test]
    public function a_renewal_that_returns_after_stop_reports_no_loss(): void
    {
        // CodeRabbit, orm#128: a coroutine tick that outlived stop() met the
        // row its job's ack had just deleted, and reported a lease loss.
        $reported = 0;
        $renewal = null;
        $renewal = new LeaseRenewal(
            static function () use (&$renewal): bool {
                $renewal?->stop();

                return false;
            },
            60.0,
            static function () use (&$reported): void {
                $reported++;
            },
        );
        (new \ReflectionProperty(LeaseRenewal::class, 'active'))->setValue($renewal, true);
        $tick = new \ReflectionMethod(LeaseRenewal::class, 'tick');
        $tick->invoke($renewal);

        self::assertSame(0, $reported);
        self::assertFalse($renewal->lost());

        // And while still active, the same answer is a loss, reported once.
        $active = new LeaseRenewal(static fn (): bool => false, 60.0, static function () use (&$reported): void {
            $reported++;
        });
        (new \ReflectionProperty(LeaseRenewal::class, 'active'))->setValue($active, true);
        $tick->invoke($active);
        $tick->invoke($active);
        self::assertTrue($active->lost());
        self::assertSame(1, $reported);
    }

    #[Test]
    public function a_lease_value_that_is_not_a_whole_number_of_seconds_is_the_default(): void
    {
        foreach (['1s', '1.5', '-5', '0'] as $value) {
            putenv('QUEUE_LEASE_SECONDS=' . $value);
            $this->orm->getAdapter()->execute('DELETE FROM queue_messages');
            $this->transport->publish('jobs', 'a');
            $lease = null;

            $this->transport->consumeOne('jobs', function () use (&$lease): void {
                $lease = (int) self::text($this->orm->getAdapter()->execute("SELECT strftime('%s', lease_expires_at) - strftime('%s', 'now') AS lease FROM queue_messages")->rows[0]['lease'] ?? null);
            });

            self::assertGreaterThanOrEqual(298, $lease, $value);
            self::assertLessThanOrEqual(300, $lease, $value);
        }
    }

    #[Test]
    public function the_lease_is_as_long_as_QUEUE_LEASE_SECONDS_says(): void
    {
        putenv('QUEUE_LEASE_SECONDS=40');
        $this->transport->publish('jobs', 'a');
        $lease = null;

        $this->transport->consumeOne('jobs', function () use (&$lease): void {
            $lease = (int) self::text($this->orm->getAdapter()->execute("SELECT strftime('%s', lease_expires_at) - strftime('%s', 'now') AS lease FROM queue_messages")->rows[0]['lease'] ?? null);
        });

        self::assertGreaterThanOrEqual(38, $lease);
        self::assertLessThanOrEqual(40, $lease);
    }

    private function transportOnTheSameDatabase(): DatabaseQueueTransport
    {
        $transport = new DatabaseQueueTransport();
        (new \ReflectionProperty(DatabaseQueueTransport::class, 'orm'))->setValue($transport, $this->orm);

        return $transport;
    }

    /** A caller's alarm found before the test, less the time the test took. */
    private static function rearm(int $alarm, float $takenAt): void
    {
        if ($alarm > 0) {
            pcntl_alarm(max(1, $alarm - (int) floor(microtime(true) - $takenAt)));
        }
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(): array
    {
        return $this->orm->getAdapter()->execute('SELECT status, lease_owner, lease_expires_at, last_error FROM queue_messages')->rows;
    }
}
