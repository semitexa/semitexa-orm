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
        $hooks = Runtime::getHookFlags();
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
            // run() leaves the hooks on, and by them a manager of a later test would take itself for a worker's.
            Runtime::enableCoroutine($hooks);
            Coroutine::set(['hook_flags' => $hooks ?: SWOOLE_HOOK_ALL]); // an explicit 0 would hold for every later run()
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }
}
