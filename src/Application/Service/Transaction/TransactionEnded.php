<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Transaction;

use Semitexa\Orm\Exception\ConnectionLostException;
use Semitexa\Orm\Exception\DatabaseException;
use Semitexa\Orm\Exception\DeadlockException;
use Semitexa\Orm\Exception\TransactionAbortedException;

/**
 * Whether the server has ended an open transaction under its caller, shared
 * by every adapter of one outer transaction (its savepoints too).
 *
 * A deadlock rolls the whole transaction back at once, and a lost connection
 * takes it with it. A callback that caught either and carried on used to
 * write on in autocommit: the rows before the error were gone, the rows after
 * it were committed, and the COMMIT failed with an untyped "There is no active
 * transaction". Once either is seen, every later statement is refused, and the
 * commit throws the original error, so runWithRetry() replays the whole work.
 *
 * A lock wait timeout is not recorded: MySQL undoes only that statement and
 * keeps the transaction (innodb_rollback_on_timeout is off by default).
 */
final class TransactionEnded
{
    private ?DatabaseException $cause = null;

    public function record(\Throwable $error): void
    {
        if ($this->cause === null && ($error instanceof DeadlockException || $error instanceof ConnectionLostException)) {
            $this->cause = $error;
        }
    }

    public function cause(): ?DatabaseException
    {
        return $this->cause;
    }

    /** Before a COMMIT or RELEASE: the original error, which runWithRetry() replays. */
    public function throwCause(): void
    {
        if ($this->cause !== null) {
            throw $this->cause;
        }
    }

    /** @throws TransactionAbortedException once the transaction has ended */
    public function refuseIfEnded(): void
    {
        if ($this->cause !== null) {
            throw TransactionAbortedException::after($this->cause);
        }
    }
}
