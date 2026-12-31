<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Support;

use Swoole\Coroutine;
use Swoole\Runtime;

/**
 * Runs a part of a test as a worker runs a request: in a coroutine, its connections hooked.
 */
trait RunsAsAWorker
{
    /** What fails in there fails the test, not the process. */
    private function inAWorker(\Closure $does): void
    {
        $option = self::hookOption();
        $failure = null;
        try {
            Coroutine\run(static function () use ($does, &$failure): void {
                try {
                    $does();
                } catch (\Throwable $e) {
                    $failure = $e;
                }
            });
        } finally {
            self::unhook($option);
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /** What the next run() hooks with: null where nobody has said, and then it hooks all. */
    private static function hookOption(): ?int
    {
        $option = (Coroutine::getOptions() ?? [])['hook_flags'] ?? null;

        return is_int($option) ? $option : null;
    }

    /**
     * No hooks outside a coroutine, and the option as it was found. getHookFlags() tells of the option and not of what is
     * hooked: run() leaves all of them in it, and by that a manager of a later test would take itself for a worker's.
     */
    private static function unhook(?int $option): void
    {
        Runtime::enableCoroutine(0);
        Coroutine::set(['hook_flags' => $option]);
    }
}
