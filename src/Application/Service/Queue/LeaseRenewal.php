<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Queue;

use Semitexa\Core\Log\StaticLoggerBridge;

/**
 * Keeps one claimed message's lease alive while its callback runs: nothing
 * renewed it, so a job that ran past the lease was reclaimed by another
 * consumer and ran twice.
 *
 * Two clocks, by where the callback runs:
 *
 * - Inside a Swoole coroutine, a timer. Each tick is a coroutine of its own
 *   and takes its own pooled connection. A callback that never yields (pure
 *   CPU, a blocking call Swoole does not hook) gives the timer no turn.
 * - Outside one (`bin/semitexa queue:work`), SIGALRM with async signals. PHP
 *   runs the handler between two opcodes of the job, never inside a C call,
 *   so no driver call is cut in half; the transport gives the handler a
 *   connection of its own where it can (see DatabaseQueueTransport). What the
 *   job can notice: a `sleep()`/`usleep()` in it returns early when the alarm
 *   arrives, and a single blocking call longer than the lease (one query, one
 *   HTTP call) holds the handler back until it returns. The handler and the
 *   alarm found at start are put back at stop. Without pcntl nothing renews,
 *   as before. Not for a process whose Swoole timers run without a reactor:
 *   those use SIGALRM themselves.
 *
 * A renewal that finds the lease gone stops renewing, remembers it, and calls
 * $onLost once, then and there: a callback that never returns would otherwise
 * keep the loss unreported. One that fails (the database is away) is logged
 * once and tried again next tick.
 */
final class LeaseRenewal
{
    private bool $lost = false;
    private bool $active = false;
    private bool $failureLogged = false;
    private bool $ticking = false;
    private ?int $timerId = null;

    private bool $onSignals = false;
    private bool $previousAsync = false;
    /** @var callable|int */
    private mixed $previousHandler = 0;
    private int $previousAlarm = 0;
    private float $startedAt = 0.0;

    /**
     * @param \Closure(): bool $renew whether this consumer still holds the lease
     * @param float $intervalSeconds whole seconds outside a coroutine (an alarm has no fractions), at least one
     * @param (\Closure(): void)|null $onLost called once, when a renewal finds the lease gone
     */
    public function __construct(
        private readonly \Closure $renew,
        private readonly float $intervalSeconds,
        private readonly ?\Closure $onLost = null,
    ) {}

    public function start(): void
    {
        if ($this->active) {
            return;
        }
        $this->active = true;
        $this->startedAt = microtime(true);

        if (class_exists(\Swoole\Coroutine::class, false) && \Swoole\Coroutine::getCid() > 0) {
            $timerId = \Swoole\Timer::tick(max(1, (int) round($this->intervalSeconds * 1000)), function (): void {
                $this->tick();
            });
            // false when the timer could not be set, whatever the stub says.
            $this->timerId = $timerId > 0 ? $timerId : null;

            return;
        }

        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')
            || !function_exists('pcntl_signal_get_handler') || !function_exists('pcntl_alarm')
            || !function_exists('pcntl_signal_dispatch') || !defined('SIGALRM')) {
            return;
        }

        $this->onSignals = true;
        $this->previousAsync = pcntl_async_signals(true);
        $this->previousHandler = pcntl_signal_get_handler(SIGALRM);
        pcntl_signal(SIGALRM, function (): void {
            $this->tick();
            // Armed again only after the renewal returned: a slow one never
            // meets the next alarm inside itself.
            if ($this->active && !$this->lost) {
                pcntl_alarm($this->alarmSeconds());
            }
        });
        $this->previousAlarm = pcntl_alarm($this->alarmSeconds());
    }

    public function stop(): void
    {
        if (!$this->active) {
            return;
        }
        $this->active = false;

        if ($this->timerId !== null) {
            \Swoole\Timer::clear($this->timerId);
            $this->timerId = null;
        }

        if ($this->onSignals) {
            $this->onSignals = false;
            pcntl_alarm(0);
            // An alarm that already arrived runs now, on this handler (which
            // does nothing once stopped), not later on the one put back.
            pcntl_signal_dispatch();
            pcntl_signal(SIGALRM, $this->previousHandler);
            if ($this->previousAlarm > 0) {
                // The caller's alarm, less the time spent here; one that came
                // due meanwhile goes off in a second.
                pcntl_alarm(max(1, $this->previousAlarm - (int) floor(microtime(true) - $this->startedAt)));
            }
            pcntl_async_signals($this->previousAsync);
        }
    }

    /** Whether a renewal found the lease taken by another consumer. */
    public function lost(): bool
    {
        return $this->lost;
    }

    private function alarmSeconds(): int
    {
        return max(1, (int) round($this->intervalSeconds));
    }

    private function tick(): void
    {
        // One renewal at a time: a slow one that a coroutine timer's next tick
        // overtook would find the same loss and report it twice (CodeRabbit).
        if (!$this->active || $this->lost || $this->ticking) {
            return;
        }
        $this->ticking = true;
        try {
            if (!($this->renew)()) {
                // Stopped while the renewal ran (a coroutine tick that
                // outlived stop()): the ack may have deleted the row under it.
                // Not a loss to report; the settlement says if one happened.
                if (!$this->active) {
                    return;
                }
                $this->lost = true;
                if ($this->timerId !== null) {
                    \Swoole\Timer::clear($this->timerId);
                    $this->timerId = null;
                }
                if ($this->onLost !== null) {
                    ($this->onLost)();
                }
            }
        } catch (\Throwable $e) {
            // Never out of here: from a signal handler it would be thrown
            // into the job at whatever line it had reached.
            if (!$this->failureLogged) {
                $this->failureLogged = true;
                StaticLoggerBridge::warning('orm', 'A queue lease renewal failed; it is tried again on the next tick: ' . $e->getMessage(), [
                    'exception' => $e::class,
                ]);
            }
        } finally {
            $this->ticking = false;
        }
    }
}
