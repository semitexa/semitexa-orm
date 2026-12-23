<?php

declare(strict_types=1);

namespace Semitexa\Orm\Adapter;

/**
 * An adapter whose own writes wait while another coroutine has a transaction open. The
 * TransactionManager takes the same turn for a transaction and runs it on transactionPdo(), so a
 * statement made outside it neither joins it nor reads what it has not committed.
 */
interface TakesTurnsToWriteInterface extends HoldsOneConnectionInterface
{
    public function writeTurn(): CoroutineTurn;

    public function transactionPdo(): \PDO;
}
