<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\Uuid7;

/** Stores read rows back in the order of their ids: an answer written within a millisecond of its question was shown before it. */
final class Uuid7Test extends TestCase
{
    private int $newest = 0;

    protected function setUp(): void
    {
        $this->newest = self::newest();
    }

    protected function tearDown(): void
    {
        self::newest($this->newest);
    }

    #[Test]
    public function an_id_is_a_uuid_of_version_7_with_the_time_it_was_made(): void
    {
        self::newest((time() - 3600) * 1000 * 4096); // the one before was made an hour ago
        $before = microtime(true);
        $id = Uuid7::generate();
        $after = microtime(true);

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $id);
        $made = self::milliseconds($id) * 4096 + (int) hexdec(substr($id, 15, 3)); // 4 of these are a microsecond
        self::assertGreaterThanOrEqual((int) ($before * 4_096_000) - 4, $made);
        self::assertLessThanOrEqual((int) ($after * 4_096_000) + 4, $made);
        self::assertSame($id, Uuid7::fromBytes(Uuid7::toBytes($id)));
    }

    #[Test]
    public function each_id_of_a_process_is_greater_than_the_one_before_it(): void
    {
        $ids = $this->ids(100_000);

        self::assertSame([100_000, true], [count(array_unique($ids)), self::sorted($ids) === $ids]);
        self::assertSame(100_000, count(array_unique(array_map(static fn (string $id): string => substr($id, 19), $ids))), 'the rest is random');
    }

    #[Test]
    public function a_clock_that_stands_still_or_steps_back_changes_nothing_of_the_order(): void
    {
        $ahead = (time() + 3600) * 1000;
        self::newest($ahead * 4096 + 4094); // as if the clock had said so a moment ago

        $ids = $this->ids(5_000);

        self::assertSame([5_000, true], [count(array_unique($ids)), self::sorted($ids) === $ids]);
        self::assertSame([$ahead, 'fff'], [self::milliseconds($ids[0]), substr($ids[0], 15, 3)]);
        self::assertSame([$ahead + 1, '000'], [self::milliseconds($ids[1]), substr($ids[1], 15, 3)], 'the millisecond that is full gives way to the next');
    }

    /** A page and a job, or two workers: their ids follow the clock below the millisecond as well. */
    #[Test]
    public function ids_of_two_processes_are_in_the_order_of_the_clock(): void
    {
        $ids = [];
        for ($i = 0; $i < 200; $i++) {
            self::newest(0); // another process, which made none yet
            $ids[] = Uuid7::generate();
            usleep(20);
        }

        self::assertSame([200, true], [count(array_unique($ids)), self::sorted($ids) === $ids]);
    }

    /** @return list<string> */
    private function ids(int $count): array
    {
        $ids = [];
        while (count($ids) < $count) {
            $ids[] = Uuid7::generate();
        }

        return $ids;
    }

    /**
     * @param list<string> $ids
     * @return list<string> as a store orders them: by their bytes
     */
    private static function sorted(array $ids): array
    {
        usort($ids, static fn (string $a, string $b): int => strcmp(Uuid7::toBytes($a), Uuid7::toBytes($b)));

        return $ids;
    }

    private static function milliseconds(string $id): int
    {
        return (int) hexdec(str_replace('-', '', substr($id, 0, 13)));
    }

    private static function newest(?int $set = null): int
    {
        $newest = new \ReflectionProperty(Uuid7::class, 'newest');
        $was = $newest->getValue();
        if ($set !== null) {
            $newest->setValue(null, $set);
        }

        return is_int($was) ? $was : 0;
    }
}
