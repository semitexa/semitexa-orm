<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Persistence;

use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Core\Support\Row;
use Semitexa\Orm\Exception\ReplicatedTableWriteException;

/**
 * Refuses SQL that writes a #[Replicated] table outside the two paths that
 * keep replication whole: the ORM write engine, which captures every write in
 * its own transaction, and the replication applier (semitexa/ledger), which
 * merges changes from other nodes. Anything else — raw `UPDATE %s`, a query
 * builder, a seed upsert — would change the row on this node and never reach
 * the others.
 *
 * Checked in the adapters that actually run SQL, where the table name is the
 * real one: in the code most writes name their table through a variable, which
 * no static rule can follow.
 *
 * The replicated tables are registered at process start (server and console)
 * from discovery. Nothing registered, nothing refused: the check costs one
 * empty-array test on every statement.
 *
 * A registration belongs to the connection its resource declares
 * (#[Connection]), and each adapter checks against its own: a table of the
 * same name in another database is a different table, and writing it used to
 * be refused. Connections are told apart by name — two names pointed at one
 * database are two scopes to the guard.
 */
final class ReplicatedWriteGuard
{
    private const PERMIT_KEY = 'orm.replicated_write_permit';

    /** A table reference, optionally schema-qualified and quoted; group 1 is the table. */
    private const TABLE = '(?:[`"]?\w+[`"]?\.)?[`"]?(\w+)[`"]?';

    /** SQLite's conflict clause on INSERT / UPDATE. */
    private const CONFLICT = 'OR\s+(?:REPLACE|IGNORE|ABORT|FAIL|ROLLBACK)';

    /**
     * The write statements and where their target sits, modifiers included.
     * Multi-table forms (UPDATE a JOIN b) are judged by the first table.
     */
    private const TARGETS = [
        '/^(?:INSERT|REPLACE)(?:\s+(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE|' . self::CONFLICT . '))*(?:\s+INTO)?\s+' . self::TABLE . '/i',
        '/^UPDATE(?:\s+(?:LOW_PRIORITY|IGNORE|' . self::CONFLICT . '))*\s+' . self::TABLE . '/i',
        '/^DELETE(?:\s+(?:LOW_PRIORITY|QUICK|IGNORE))*\s+FROM\s+' . self::TABLE . '/i',
        '/^TRUNCATE(?:\s+TABLE)?\s+' . self::TABLE . '/i',
    ];

    /** A write verb followed by whitespace: REPLACE( is a string function, not a write. */
    private const WRITE_VERB = '/^(?:INSERT|REPLACE|UPDATE|DELETE|TRUNCATE)\s/i';

    public const DEFAULT_CONNECTION = 'default';

    /** @var array<string, array<string, true>> connection name => lower-cased table name => true */
    #[WorkerState('The #[Replicated] tables of this process, registered once at start from discovery; never request data.')]
    private static array $tables = [];

    public static function register(string $table, string $connection = self::DEFAULT_CONNECTION): void
    {
        self::$tables[$connection][strtolower($table)] = true;
    }

    /** @return list<string> the tables registered on $connection */
    public static function registered(string $connection = self::DEFAULT_CONNECTION): array
    {
        return array_keys(self::$tables[$connection] ?? []);
    }

    /** Forget every registration (tests). */
    public static function reset(): void
    {
        self::$tables = [];
    }

    /**
     * Run $write with replicated tables writable — for the write engine and the
     * replication applier only. Per coroutine, and nestable.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    public static function permit(callable $write): mixed
    {
        $depth = Row::asInt(CoroutineLocal::get(self::PERMIT_KEY, 0));
        CoroutineLocal::set(self::PERMIT_KEY, $depth + 1);
        try {
            return $write();
        } finally {
            CoroutineLocal::set(self::PERMIT_KEY, $depth);
        }
    }

    /**
     * @param string $connection the connection $sql runs on
     * @throws ReplicatedTableWriteException when $sql writes a table replicated on $connection outside permit()
     */
    public static function check(string $sql, string $connection = self::DEFAULT_CONNECTION): void
    {
        if (self::$tables === []) {
            return;
        }

        $tables = self::$tables[$connection] ?? [];
        if ($tables === []) {
            return;
        }

        $table = self::writtenTable($sql, $tables);
        if ($table === null || Row::asInt(CoroutineLocal::get(self::PERMIT_KEY, 0)) > 0) {
            return;
        }

        throw ReplicatedTableWriteException::for($table, $sql);
    }

    /**
     * The registered table $sql writes, or null. A statement that writes but
     * whose target this parser cannot place (DELETE t FROM …, an unusual
     * dialect form) is judged conservatively: refused when it names any
     * registered table at all.
     *
     * @param array<string, true> $tables the tables replicated on this connection
     */
    private static function writtenTable(string $sql, array $tables): ?string
    {
        $statement = self::withoutLeadingComments($sql);

        // WITH …: judge the main statement after the CTE bodies, never a
        // word inside them (a CTE may call REPLACE() or alias `update`).
        if (preg_match('/^WITH\s/i', $statement) === 1) {
            $main = self::afterCtes($statement);
            if ($main === null) {
                // The CTE list could not be walked: refuse only a statement
                // that plainly writes and names a registered table.
                return preg_match('/\b(?:INSERT|REPLACE|UPDATE|DELETE)\s/i', $statement) === 1
                    ? self::mentionedTable($statement, $tables)
                    : null;
            }
            $statement = $main;
        }

        if (preg_match(self::WRITE_VERB, $statement) !== 1) {
            return null;
        }

        foreach (self::TARGETS as $pattern) {
            if (preg_match($pattern, $statement, $match) === 1) {
                return isset($tables[strtolower($match[1])]) ? $match[1] : null;
            }
        }

        return self::mentionedTable($statement, $tables);
    }

    /** @param array<string, true> $tables */
    private static function mentionedTable(string $statement, array $tables): ?string
    {
        foreach (array_keys($tables) as $table) {
            if (preg_match('/(?<![\w])[`"]?' . preg_quote($table, '/') . '[`"]?(?![\w])/i', $statement) === 1) {
                return $table;
            }
        }

        return null;
    }

    /** $sql without what stands before the statement it is: comments, and the CTEs of a WITH; '' when those cannot be walked. */
    public static function mainStatement(string $sql): string
    {
        $statement = self::withoutLeadingComments($sql);

        return preg_match('/^WITH\b/i', $statement) === 1 ? self::afterCtes($statement) ?? '' : $statement;
    }

    /**
     * The main statement of `WITH [RECURSIVE] name [(cols)] AS [[NOT] MATERIALIZED] (…) [, …] main`,
     * or null when the CTE list cannot be walked.
     */
    private static function afterCtes(string $statement): ?string
    {
        // Comments may sit between any two tokens; each step skips them.
        $rest = self::withoutLeadingComments(substr($statement, 4));
        if (preg_match('/^RECURSIVE\b/i', $rest) === 1) {
            $rest = self::withoutLeadingComments(substr($rest, 9));
        }

        while (true) {
            if (preg_match('/^(?:`[^`]+`|"[^"]+"|\w+)/', $rest, $name) !== 1) {
                return null;
            }
            $rest = self::withoutLeadingComments(substr($rest, strlen($name[0])));
            if (str_starts_with($rest, '(')) { // column list
                $rest = self::afterBalanced($rest);
                if ($rest === null) {
                    return null;
                }
            }
            if (preg_match('/^AS\b/i', $rest) !== 1) {
                return null;
            }
            $rest = self::withoutLeadingComments(substr($rest, 2));
            if (preg_match('/^(?:NOT\s+)?MATERIALIZED\b/i', $rest, $materialized) === 1) {
                $rest = self::withoutLeadingComments(substr($rest, strlen($materialized[0])));
            }
            if (!str_starts_with($rest, '(')) {
                return null;
            }
            $rest = self::afterBalanced($rest);
            if ($rest === null) {
                return null;
            }
            if (!str_starts_with($rest, ',')) {
                return $rest;
            }
            $rest = self::withoutLeadingComments(substr($rest, 1));
        }
    }

    /**
     * $sql starts with "("; the text after its matching ")", with leading
     * comments skipped, or null. Quotes and comments are stepped over, so a
     * parenthesis inside either never moves the depth.
     */
    private static function afterBalanced(string $sql): ?string
    {
        $depth = 0;
        $quote = null;
        for ($i = 0, $n = strlen($sql); $i < $n; $i++) {
            $c = $sql[$i];
            if ($quote !== null) {
                if ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                if ($end === false) {
                    return null;
                }
                $i = $end + 1;
                continue;
            }
            if (($c === '-' && ($sql[$i + 1] ?? '') === '-') || $c === '#') {
                $end = strpos($sql, "\n", $i);
                if ($end === false) {
                    return null;
                }
                $i = $end;
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')' && --$depth === 0) {
                return self::withoutLeadingComments(substr($sql, $i + 1));
            }
        }

        return null;
    }

    private static function withoutLeadingComments(string $sql): string
    {
        $rest = ltrim($sql);
        while (true) {
            if (str_starts_with($rest, '/*')) {
                $end = strpos($rest, '*/');
                $rest = $end === false ? '' : ltrim(substr($rest, $end + 2));
            } elseif (str_starts_with($rest, '--') || str_starts_with($rest, '#')) {
                $end = strpos($rest, "\n");
                $rest = $end === false ? '' : ltrim(substr($rest, $end + 1));
            } else {
                return $rest;
            }
        }
    }
}
