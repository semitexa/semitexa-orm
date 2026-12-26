<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Sync;

use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Adapter\DriverErrorClassifier;
use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Exception\ConstraintViolationException;

/**
 * A change that the rows refuse, in words that say which change that was. When a column has to have a value and a row
 * has none, MySQL says "Data truncated", "Invalid use of NULL value" or, of a foreign key's column, "used in a foreign
 * key constraint", and SQLite "constraint failed". After such an answer, and after no other, the rows without a value
 * are counted, and named as the reason.
 */
final class RefusedOperation
{
    /** What else went wrong is $e itself. */
    public static function because(\PDOException|ConstraintViolationException $e, DdlOperation $operation, DatabaseAdapterInterface $adapter): \Throwable
    {
        [$sqlState, $driverCode] = $e instanceof ConstraintViolationException ? [$e->sqlState, $e->driverCode] : DriverErrorClassifier::codesOf($e);
        $without = $operation->hasToHaveValue === null || !DriverErrorClassifier::mayMeanAMissingValue($driverCode)
            ? 0
            : self::rowsWithout($operation->hasToHaveValue, $operation->tableName, $adapter);
        if ($without > 0) {
            $why = "{$without} row(s) have no value for '{$operation->hasToHaveValue}'. Give them one first. ";
        } elseif ($e instanceof ConstraintViolationException) {
            $why = '';
        } else {
            return $e;
        }

        return new ConstraintViolationException("{$operation->description}: {$why}{$e->getMessage()}", $sqlState, $driverCode, $e);
    }

    private static function rowsWithout(string $column, string $table, DatabaseAdapterInterface $adapter): int
    {
        try {
            $q = DialectResolver::for($adapter)->identifierQuote();
            $rows = $adapter->execute('SELECT COUNT(*) AS n FROM ' . SqlIdentifier::quote($table, $q) . ' WHERE ' . SqlIdentifier::quote($column, $q) . ' IS NULL')->fetchAll();
        } catch (\Throwable) {
            // What the change was refused for must not be lost with a question about it.
            return 0;
        }
        $count = $rows[0]['n'] ?? null;

        return is_numeric($count) ? (int) $count : 0;
    }
}
