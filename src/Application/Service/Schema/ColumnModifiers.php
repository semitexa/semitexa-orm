<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Schema;

use Semitexa\Orm\Attribute\Column;

/**
 * The modifiers a #[Column] type renders, checked where the column is declared.
 *
 * A modifier the type does not render was dropped without a word
 * (`Int, length: 50` is INT, `Datetime, length: 6` is DATETIME), and a Decimal
 * with no precision or scale rendered DECIMAL(10,0): MySQL stored 19.99 as 20
 * and said nothing. The rule is by the type's name, the same for MySqlType and
 * SqliteType, so a model declared for one stays valid on the other.
 */
final class ColumnModifiers
{
    /** The types that render a length. */
    private const LENGTH = ['varchar', 'char', 'binary'];

    /** @return list<string> one message per modifier problem, naming property, class and modifier */
    public static function problems(Column $column, string $property, string $className): array
    {
        // A custom DatabaseType that is no backed enum is named by its canonical name.
        $type = $column->type instanceof \BackedEnum ? (string) $column->type->value : $column->type->canonicalName();
        $at = "Property '{$property}' in '{$className}'";
        $problems = [];

        if ($type === 'decimal') {
            if ($column->precision === null || $column->scale === null) {
                $problems[] = "{$at}: a decimal column needs both precision and scale (precision: 10, scale: 2 for money); without them MySQL makes it DECIMAL(10,0), which rounds to whole numbers.";
            }
        } else {
            foreach (['precision' => $column->precision, 'scale' => $column->scale] as $modifier => $value) {
                if ($value !== null) {
                    $problems[] = "{$at}: {$modifier} is for a decimal column; type '{$type}' does not use it.";
                }
            }
        }
        if ($column->length !== null && !in_array($type, self::LENGTH, true)) {
            $problems[] = "{$at}: length is for a varchar, char or binary column; type '{$type}' does not use it.";
        }

        return $problems;
    }
}
