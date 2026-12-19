<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Schema;

use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Environment;
use Semitexa\Orm\Application\Service\Preview\PreviewDatabase;
use Semitexa\Orm\Attribute\SelfManagedTable;

/**
 * The tables a schema comparison leaves alone: ORM_IGNORE_TABLES, and every #[SelfManagedTable]
 * the codebase declares. Read by OrmManager's comparator, and by a comparator built over another
 * session (preview:database compares on the session that holds its lock, review orm#157).
 */
final class IgnoredTables
{
    /** @return list<string> */
    public static function resolve(ClassDiscovery $discovery): array
    {
        $tables = [];

        $raw = Environment::getEnvValue('ORM_IGNORE_TABLES') ?? '';
        if ($raw !== '') {
            // Filter on emptiness explicitly: a bare array_filter() would also
            // drop a table literally named "0".
            $tables = array_filter(
                array_map('trim', explode(',', $raw)),
                static fn (string $table): bool => $table !== '',
            );
        }

        foreach (self::selfManaged($discovery) as $table) {
            $tables[] = $table;
        }
        // The tables orm owns itself, whatever discovery finds: a discovery that does not list
        // PreviewDatabase would let a sync retire the row an interrupted build is recovered by
        // (review, orm#157).
        foreach (PreviewDatabase::TABLES as $table) {
            $tables[] = $table;
        }

        return array_values(array_unique(array_filter(
            $tables,
            static fn (string $table): bool => $table !== '',
        )));
    }

    /** @return list<string> */
    private static function selfManaged(ClassDiscovery $discovery): array
    {
        $tables = [];

        try {
            // The configured instance, not a fresh default: a caller with custom
            // discovery roots finds its #[FromTable] resources through this one,
            // and ownership declarations must be found the same way or the two
            // views of the codebase disagree — silently re-exposing the bug this
            // attribute exists to fix.
            $classes = $discovery->findClassesWithAttribute(SelfManagedTable::class);
        } catch (\Throwable) {
            // Not failing the whole sync: the env list, plus the tables orm owns itself, which a
            // DROP must never reach whatever discovery does (a preview's mark, review orm#157).
            return PreviewDatabase::TABLES;
        }

        foreach ($classes as $class) {
            // class_exists() also narrows string to class-string for static
            // analysis, and skips anything discovery listed that cannot load.
            if (!class_exists($class)) {
                continue;
            }

            foreach ((new \ReflectionClass($class))->getAttributes(SelfManagedTable::class) as $attribute) {
                $table = trim($attribute->newInstance()->table);
                if ($table !== '') {
                    $tables[] = $table;
                }
            }
        }

        return $tables;
    }
}
