<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Preview;

/**
 * Whether a preview may serve from its database: once the mark is seen it stays seen for the
 * worker's life; while it is missing the database is asked again at most every
 * RECHECK_SECONDS, so a preview:database run after the server started is served within that,
 * with no restart and no query on every request.
 */
final class PreviewDatabaseGate
{
    public const RECHECK_SECONDS = 5.0;

    private bool $marked = false;

    private float $nextCheckAt = 0.0;

    /**
     * @param \Closure(): bool $isMarked asks the database; what it throws reaches the caller
     */
    public function admits(\Closure $isMarked, float $now): bool
    {
        if ($this->marked) {
            return true;
        }
        if ($now < $this->nextCheckAt) {
            return false;
        }
        // Set before asking: a database that throws is not asked again on every request either.
        $this->nextCheckAt = $now + self::RECHECK_SECONDS;
        $this->marked = $isMarked();

        return $this->marked;
    }
}
