<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Sync;

use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Application\Service\Hydration\ResourceModelHydrator;
use Semitexa\Orm\Domain\Model\ResourceMetadata;

class SmartUpsert
{
    /**
     * Columns an update leaves as they are: a re-seed set created_at to the
     * moment of the re-seed, so every seeded row looked created today.
     */
    private const KEPT_ON_UPDATE = ['created_at'];

    /** Seed rows per guard query: an OR of each is one expression term (SQLite: at most 1000 deep). */
    private const GUARD_CHUNK = 200;

    private ResourceModelHydrator $hydrator;

    public function __construct(
        private readonly DatabaseAdapterInterface $adapter,
        ?ResourceModelHydrator $hydrator = null,
    ) {
        // The one shared dehydration implementation (memoized per-class plan) —
        // this file was the last consumer of the deleted legacy Hydrator.
        $this->hydrator = $hydrator ?? new ResourceModelHydrator();
    }

    /**
     * Upsert a batch of Resource instances by PK using INSERT … ON DUPLICATE KEY UPDATE
     * (SQLite: INSERT … ON CONFLICT DO UPDATE).
     *
     * A single atomic query per batch — eliminates the SELECT → INSERT race condition
     * where two concurrent processes both see "no row" and both attempt INSERT,
     * causing a duplicate key error. MySQL's ON DUPLICATE KEY UPDATE handles the
     * conflict atomically at the engine level.
     *
     * Returns counts based on MySQL's affected-rows convention:
     *   - 1 affected row  = INSERT (new row)
     *   - 2 affected rows = UPDATE (existing row changed)
     *   - 0 affected rows = no change (existing row identical)
     *
     * @param object[] $resources Resource instances (same class)
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    public function upsert(array $resources): array
    {
        if ($resources === []) {
            return ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        }

        $resourceClass = $resources[0]::class;
        $meta          = ResourceMetadata::for($resourceClass);
        $tableName     = $meta->getTableName();
        $pkColumn      = $meta->getPkColumn();

        // Dehydrate all resources; skip any without a PK value.
        $rows = [];
        foreach ($resources as $resource) {
            $data    = $this->hydrator->dehydrate($resource);
            $pkValue = $data[$pkColumn] ?? null;
            if ($pkValue === null) {
                continue;
            }
            $rows[] = $data;
        }

        if ($rows === []) {
            return ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        }

        $sqlite = DialectResolver::for($this->adapter)->upsertsWithOnConflict();
        $this->refuseOverwriteThroughAnotherUniqueKey(
            $resourceClass,
            $tableName,
            $pkColumn,
            $rows,
            $sqlite ? SqlIdentifier::DOUBLE_QUOTE : SqlIdentifier::BACKTICK,
        );

        if ($sqlite) {
            return $this->batchUpsertSqlite($tableName, $pkColumn, $rows);
        }

        return $this->batchUpsert($tableName, $pkColumn, $rows);
    }

    /**
     * Execute INSERT … ON DUPLICATE KEY UPDATE for all rows in one query.
     *
     * MySQL affected-rows semantics:
     *   1 = row was inserted
     *   2 = row existed and was updated
     *   0 = row existed and was identical (no change)
     * — read together with how many of the keys existed before (countExisting).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    private function batchUpsert(string $table, string $pkColumn, array $rows): array
    {
        $columns   = array_keys($rows[0]);
        $colList   = implode(', ', SqlIdentifier::quoteAll($columns));
        $valueSets = [];
        $params    = [];

        foreach ($rows as $i => $row) {
            $placeholders = [];
            foreach ($columns as $col) {
                $key            = "r{$i}_{$col}";
                $placeholders[] = ":{$key}";
                $params[$key]   = $row[$col] ?? null;
            }
            $valueSets[] = '(' . implode(', ', $placeholders) . ')';
        }

        // Build ON DUPLICATE KEY UPDATE for every non-PK column but KEPT_ON_UPDATE.
        $updateClauses = [];
        foreach ($columns as $col) {
            if ($col !== $pkColumn && !in_array($col, self::KEPT_ON_UPDATE, true)) {
                $quoted = SqlIdentifier::quote($col);
                $updateClauses[] = "{$quoted} = VALUES({$quoted})";
            }
        }
        // Every non-key column kept: an update that names the key changes nothing.
        if ($updateClauses === []) {
            $quoted = SqlIdentifier::quote($pkColumn);
            $updateClauses[] = "{$quoted} = {$quoted}";
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES %s ON DUPLICATE KEY UPDATE %s',
            SqlIdentifier::quote($table),
            $colList,
            implode(', ', $valueSets),
            implode(', ', $updateClauses),
        );

        // Which rows exist BEFORE the write. MySQL reports +1 for an inserted
        // row, +2 for an updated one and 0 for one left identical: the affected
        // count alone has three unknowns and two equations, and read alone it
        // reported a single changed row as two inserts. With the existing rows
        // known it is exact: inserted = distinct keys - existing, updated from
        // the rest. Distinct, not total: a batch that repeats a key inserts it
        // once and updates it with each repeat (+1, then +2 per repeat).
        // Exact for conflicts on the PRIMARY KEY, which is what seeding upserts
        // on: a row that would collide on ANOTHER unique key was refused before
        // this ({@see refuseOverwriteThroughAnotherUniqueKey()}). And exact only when upserts into one table do not overlap: two that
        // both count a key as absent before either writes report two inserts.
        $distinctKeys = array_values(array_unique(
            array_map(static fn (array $row): mixed => $row[$pkColumn], $rows),
            SORT_STRING,
        ));
        $existing = $this->countExisting($table, $pkColumn, $distinctKeys);

        $result = $this->adapter->execute($sql, $params);

        $total     = count($rows);
        $inserted  = max(0, count($distinctKeys) - $existing);
        $updated   = max(0, intdiv($result->rowCount - $inserted, 2));
        $unchanged = max(0, $total - $inserted - $updated);

        return ['inserted' => $inserted, 'updated' => $updated, 'unchanged' => $unchanged];
    }

    /**
     * SQLite has no ON DUPLICATE KEY UPDATE: orm:seed failed there on the syntax.
     *
     * ON CONFLICT(pk) DO UPDATE counts every touched row as one change, an
     * identical one too, so the update carries a WHERE that skips a row whose
     * values are all the same: then the changes are exactly inserted + updated.
     * A batch that repeats a key inserts it once and updates it with each
     * repeat that differs, as on MySQL. A new key that collides on ANOTHER
     * unique column is refused before the write, as on MySQL; one
     * batch holds at most 32766 placeholders (rows × columns), not 65535.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    private function batchUpsertSqlite(string $table, string $pkColumn, array $rows): array
    {
        $q         = SqlIdentifier::DOUBLE_QUOTE;
        $columns   = array_keys($rows[0]);
        $valueSets = [];
        $params    = [];

        foreach ($rows as $i => $row) {
            $placeholders = [];
            foreach ($columns as $col) {
                $key            = "r{$i}_{$col}";
                $placeholders[] = ":{$key}";
                $params[$key]   = $row[$col] ?? null;
            }
            $valueSets[] = '(' . implode(', ', $placeholders) . ')';
        }

        $set     = [];
        $differs = [];
        foreach ($columns as $col) {
            if ($col !== $pkColumn && !in_array($col, self::KEPT_ON_UPDATE, true)) {
                $quoted    = SqlIdentifier::quote($col, $q);
                $set[]     = "{$quoted} = excluded.{$quoted}";
                $differs[] = "{$quoted} IS NOT excluded.{$quoted}";
            }
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES %s ON CONFLICT(%s) %s',
            SqlIdentifier::quote($table, $q),
            implode(', ', SqlIdentifier::quoteAll($columns, $q)),
            implode(', ', $valueSets),
            SqlIdentifier::quote($pkColumn, $q),
            // Nothing to update when the key and KEPT_ON_UPDATE are all there is.
            $set === [] ? 'DO NOTHING' : 'DO UPDATE SET ' . implode(', ', $set) . ' WHERE ' . implode(' OR ', $differs),
        );

        $distinctKeys = array_values(array_unique(
            array_map(static fn (array $row): mixed => $row[$pkColumn], $rows),
            SORT_STRING,
        ));
        $existing = $this->countExisting($table, $pkColumn, $distinctKeys, $q);

        $result = $this->adapter->execute($sql, $params);

        $total     = count($rows);
        $inserted  = max(0, count($distinctKeys) - $existing);
        $updated   = max(0, $result->rowCount - $inserted);
        $unchanged = max(0, $total - $inserted - $updated);

        return ['inserted' => $inserted, 'updated' => $updated, 'unchanged' => $unchanged];
    }

    /**
     * MySQL's ON DUPLICATE KEY UPDATE fires on ANY unique key. A seed row whose
     * primary key is new but whose unique code an existing row already holds
     * therefore updates THAT row: a user's row (7, 'ADMIN', 'user-made') became
     * (7, 'ADMIN', 'seed'), with no error and counted as an insert. SQLite's
     * ON CONFLICT(pk) throws on the same batch instead.
     *
     * So before either write: for every #[Index(unique: true)] the model
     * declares, find existing rows that hold a seed row's values under another
     * primary key, and refuse the whole batch naming them. Nothing is written,
     * on either database, and the message is the same.
     *
     * A check, not a lock: a row another writer inserts between this check and
     * the write is still overwritten on MySQL, as it was before the check.
     *
     * @param class-string $resourceClass
     * @param array<int, array<string, mixed>> $rows
     */
    private function refuseOverwriteThroughAnotherUniqueKey(string $resourceClass, string $table, string $pkColumn, array $rows, string $quoteChar): void
    {
        foreach ((new \ReflectionClass($resourceClass))->getAttributes(Index::class) as $attribute) {
            $index = $attribute->newInstance();
            $columns = array_values(array_filter($index->columns, is_string(...)));
            if (!$index->unique || $columns === [] || count($columns) !== count($index->columns) || $columns === [$pkColumn]) {
                continue;
            }

            // The database decides both questions, under its own collations:
            // does a row hold these values ('admin' finds 'ADMIN' on a
            // case-insensitive column), and is it another row than the seed's
            // own ('U7' is 'u7' on a case-insensitive key). So every match it
            // returns is a row the write would overwrite (review, orm#135).
            // In chunks: SQLite refuses an expression deeper than 1000 terms.
            foreach (array_chunk($rows, self::GUARD_CHUNK) as $chunk) {
                $where = [];
                $params = [];
                foreach ($chunk as $i => $row) {
                    $match = [];
                    $bound = [];
                    foreach ($columns as $j => $column) {
                        $value = $row[$column] ?? null;
                        if ($value === null) {
                            // A unique index lets NULLs repeat: this row cannot
                            // collide on it, and binds nothing (PDO refuses an unused one).
                            continue 2;
                        }
                        $match[] = SqlIdentifier::quote($column, $quoteChar) . " = :u{$i}_{$j}";
                        $bound["u{$i}_{$j}"] = $value;
                    }
                    $match[] = SqlIdentifier::quote($pkColumn, $quoteChar) . " <> :p{$i}";
                    $bound["p{$i}"] = $row[$pkColumn];
                    $where[] = '(' . implode(' AND ', $match) . ')';
                    $params += $bound;
                }
                if ($where === []) {
                    continue;
                }

                $found = $this->adapter->execute(sprintf(
                    'SELECT %s FROM %s WHERE %s LIMIT 1',
                    implode(', ', SqlIdentifier::quoteAll(array_values(array_unique([$pkColumn, ...$columns])), $quoteChar)),
                    SqlIdentifier::quote($table, $quoteChar),
                    implode(' OR ', $where),
                ), $params)->rows[0] ?? null;
                if ($found === null) {
                    continue;
                }

                // To name it: the seed row the database pairs with that row,
                // under the same rules as the check ('U7' is not 'u7' on a
                // case-sensitive key). Asked one row at a time, on this error
                // path only (review, orm#135).
                $row = $chunk[0];
                foreach ($chunk as $candidate) {
                    $match = [SqlIdentifier::quote($pkColumn, $quoteChar) . ' = :found', SqlIdentifier::quote($pkColumn, $quoteChar) . ' <> :own'];
                    $bound = ['found' => $found[$pkColumn] ?? null, 'own' => $candidate[$pkColumn]];
                    foreach ($columns as $j => $column) {
                        if (($candidate[$column] ?? null) === null) {
                            continue 2;
                        }
                        $match[] = SqlIdentifier::quote($column, $quoteChar) . " = :c{$j}";
                        $bound["c{$j}"] = $candidate[$column];
                    }
                    $paired = $this->adapter->execute(sprintf(
                        'SELECT 1 AS paired FROM %s WHERE %s',
                        SqlIdentifier::quote($table, $quoteChar),
                        implode(' AND ', $match),
                    ), $bound)->rows;
                    if ($paired !== []) {
                        $row = $candidate;
                        break;
                    }
                }

                throw new \RuntimeException(sprintf(
                    'Seed refused for table %s: the seed row %s = %s has (%s) = (%s), which the existing row %s = %s already holds under the unique index (%s). '
                    . 'Writing it would overwrite that row on MySQL (and fail on SQLite); nothing was written. Change the seed\'s key or values, or remove the existing row.',
                    $table,
                    $pkColumn,
                    self::show($row[$pkColumn] ?? null),
                    implode(', ', $columns),
                    implode(', ', array_map(static fn (string $c): string => self::show($row[$c] ?? null), $columns)),
                    $pkColumn,
                    self::show($found[$pkColumn] ?? null),
                    implode(', ', $columns),
                ));
            }
        }
    }

    /**
     * @param array<string, mixed> $a
     * @param array<array-key, mixed> $b
     * @param list<string> $columns
     */
    private static function sameValues(array $a, array $b, array $columns): bool
    {
        foreach ($columns as $column) {
            if (mb_strtolower(rtrim(self::show($a[$column] ?? null))) !== mb_strtolower(rtrim(self::show($b[$column] ?? null)))) {
                return false;
            }
        }

        return true;
    }

    private static function show(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : (string) json_encode($value);
    }

    /** @param list<mixed> $keys */
    private function countExisting(string $table, string $pkColumn, array $keys, string $quoteChar = SqlIdentifier::BACKTICK): int
    {
        $placeholders = [];
        $params = [];
        foreach ($keys as $i => $key) {
            $placeholders[] = ":pk{$i}";
            $params["pk{$i}"] = $key;
        }
        $row = $this->adapter->execute(sprintf(
            'SELECT COUNT(*) AS n FROM %s WHERE %s IN (%s)',
            SqlIdentifier::quote($table, $quoteChar),
            SqlIdentifier::quote($pkColumn, $quoteChar),
            implode(', ', $placeholders),
        ), $params)->fetchOne();

        $n = $row['n'] ?? 0;

        return is_numeric($n) ? (int) $n : 0;
    }

}
