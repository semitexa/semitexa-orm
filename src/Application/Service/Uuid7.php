<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service;

use Semitexa\Core\Attribute\WorkerState;

final class Uuid7
{
    #[WorkerState('The time of the newest id made in this process, milliseconds times 4096: it only grows, and says nothing of a request.')]
    private static int $newest = 0;

    /**
     * Generate UUID v7 (RFC 9562): 48-bit unix_ts_ms + 4-bit version + 12 bits of the fraction of that millisecond + 2-bit variant + 62 random bits.
     * Returns canonical string: "0192d4e0-7b3a-7xxx-xxxx-xxxxxxxxxxxx"
     *
     * Rows are read back in the order of their ids, so each id is greater than the one made before it in this process: within
     * one millisecond too, and when the clock stands still or steps back (section 6.2). Two processes agree as far as their clocks do,
     * and not while one whose clock was set back goes on from its last id: rows that need one order across them need a column for it.
     */
    public static function generate(): string
    {
        [$fraction, $seconds] = explode(' ', microtime());
        $micros = (int) substr($fraction, 2, 6);
        $now = ((int) $seconds * 1000 + intdiv($micros, 1000)) * 4096 + intdiv($micros % 1000 * 4096, 1000);
        self::$newest = max($now, self::$newest + 1);
        $time = str_pad(dechex(self::$newest), 15, '0', STR_PAD_LEFT);

        $rand = random_bytes(8);
        // variant: the top 2 bits of rand_b are 10
        $rand[0] = chr((ord($rand[0]) & 0x3f) | 0x80);
        $randHex = bin2hex($rand);

        // Format: tttttttt-tttt-7fff-Rbbb-bbbbbbbbbbbb
        return sprintf(
            '%s-%s-7%s-%s-%s',
            substr($time, 0, 8),
            substr($time, 8, 4),
            substr($time, 12, 3),
            substr($randHex, 0, 4),
            substr($randHex, 4, 12),
        );
    }

    /**
     * Canonical UUID string → 16-byte binary.
     */
    public static function toBytes(string $uuid): string
    {
        $hex = str_replace('-', '', $uuid);

        if (strlen($hex) !== 32) {
            throw new \InvalidArgumentException("Invalid UUID string: '{$uuid}'");
        }

        return hex2bin($hex);
    }

    /**
     * 16-byte binary → canonical UUID string.
     */
    public static function fromBytes(string $bytes): string
    {
        if (strlen($bytes) !== 16) {
            throw new \InvalidArgumentException('Expected 16 bytes, got ' . strlen($bytes));
        }

        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }
}
