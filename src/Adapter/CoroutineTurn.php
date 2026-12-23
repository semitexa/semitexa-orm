<?php

declare(strict_types=1);

namespace Semitexa\Orm\Adapter;

use Semitexa\Orm\Exception\TransactionLockTimeoutException;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

/**
 * Whose turn it is to write, among the coroutines of one worker that share a held connection.
 * Outside a coroutine nothing can interleave: every call is a no-op.
 *
 * The wait is bounded, like ConnectionPool's: a coroutine parked for good answers no request and
 * says nothing about what it waits for. What usually exhausts it is a write from a coroutine
 * started INSIDE a transaction that waits for it, which no amount of waiting resolves.
 *
 * @internal
 */
final class CoroutineTurn
{
    private const TIMEOUT_SECONDS = 10.0;

    private ?Channel $token = null;

    private int $holder = 0;

    public function __construct(
        private readonly string $connectionName,
        private readonly float $timeoutSeconds = self::TIMEOUT_SECONDS,
    ) {}

    public function take(): void
    {
        $cid = self::coroutine();
        if ($cid === 0) {
            return;
        }
        if ($this->isMine()) {
            throw new \LogicException(sprintf(
                'This coroutine already has a transaction open on connection "%s", begun with a BEGIN of its own: end that one first.',
                $this->connectionName,
            ));
        }
        // Neither the constructor nor this push yields: two coroutines cannot both make it.
        if ($this->token === null) {
            $this->token = new Channel(1);
            $this->token->push(true);
        }
        if ($this->token->pop($this->timeoutSeconds) === false) {
            throw new TransactionLockTimeoutException(sprintf(
                'Timed out after %.1fs waiting for the SQLite transaction lock on connection "%s". '
                . 'SQLite takes one writer at a time, so the writes and transactions of a worker are serialised; '
                . 'one made in a coroutine spawned inside another transaction waits '
                . 'for a lock its own caller holds and can never obtain it.',
                $this->timeoutSeconds,
                $this->connectionName,
            ));
        }
        $this->holder = $cid;
    }

    public function give(): void
    {
        if ($this->isMine()) {
            $this->holder = 0;
            $this->token?->push(true);
        }
    }

    /** Give it back whoever has it: what it was kept for is over. */
    public function end(): void
    {
        if ($this->holder !== 0) {
            $this->holder = 0;
            $this->token?->push(true);
        }
    }

    /** Whether another coroutine has the turn. */
    public function isAnothers(): bool
    {
        return $this->holder !== 0 && $this->holder !== self::coroutine();
    }

    /** Whether this coroutine has the turn. */
    public function isMine(): bool
    {
        return $this->holder !== 0 && $this->holder === self::coroutine();
    }

    private static function coroutine(): int
    {
        $cid = class_exists(Coroutine::class, false) ? Coroutine::getCid() : 0;

        return is_int($cid) && $cid > 0 ? $cid : 0;
    }
}
