<?php

declare(strict_types=1);

namespace Semitexa\Orm\Query;

use Semitexa\Orm\Adapter\SqlDialect;
use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Metadata\ColumnRef;
use Semitexa\Orm\Metadata\ResourceModelMetadata;

/**
 * How a {@see ResourceModelQuery} writes its columns for the database it runs on: each condition of
 * its WHERE, and what it sorts by.
 *
 * @phpstan-import-type WhereClause from ResourceModelQuery
 *
 * @internal
 */
final readonly class ColumnSql
{
    public function __construct(
        private SqlDialect $dialect,
        private ResourceModelMetadata $metadata,
    ) {}

    /**
     * @param WhereClause $where
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function condition(array $where): array
    {
        return match ($where['kind']) {
            'comparison' => [
                $this->comparison($where['column'], $where['operator'], $where['param'], isset($where['escape'])),
                [$where['param'] => $where['value']],
            ],
            'null' => [
                sprintf(
                    '%s IS %sNULL',
                    SqlIdentifier::quote($where['column']->columnName),
                    $where['negated'] ? 'NOT ' : '',
                ),
                [],
            ],
            // `x IN ()` is invalid SQL: an empty list renders as a
            // guaranteed-false (IN) or guaranteed-true (NOT IN) predicate, and
            // stays an 'in' so a write can tell it from a stated whereRaw().
            'in' => $where['params'] === [] ? [$where['negated'] ? '1 = 1' : '1 = 0', []] : [
                sprintf(
                    '%s %s (%s)',
                    SqlIdentifier::quote($where['column']->columnName),
                    $where['negated'] ? 'NOT IN' : 'IN',
                    implode(', ', array_map(static fn (string $name): string => ':' . $name, $where['params'])),
                ),
                array_combine($where['params'], $where['values']),
            ],
            'between' => [
                sprintf(
                    '%s BETWEEN :%s AND :%s',
                    SqlIdentifier::quote($where['column']->columnName),
                    $where['fromParam'],
                    $where['toParam'],
                ),
                [
                    $where['fromParam'] => $where['from'],
                    $where['toParam'] => $where['to'],
                ],
            ],
            'raw' => [
                '(' . $where['sql'] . ')',
                $where['params'],
            ],
            'group' => (function () use ($where): array {
                $fragments = [];
                $params = [];
                foreach ($where['members'] as $member) {
                    $fragments[] = $this->comparison($member['column'], $where['operator'], $member['param'], isset($where['escape']));
                    $params[$member['param']] = $member['value'];
                }

                return ['(' . implode(' OR ', $fragments) . ')', $params];
            })(),
        };
    }

    /** @param bool $isLiteral whether the value is a LikePattern's, with its escape character */
    private function comparison(ColumnRef $column, Operator $operator, string $param, bool $isLiteral): string
    {
        $quoted = SqlIdentifier::quote($column->columnName);

        return $operator === Operator::Like || $operator === Operator::NotLike
            ? $this->dialect->textLike($quoted, ":{$param}", $isLiteral ? LikePattern::ESCAPE : '', $operator === Operator::NotLike)
            : "{$quoted} {$operator->value} :{$param}";
    }

    /**
     * What a query sorts the column by, and what a cursor compares with the value it stopped at
     * ($instead, its placeholder): text in the order of MySQL's collation on every database
     * ({@see SqlDialect::textOrder()}). The primary key stays as it is, in its index: a last sort by
     * it has to tell every two rows apart, and to the collation `A1` and `a1` are one.
     */
    public function sortedBy(ColumnRef $column, ?string $instead = null): string
    {
        $metadata = $this->metadata->column($column->propertyName);
        $expression = $instead ?? SqlIdentifier::quote($column->columnName);

        return $metadata->isText() && !$metadata->isPrimaryKey ? $this->dialect->textOrder($expression) : $expression;
    }

    /**
     * The groups of a column in its order, two that are one text to the collation by their bytes:
     * SQLite has `Музей` and `музей` as two groups, and no other column is left to tell them apart.
     */
    public function groupsSortedBy(ColumnRef $group, ?string $alias = null): string
    {
        $column = $alias ?? SqlIdentifier::quote($group->columnName);
        $sorted = $this->sortedBy($group, $alias);

        return $sorted === $column ? "{$column} ASC" : "{$sorted} ASC, {$column} ASC";
    }
}
