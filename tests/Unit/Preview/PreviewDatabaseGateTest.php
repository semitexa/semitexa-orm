<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Preview;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\Preview\PreviewDatabaseGate;

/** A preview serves once its mark is seen, and asks again for a missing one only now and then (tk-preview-seed-only-database). */
final class PreviewDatabaseGateTest extends TestCase
{
    #[Test]
    public function a_missing_mark_is_asked_again_only_after_the_recheck_interval(): void
    {
        $gate = new PreviewDatabaseGate();
        $asked = new \ArrayObject();
        $marked = false;
        $ask = static function () use ($asked, &$marked): bool {
            $asked->append(true);

            return $marked;
        };

        self::assertFalse($gate->admits($ask, 100.0));
        self::assertFalse($gate->admits($ask, 100.0 + PreviewDatabaseGate::RECHECK_SECONDS - 0.1));
        self::assertSame(1, $asked->count(), 'not asked again within the interval');

        $marked = true;
        self::assertTrue($gate->admits($ask, 100.0 + PreviewDatabaseGate::RECHECK_SECONDS));
        self::assertTrue($gate->admits($ask, 1000.0));
        self::assertSame(2, $asked->count(), 'a seen mark is not asked for again');
    }

    #[Test]
    public function a_database_that_throws_is_not_asked_on_every_request(): void
    {
        $gate = new PreviewDatabaseGate();
        $asked = new \ArrayObject();
        $ask = static function () use ($asked): bool {
            $asked->append(true);

            throw new \RuntimeException('connection refused');
        };

        try {
            $gate->admits($ask, 100.0);
            self::fail('the failure reaches the caller');
        } catch (\RuntimeException $e) {
            self::assertSame('connection refused', $e->getMessage());
        }
        self::assertFalse($gate->admits($ask, 101.0));
        self::assertSame(1, $asked->count());
    }
}
