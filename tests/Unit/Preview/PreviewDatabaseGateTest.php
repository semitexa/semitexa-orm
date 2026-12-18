<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Preview;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\Preview\PreviewDatabaseGate;

/** A preview serves while its mark is there, asked at most every few seconds (tk-preview-seed-only-database). */
final class PreviewDatabaseGateTest extends TestCase
{
    private float $now = 100.0;

    #[Test]
    public function an_answer_is_held_for_the_interval_then_asked_again_either_way(): void
    {
        $gate = $this->gate();
        $asked = new \ArrayObject();
        $marked = false;
        $ask = static function () use ($asked, &$marked): bool {
            $asked->append(true);

            return $marked;
        };

        self::assertSame(PreviewDatabaseGate::UNBUILT, $gate->state($ask));
        $this->now += PreviewDatabaseGate::RECHECK_SECONDS - 0.1;
        self::assertSame(PreviewDatabaseGate::UNBUILT, $gate->state($ask));
        self::assertSame(1, $asked->count(), 'not asked again within the interval');

        $marked = true;
        $this->now += 0.1;
        self::assertSame(PreviewDatabaseGate::SERVED, $gate->state($ask));

        // Review, orm#156: a rebuild withdraws the mark; a worker that saw it stops serving.
        $marked = false;
        $this->now += PreviewDatabaseGate::RECHECK_SECONDS;
        self::assertSame(PreviewDatabaseGate::UNBUILT, $gate->state($ask));
        self::assertSame(3, $asked->count());
    }

    /** Review, orm#156: the interval after a failure counts from the failure, and says why. */
    #[Test]
    public function a_check_that_throws_holds_unreadable_from_its_failure(): void
    {
        $gate = $this->gate();
        $asked = new \ArrayObject();
        $ask = function () use ($asked): bool {
            $asked->append(true);
            $this->now += 6.0; // the check hung for six seconds before failing

            throw new \RuntimeException('connection refused');
        };

        self::assertSame(PreviewDatabaseGate::UNREADABLE, $gate->state($ask));
        $this->now += PreviewDatabaseGate::UNREADABLE_FOR_SECONDS - 0.1;
        self::assertSame(PreviewDatabaseGate::UNREADABLE, $gate->state($ask), 'not "unbuilt" while cooling down');
        self::assertSame(1, $asked->count(), 'held five seconds from the failure, past the 2.5 s refresh');
        $this->now += 0.1;
        $gate->state($ask);
        self::assertSame(2, $asked->count(), 'asked again once the cooldown ends');
    }

    /** Review, orm#156: a slow check that started earlier does not overwrite a newer answer. */
    #[Test]
    public function an_older_check_finishing_last_does_not_replace_a_newer_answer(): void
    {
        $gate = $this->gate();
        $inner = null;
        $outer = function () use ($gate, &$inner): bool {
            // While this check is suspended, the interval passes and another request checks.
            $this->now += PreviewDatabaseGate::RECHECK_SECONDS;
            $inner = $gate->state(static fn (): bool => true);

            return false;
        };

        self::assertSame(PreviewDatabaseGate::SERVED, $gate->state($outer), 'its own request takes the newer answer too');
        self::assertSame(PreviewDatabaseGate::SERVED, $inner);
        self::assertSame(PreviewDatabaseGate::SERVED, $gate->state(static fn (): bool => false), 'the newer answer is held');
    }

    /** Review, orm#156: an older positive read finishing after a newer refusal does not admit its request. */
    #[Test]
    public function an_older_positive_read_does_not_admit_past_a_newer_refusal(): void
    {
        $gate = $this->gate();
        $outer = function () use ($gate): bool {
            $this->now += PreviewDatabaseGate::RECHECK_SECONDS;
            $gate->state(static fn (): bool => false); // the mark was withdrawn meanwhile

            return true; // read before the withdrawal
        };

        self::assertSame(PreviewDatabaseGate::UNBUILT, $gate->state($outer));
    }

    /** Review, orm#156: a positive answer is not stretched by refreshes that are slow to land. */
    #[Test]
    public function a_positive_answer_expires_while_its_refresh_is_pending(): void
    {
        $gate = $this->gate();
        self::assertSame(PreviewDatabaseGate::SERVED, $gate->state(static fn (): bool => true)); // read at 100
        $meanwhile = [];
        $hanging = function () use ($gate, &$meanwhile): bool {
            $this->now += 0.5; // both refreshes still pending, the answer read at 100 is past its bound
            $meanwhile[] = $gate->state(static fn (): bool => true);

            return true;
        };
        $this->now += PreviewDatabaseGate::RECHECK_SECONDS; // 105: a refresh starts and hangs
        $first = function () use ($gate, $hanging, &$meanwhile): bool {
            $meanwhile[] = $gate->state(static fn (): bool => true); // within the bound: served
            $this->now += PreviewDatabaseGate::RECHECK_SECONDS; // 110: the next refresh starts, hangs too
            $gate->state($hanging);

            return true;
        };
        $gate->state($first);

        self::assertSame([PreviewDatabaseGate::SERVED, PreviewDatabaseGate::CHECKING], $meanwhile);
        self::assertSame(5.0, PreviewDatabaseGate::SERVED_FOR_SECONDS, 'a withdrawn mark is honoured within five seconds');
    }

    /** Review, orm#156: a newer check's success clears the cooldown an older one's failure set. */
    #[Test]
    public function a_newer_success_clears_an_older_failures_cooldown(): void
    {
        $gate = $this->gate();
        // Two checks in flight at once, as two coroutines of one worker: each waits inside its query.
        $older = new \Fiber(fn (): string => $gate->state(static function (): bool {
            \Fiber::suspend();

            throw new \RuntimeException('timeout');
        }));
        $newer = new \Fiber(fn (): string => $gate->state(static function (): bool {
            \Fiber::suspend();

            return true;
        }));
        $older->start();                                   // 100: the older check starts
        $this->now += PreviewDatabaseGate::RECHECK_SECONDS;
        $newer->start();                                   // 102.5: a newer one starts
        $this->now += 1.5;
        $older->resume();                                  // 104: the older fails
        $this->now += 0.5;
        $newer->resume();                                  // 104.5: the newer finds the mark
        self::assertSame(PreviewDatabaseGate::SERVED, $newer->getReturn());

        $this->now += 3.0;                                 // 107.5: the newer answer's refresh is due
        $asked = new \ArrayObject();
        $state = $gate->state(static function () use ($asked): bool {
            $asked->append(true);

            return true;
        });
        self::assertSame(1, $asked->count(), 'asked on time, not held by the older failure until 109');
        self::assertSame(PreviewDatabaseGate::SERVED, $state);
    }

    /** Review, orm#156: an older check's failure does not move the next check of a newer answer. */
    #[Test]
    public function an_older_failure_does_not_postpone_the_next_check(): void
    {
        $gate = $this->gate();
        $asked = new \ArrayObject();
        $older = function () use ($gate): bool {
            $this->now += PreviewDatabaseGate::RECHECK_SECONDS; // 105: a newer check runs
            $gate->state(static fn (): bool => true);
            $this->now += 4.0; // 109: the older one fails

            throw new \RuntimeException('timeout');
        };
        $gate->state($older);

        $this->now += 1.1; // 110.1: the newer answer's interval is over
        $gate->state(static function () use ($asked): bool {
            $asked->append(true);

            return false;
        });
        self::assertSame(1, $asked->count(), 'checked again on time');
    }

    #[Test]
    public function requests_before_the_first_answer_are_told_it_is_checking(): void
    {
        $gate = $this->gate();
        $meanwhile = null;
        $first = function () use ($gate, &$meanwhile): bool {
            $meanwhile = $gate->state(static fn (): bool => true);

            return true;
        };

        self::assertSame(PreviewDatabaseGate::SERVED, $gate->state($first));
        self::assertSame(PreviewDatabaseGate::CHECKING, $meanwhile);
    }

    private function gate(): PreviewDatabaseGate
    {
        return new PreviewDatabaseGate(fn (): float => $this->now);
    }
}
