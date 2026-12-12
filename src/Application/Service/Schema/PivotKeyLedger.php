<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Schema;

/**
 * The pivot tables SchemaCollector met, with the two key names and the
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
     * True for the first declaration of $pivotTable. A later one is false,
     * and adds an error to $errors when it names other keys than the first.
     *
     * @param array<string> $errors
     */
    public function first(string $pivotTable, string $foreignKey, string $relatedKey, string $by, array &$errors): bool
    {
        $keys = self::keys($foreignKey, $relatedKey);
        $first = $this->pivots[$pivotTable] ?? null;
        if ($first === null) {
            $this->pivots[$pivotTable] = ['keys' => $keys, 'by' => $by];

            return true;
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

        return false;
    }

    /** @return list<string> */
    private static function keys(string $foreignKey, string $relatedKey): array
    {
        $keys = [strtolower($foreignKey), strtolower($relatedKey)];
        sort($keys);

        return $keys;
    }
}
