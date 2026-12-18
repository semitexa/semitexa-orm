<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Preview;

/**
 * Whether a preview may serve from its database, asked at most every RECHECK_SECONDS per
 * worker. Every answer is held for that long only, a positive one included: a rebuild withdraws
 * the mark first (preview:database), and a worker that saw it before stops serving within the
 * interval instead of for the rest of its life (review, orm#156). A build that finishes while
 * the server runs is served within the interval too, with no restart.
 *
 * An answer replaces the held one only when its check started later, so a slow check cannot
 * overwrite a newer one; a check that throws holds UNREADABLE for the interval counted from its
 * failure, and the held answer says why requests are refused meanwhile.
 */
final class PreviewDatabaseGate
{
    public const RECHECK_SECONDS = 5.0;

    public const SERVED = 'served';
    public const UNBUILT = 'unbuilt';
    public const UNREADABLE = 'unreadable';
    /** No check has finished yet on this worker. */
    public const CHECKING = 'checking';

    /** @var self::SERVED|self::UNBUILT|self::UNREADABLE|self::CHECKING */
    private string $state = self::CHECKING;

    private float $stateStartedAt = -INF;

    private float $nextCheckAt = 0.0;

    /** @param (\Closure(): float)|null $clock seconds; microtime by default */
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
        if ($started < $this->nextCheckAt) {
            return $this->state;
        }
        // Set before asking: requests arriving meanwhile take the held answer, not a check each.
        $this->nextCheckAt = $started + self::RECHECK_SECONDS;
        try {
            $answer = $isMarked() ? self::SERVED : self::UNBUILT;
        } catch (\Throwable) {
            $answer = self::UNREADABLE;
            $this->nextCheckAt = max($this->nextCheckAt, $this->now() + self::RECHECK_SECONDS);
        }
        if ($started >= $this->stateStartedAt) {
            $this->state = $answer;
            $this->stateStartedAt = $started;
        }

        return $answer;
    }

    private function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : microtime(true);
    }
}
