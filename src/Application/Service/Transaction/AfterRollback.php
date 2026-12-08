<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Transaction;

use Semitexa\Core\Log\StaticLoggerBridge;

/**
 * Work TransactionManager::afterRollback() runs if the transaction (or its
 * savepoint) rolls back; with $evenIfCommitFailed also
 * when the COMMIT itself threw.
 */
final readonly class AfterRollback
{
    public function __construct(public \Closure $work, public bool $evenIfCommitFailed = false) {}

    /**
     * What was buffered in what rolled back (TransactionManager): its afterRollback() work runs, the
     * rest is dropped. Not when the COMMIT threw ($committing): it may have gone
     * through, and media then deleted the original of an asset whose row was
     * kept. Left in place it is at worst a file nothing points at.
     * @param array<object> $events
     */
    public static function runAll(array $events, string $connectionName, bool $committing = false): void
    {
        $undo = array_filter($events, static fn (object $event): bool => $event instanceof AfterRollback);
        $work = array_filter($undo, static fn (AfterRollback $event): bool => !$committing || $event->evenIfCommitFailed);
        if (count($undo) > count($work)) {
            StaticLoggerBridge::warning('orm', 'The commit failed and may have gone through: afterRollback() work was not run, and what it was to undo is kept.', [
                'connection' => $connectionName,
                'skipped' => count($undo) - count($work),
            ]);
        }

        foreach ($work as $event) {
            try {
                ($event->work)();
            } catch (\Throwable $e) {
                StaticLoggerBridge::error('orm', 'afterRollback() work failed; what it was to undo stays.', [
                    'connection' => $connectionName,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
