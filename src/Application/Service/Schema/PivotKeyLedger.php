<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Schema;

/**
 * SchemaCollector checks every ManyToMany declaration here as it reads it:
 * two resources of one table may declare the same property, and the
 * table definition keeps only the last.
 *
 * The pivot tables met so far, with the two key names and the
 * relation that declared each first. A later declaration of the same pivot
 * must name the same two columns: the other side of one pivot (Post::tags,
 * Tag::posts) names them swapped, which matches. A different pair was
 * skipped before, and its side wrote columns the table did not have.
 */
final class PivotKeyLedger
{
    /** @var array<string, array{keys: list<string>, by: string}> */
    private array $pivots = [];

    /**
     * Records the first declaration of $pivotTable; adds an error to $errors
     * when a later one names other keys. Whether the pivot is built is the
     * collector's to decide: a first declaration whose target cannot be
     * resolved builds nothing, and the next one still may.
     *
     * @param array<string> $errors
     */
    public function check(string $pivotTable, string $foreignKey, string $relatedKey, string $by, array &$errors): void
    {
        $keys = self::keys($foreignKey, $relatedKey);
        $first = $this->pivots[$pivotTable] ?? null;
        if ($first === null) {
            $this->pivots[$pivotTable] = ['keys' => $keys, 'by' => $by];

            return;
        }
        if ($first['keys'] !== $keys) {
            $errors[] = sprintf(
                "Pivot table '%s': %s names its keys '%s', '%s', but %s declared it with '%s'. Both sides of one pivot name the same two columns.",
                $pivotTable,
                $by,
                $foreignKey,
                $relatedKey,
                $first['by'],
                implode("', '", $first['keys']),
            );
        }
    }

    /** @return list<string> */
    private static function keys(string $foreignKey, string $relatedKey): array
    {
        $keys = [strtolower($foreignKey), strtolower($relatedKey)];
        sort($keys);

        return $keys;
    }
}
