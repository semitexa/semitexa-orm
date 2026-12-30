<?php

declare(strict_types=1);

namespace Semitexa\Orm\Adapter;

/**
 * Search and order of text on SQLite as MySQL has them ({@see UnicodeCi}): a search for `музей` finds
 * `Музей`, and `Є`, `І`, `Ї`, `Ґ` stand where the alphabet has them.
 *
 * Both are functions of the connection under names of their own, and nothing of them is in the file:
 * a collation or an index on a function would stop the sqlite3 shell and every other program. SQLite's
 * own LIKE stays what it is: a CHECK, a view or a partial index of an existing database may rest on it,
 * and an index made by one LIKE and read by another is corrupt. `=`, `IN`, `<`, `>`, `GROUP BY`,
 * `DISTINCT` and a unique index compare bytes, as they always did here.
 *
 * @internal {@see SqlDialect::textLike()} and {@see SqlDialect::textOrder()} write the calls
 */
final class SqliteText
{
    private const LIKE = 'semitexa_text_like';
    private const ORDER = 'semitexa_text_order';

    public static function register(\PDO $connection): void
    {
        if (!$connection instanceof \Pdo\Sqlite) {
            throw new \LogicException('Not a connection to SQLite made by PDO::connect(): ' . $connection::class);
        }
        // Now, not at the first row of a query: under Swoole a file read there lets another coroutine
        // run on this connection in the middle of a statement.
        UnicodeCi::load();
        $connection->createFunction(self::LIKE, self::like(...), 2, \Pdo\Sqlite::DETERMINISTIC);
        $connection->createFunction(self::LIKE, self::like(...), 3, \Pdo\Sqlite::DETERMINISTIC);
        $connection->createFunction(self::ORDER, self::order(...), 1, \Pdo\Sqlite::DETERMINISTIC);
    }

    /** What to sort by instead of $expression, a text column or a placeholder of its value. */
    public static function ordered(string $expression): string
    {
        return self::ORDER . "({$expression})";
    }

    /** The condition `$column LIKE $pattern ESCAPE $escape`. */
    public static function liked(string $column, string $pattern, string $escape): string
    {
        return match (true) {
            $escape === '' => self::LIKE . "({$column}, {$pattern})",
            preg_match('/\A[!-&(-~]\z/', $escape) === 1 => self::LIKE . "({$column}, {$pattern}, '{$escape}')",
            default => throw new \InvalidArgumentException('The escape character of a LIKE is one printable ASCII character and no quote.'),
        };
    }

    private static function like(mixed $text, mixed $pattern, string $escape = ''): ?int
    {
        return $text === null || $pattern === null ? null : (int) UnicodeCi::like(self::text($pattern), self::text($text), $escape);
    }

    private static function order(mixed $value): mixed
    {
        return is_string($value) ? UnicodeCi::key($value) : $value;
    }

    /** A number as SQLite writes it: 1.0, where PHP writes 1. */
    private static function text(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';

        return is_float($value) && ctype_digit(ltrim($text, '-')) ? $text . '.0' : $text;
    }
}
