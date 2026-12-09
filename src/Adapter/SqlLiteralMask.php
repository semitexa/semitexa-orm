<?php

declare(strict_types=1);

namespace Semitexa\Orm\Adapter;

/**
 * The SQL text a developer tool may keep: every quoted string literal replaced
 * by `'?'`.
 *
 * Bindings already travel apart from the statement and get redacted on their
 * own path. A value written INTO the text (a raw fragment, a hand-built
 * statement) does not, so without this a token in `WHERE api_key = 'sk-…'`
 * reached traces and the slow-query log verbatim.
 *
 * A scanner rather than a regex because the boundaries need state: a quote
 * inside a comment or a quoted identifier opens nothing, and a doubled quote
 * (`'it''s'`) or, in MySQL, a backslash-escaped one stays inside its literal.
 * Numbers stay (they are what makes a slow query readable, and a secret is a
 * string), placeholders stay, comments are copied as they are.
 *
 * The mask is `'?'`, still a quoted literal, not a bare `?`: a tool that pairs
 * positional placeholders with their bindings (dev's QueryBindingRedactor)
 * counts `?` outside quotes, and a bare one would shift every binding after it
 * onto the wrong column.
 *
 * Text the scanner cannot finish (a literal never closed) is not guessed at: it
 * is reduced to its statement keyword and first table, since whatever follows
 * the open quote may be the secret itself.
 */
final class SqlLiteralMask
{
    /**
     * @param bool $mysql MySQL quoting: `"…"` is a string literal (ANSI_QUOTES
     *                    off, the server default) and a backslash escapes the
     *                    next character inside a literal. Otherwise standard
     *                    SQL: `"…"` is an identifier and a backslash is text.
     */
    public static function mask(string $sql, bool $mysql = false): string
    {
        $out = '';
        $length = strlen($sql);
        $i = 0;

        while ($i < $length) {
            $c = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($c === '-' && $next === '-' || $mysql && $c === '#') {
                $end = strpos($sql, "\n", $i);
                $end = $end === false ? $length : $end;
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
                continue;
            }

            if ($c === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
                continue;
            }

            $isLiteral = $c === "'" || $mysql && $c === '"';
            $isIdentifier = $c === '`' || !$mysql && $c === '"';

            if (!$isLiteral && !$isIdentifier) {
                $out .= $c;
                $i++;
                continue;
            }

            $end = self::closingQuote($sql, $i, $isLiteral && $mysql);
            if ($end === null) {
                return self::outline(substr($sql, 0, $i));
            }

            $out .= $isLiteral ? "'?'" : substr($sql, $i, $end - $i + 1);
            $i = $end + 1;
        }

        return $out;
    }

    /**
     * Offset of the quote that closes the token opened at $start, or null when
     * the text ends first. A doubled quote is an escaped one, not the end.
     */
    private static function closingQuote(string $sql, int $start, bool $backslashEscapes): ?int
    {
        $quote = $sql[$start];
        $length = strlen($sql);

        for ($i = $start + 1; $i < $length; $i++) {
            if ($backslashEscapes && $sql[$i] === '\\') {
                $i++;
                continue;
            }
            if ($sql[$i] !== $quote) {
                continue;
            }
            if (($sql[$i + 1] ?? '') === $quote) {
                $i++;
                continue;
            }

            return $i;
        }

        return null;
    }

    /**
     * The statement keyword and the first table named before the open quote;
     * nothing from the quote on.
     */
    private static function outline(string $sql): string
    {
        $keyword = preg_match('/^\s*([A-Za-z]+)/', $sql, $m) === 1 ? strtoupper($m[1]) : 'SQL';
        $table = preg_match('/\b(?:FROM|INTO|UPDATE|JOIN|TABLE)\s+([`"]?[A-Za-z_][A-Za-z0-9_.$]*[`"]?)/i', $sql, $t) === 1
            ? ' ' . $t[1]
            : '';

        return $keyword . $table . ' /* not shown: a quoted literal is not closed */';
    }
}
