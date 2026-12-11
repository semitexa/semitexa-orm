<?php

declare(strict_types=1);

namespace Semitexa\Orm\Query;

/**
 * A LIKE pattern built from a literal term: `%`, `_` and the escape character
 * in the term match only themselves. ResourceModelQuery's whereLike(),
 * whereNotLike() and whereAnyLike() take one and add `ESCAPE '!'`.
 *
 * The term used to be escaped with a backslash and sent with no ESCAPE clause.
 * MySQL reads a backslash as LIKE's escape by default, SQLite has no default
 * escape at all: on SQLite a search for "50%" matched nothing. `!` is the same
 * single character on every database and in every sql_mode (a backslash in an
 * SQL string literal is not, under MySQL's NO_BACKSLASH_ESCAPES).
 *
 * @api
 */
final class LikePattern
{
    public const ESCAPE = '!';

    private function __construct(public readonly string $pattern)
    {
    }

    /** Matches a value that holds $term anywhere. */
    public static function contains(string $term): self
    {
        return new self('%' . self::escape($term) . '%');
    }

    /** Matches a value that begins with $term. */
    public static function startsWith(string $term): self
    {
        return new self(self::escape($term) . '%');
    }

    /** Matches a value that ends with $term. */
    public static function endsWith(string $term): self
    {
        return new self('%' . self::escape($term));
    }

    private static function escape(string $term): string
    {
        return strtr($term, [self::ESCAPE => self::ESCAPE . self::ESCAPE, '%' => self::ESCAPE . '%', '_' => self::ESCAPE . '_']);
    }
}
