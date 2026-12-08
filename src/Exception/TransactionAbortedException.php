<?php

declare(strict_types=1);

namespace Semitexa\Orm\Exception;

/**
 * A statement asked for in a transaction the server has already ended: an
 * earlier statement of it was a deadlock victim or lost its connection, and
 * the callback caught that and went on. Run on, the statement would have
 * autocommitted outside the transaction. getPrevious() is that earlier error;
 * the transaction has to be rolled back and started again, which
 * TransactionManager::runWithRetry() does when the error reaches it.
 */
final class TransactionAbortedException extends DatabaseException
{
    public static function after(DatabaseException $cause): self
    {
        return new self(
            'The transaction was already ended by the server (' . $cause::class . ': ' . $cause->getMessage()
                . '); nothing more runs in it. Roll it back and start it again.',
            $cause->sqlState,
            $cause->driverCode,
            $cause,
        );
    }

    public function cause(): DatabaseException
    {
        $previous = $this->getPrevious();

        return $previous instanceof DatabaseException ? $previous : $this;
    }
}
