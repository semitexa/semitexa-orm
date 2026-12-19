<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Preview;

/**
 * Whether a preview may serve from its database, asked at most every RECHECK_SECONDS per
 * worker. A positive answer admits for SERVED_FOR_SECONDS from the start of its check and no
 * longer: a rebuild turns the mark to building first (preview:database), and a worker that saw it stops
 * serving within that bound instead of for the rest of its life (review, orm#156). A build that
 * finishes while the server runs is served within RECHECK_SECONDS, with no restart.
 *
 * An answer replaces the held one only when its check started later, and every request gets the
 * held answer, so a slow check cannot overwrite a newer one or admit its own request past it. A
 * check that throws holds UNREADABLE for the interval counted from its failure, and the held
 * answer says why requests are refused meanwhile.
 */
final class PreviewDatabaseGate
{
    /** Half the served bound, so a refresh lands before a positive answer runs out (review, orm#156). */
    public const RECHECK_SECONDS = 2.5;

    /**
     * How long a positive answer admits, counted from the start of its check: five seconds, the
     * bound a mark turned to building is honoured within; two intervals, so the refresh due after one has
     * a whole interval to land before requests are refused.
     */
    public const SERVED_FOR_SECONDS = 2 * self::RECHECK_SECONDS;

    /** How long a failed check is held before the database is asked again, counted from the failure. */
    public const UNREADABLE_FOR_SECONDS = 5.0;

    public const SERVED = 'served';
    public const UNBUILT = 'unbuilt';
    public const UNREADABLE = 'unreadable';
    /** No check has finished yet on this worker. */
    public const CHECKING = 'checking';

    /** @var self::SERVED|self::UNBUILT|self::UNREADABLE|self::CHECKING */
    private string $state = self::CHECKING;

    private float $stateStartedAt = -INF;

    /** When the latest check started: the next one waits RECHECK_SECONDS from it. */
    private float $lastStartedAt = -INF;

    /** Until when the held answer, a failure, keeps the database from being asked; -INF for any other answer. */
    private float $cooldownUntil = -INF;

    /** @param (\Closure(): float)|null $clock seconds; a monotonic clock by default */
    public function __construct(private readonly ?\Closure $clock = null)
    {
    }

    /**
     * @param \Closure(): bool $isMarked asks the database
     * @return self::SERVED|self::UNBUILT|self::UNREADABLE|self::CHECKING
     */
    public function state(\Closure $isMarked): string
    {
        $started = $this->now();
        if ($started >= max($this->lastStartedAt + self::RECHECK_SECONDS, $this->cooldownUntil)) {
            // Set before asking: requests arriving meanwhile take the held answer, not a check each.
            $this->lastStartedAt = $started;
            $failed = false;
            try {
                $answer = $isMarked() ? self::SERVED : self::UNBUILT;
            } catch (\Throwable) {
                $answer = self::UNREADABLE;
                $failed = true;
            }
            // Only a check that started later replaces the held answer. The failure cooldown
            // belongs to that answer: a newer success clears an older failure's (review, orm#156).
            if ($started >= $this->stateStartedAt) {
                $this->state = $answer;
                $this->stateStartedAt = $started;
                // Its own cooldown, not the refresh interval: a failing database is not asked
                // twice as often because positive answers are refreshed fast (review, orm#156).
                $this->cooldownUntil = $failed ? $this->now() + self::UNREADABLE_FOR_SECONDS : -INF;
            }
        }
        // Every request, the completing one too, gets the held answer: a newer refusal wins over
        // an older positive read. A positive answer admits for SERVED_FOR_SECONDS from the start
        // of its check, never longer, however slow its refresh (review, orm#156).
        if ($this->state === self::SERVED && $this->now() - $this->stateStartedAt >= self::SERVED_FOR_SECONDS) {
            return self::CHECKING;
        }

        return $this->state;
    }

    private function now(): float
    {
        // Monotonic: a wall clock stepped back would stretch a positive answer and hold the
        // next check (review, orm#156).
        return $this->clock !== null ? ($this->clock)() : hrtime(true) / 1e9;
    }
}
