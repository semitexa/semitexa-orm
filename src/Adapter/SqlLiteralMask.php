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
     *                    SQL: `"…"` is an identifier when it is a plain name
     *                    (anything else is masked: SQLite falls back to a
     *                    literal for a name no column has), `[…]` is an
     *                    identifier, and a backslash is text.
     *
     * Fail-closed where the text alone cannot tell: whether a MySQL backslash
     * escapes depends on the session's NO_BACKSLASH_ESCAPES, which the
     * statement does not say. A statement with a backslash is scanned both
     * ways; when the two readings put the literals in different places, only
     * the keyword and table of the part they agree on are kept.
     *
     * Known limit: SQLite also reads a double-quoted PLAIN name as a string
     * when no column has it (`WHERE k = "hunter2"`). That one is kept, since
     * it is also how every name in a SQLite statement is quoted; SQLite
     * documents the fallback as a misfeature, and the ORM never writes it.
     */
    public static function mask(string $sql, bool $mysql = false): string
    {
        if (!$mysql || !str_contains($sql, '\\')) {
            $masked = self::scan($sql, $mysql, $mysql, $closed);

            return $closed ? $masked : self::outline($masked);
        }

        $escaping = self::scan($sql, true, true, $escapingClosed);
        $literal = self::scan($sql, true, false, $literalClosed);
        if ($escaping === $literal && $escapingClosed && $literalClosed) {
            return $escaping;
        }

        $agreed = 0;
        $limit = min(strlen($escaping), strlen($literal));
        while ($agreed < $limit && $escaping[$agreed] === $literal[$agreed]) {
            $agreed++;
        }

        return self::outline(substr($escaping, 0, $agreed));
    }

    /**
     * The masked text, up to the open quote of a literal that never closes
     * ($closed false then).
     *
     * @param-out bool $closed
     */
    private static function scan(string $sql, bool $mysql, bool $backslashEscapes, ?bool &$closed = null): string
    {
        $closed = true;
        $out = '';
        $length = strlen($sql);
        $i = 0;

        while ($i < $length) {
            $c = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            // MySQL reads `--` as a comment only when whitespace (or the end)
            // follows: `1--'x'` is 1 minus a string, and the string is masked.
            if ($c === '-' && $next === '-' && (!$mysql || self::endsOrSpace($sql, $i + 2)) || $mysql && $c === '#') {
                $end = strpos($sql, "\n", $i);
                $end = $end === false ? $length : $end;
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
                continue;
            }

            // MySQL executes `/*! … */` and `/*+ … */`: their body is SQL and is
            // scanned like the rest; the markers themselves are copied.
            if ($mysql && $c === '/' && $next === '*' && in_array($sql[$i + 2] ?? '', ['!', '+'], true)) {
                $out .= substr($sql, $i, 3);
                $i += 3;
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
            $isIdentifier = $c === '`' || !$mysql && ($c === '"' || $c === '[');

            if (!$isLiteral && !$isIdentifier) {
                $out .= $c;
                $i++;
                continue;
            }

            $end = self::closingQuote($sql, $i, $isLiteral && $backslashEscapes);
            if ($end === null) {
                // The masked prefix only: an earlier, closed literal must not
                // be read back out of the raw text as the "table".
                $closed = false;

                return $out;
            }

            $token = substr($sql, $i, $end - $i + 1);
            // SQLite takes a double-quoted string as a literal when no column
            // has that name, so only a plain name is kept as an identifier.
            if ($isIdentifier && $c !== '`' && preg_match('/^["\[][A-Za-z_][A-Za-z0-9_]*["\]]$/', $token) !== 1) {
                $isLiteral = true;
            }

            $out .= $isLiteral ? "'?'" : $token;
            $i = $end + 1;
        }

        return $out;
    }

    private static function endsOrSpace(string $sql, int $at): bool
    {
        return $at >= strlen($sql) || ctype_space($sql[$at]) || ord($sql[$at]) < 32;
    }

    /**
     * Offset of the quote that closes the token opened at $start, or null when
     * the text ends first. A doubled quote is an escaped one, not the end.
     */
    private static function closingQuote(string $sql, int $start, bool $backslashEscapes): ?int
    {
        // A SQLite `[name]` closes on `]` and has no escape for it.
        $bracket = $sql[$start] === '[';
        $quote = $bracket ? ']' : $sql[$start];
        $length = strlen($sql);

        for ($i = $start + 1; $i < $length; $i++) {
            if ($backslashEscapes && $sql[$i] === '\\') {
                $i++;
                continue;
            }
            if ($sql[$i] !== $quote) {
                continue;
            }
            if (!$bracket && ($sql[$i + 1] ?? '') === $quote) {
                $i++;
                continue;
            }

            return $i;
        }

        return null;
    }

    /**
     * The statement keyword and the first table named in the already-masked
     * text before the open quote; nothing from the quote on.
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
