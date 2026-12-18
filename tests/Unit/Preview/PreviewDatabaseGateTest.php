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
        $this->now += PreviewDatabaseGate::RECHECK_SECONDS - 0.1;
        self::assertSame(PreviewDatabaseGate::UNREADABLE, $gate->state($ask), 'not "unbuilt" while cooling down');
        self::assertSame(1, $asked->count());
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

        self::assertSame(PreviewDatabaseGate::UNBUILT, $gate->state($outer), 'its own request still gets its own answer');
        self::assertSame(PreviewDatabaseGate::SERVED, $inner);
        self::assertSame(PreviewDatabaseGate::SERVED, $gate->state(static fn (): bool => false), 'the newer answer is held');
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
