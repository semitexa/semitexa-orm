<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Tests\Fixture\Schema\InvalidPivotLabelModel;
use Semitexa\Orm\Tests\Fixture\Schema\InvalidPivotPostSliceModel;
use Semitexa\Orm\Tests\Fixture\Schema\PivotPartnerModel;
use Semitexa\Orm\Tests\Fixture\Schema\PivotUnresolvedModel;
use Semitexa\Orm\Tests\Fixture\Schema\PivotPostModel;
use Semitexa\Orm\Tests\Fixture\Schema\PivotTagModel;

/**
 * A pivot table is built from the first ManyToMany that names it. A second
 * declaration with other key names was skipped, so its side wrote columns
 * the table did not have. It is an error now; the other side of the same
 * pivot (Post::tags, Tag::posts) names the same two keys and still passes.
 */
final class SchemaCollectorPivotKeysTest extends TestCase
{
    /** @param list<class-string> $classes */
    private function collector(array $classes): SchemaCollector
    {
        $discovery = $this->createMock(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn($classes);

        return new SchemaCollector(classDiscovery: $discovery, driver: 'sqlite');
    }

    #[Test]
    public function both_sides_of_one_pivot_with_the_same_keys_build_one_table(): void
    {
        $collector = $this->collector([PivotPostModel::class, PivotTagModel::class]);
        $tables = $collector->collect();

        self::assertSame([], $collector->getErrors());
        self::assertSame(['id', 'post_id', 'tag_id'], array_keys($tables['pivot_post_tags']->getColumns()));
    }

    #[Test]
    public function a_second_declaration_with_other_keys_is_an_error_naming_both(): void
    {
        $collector = $this->collector([PivotPostModel::class, PivotTagModel::class, InvalidPivotLabelModel::class]);
        $collector->collect();

        self::assertSame(
            array_map(static fn (string $named): string => "Pivot table 'pivot_post_tags': {$named}, but " . InvalidPivotLabelModel::class
                . "::\$posts declared it with 'label_id', 'post_id'. Both sides of one pivot name the same two columns.", [
                    PivotPostModel::class . "::\$tags names its keys 'post_id', 'tag_id'",
                    PivotTagModel::class . "::\$posts names its keys 'tag_id', 'post_id'",
                ]),
            $collector->getErrors(),
        );
    }

    /** Two resources of one table: the table keeps the last $tags, so the check runs on each declaration as it is read. */
    #[Test]
    public function a_second_resource_of_one_table_redeclaring_the_relation_with_other_keys_is_an_error(): void
    {
        $collector = $this->collector([PivotPostModel::class, InvalidPivotPostSliceModel::class, PivotTagModel::class]);
        $collector->collect();

        self::assertSame(
            array_map(static fn (string $named): string => "Pivot table 'pivot_post_tags': {$named}, but " . InvalidPivotPostSliceModel::class
                . "::\$tags declared it with 'label_id', 'post_id'. Both sides of one pivot name the same two columns.", [
                    PivotPostModel::class . "::\$tags names its keys 'post_id', 'tag_id'",
                    PivotTagModel::class . "::\$posts names its keys 'tag_id', 'post_id'",
                ]),
            $collector->getErrors(),
        );
    }

    /** A first declaration that builds nothing (its target is not a table) leaves the pivot to the next one. */
    #[Test]
    public function a_pivot_whose_first_declaration_cannot_build_it_is_built_by_the_next(): void
    {
        $collector = $this->collector([PivotUnresolvedModel::class, PivotPartnerModel::class]);
        $tables = $collector->collect();

        self::assertSame([], $collector->getErrors());
        self::assertArrayHasKey('pivot_orphan_links', $tables);
        self::assertSame(['id', 'other_id', 'orphan_id'], array_keys($tables['pivot_orphan_links']->getColumns()));
    }
}
