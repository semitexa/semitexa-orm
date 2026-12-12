<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Tests\Fixture\Schema\InvalidPivotLabelModel;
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
            ["Pivot table 'pivot_post_tags': Table 'pivot_labels' relation \$posts names its keys 'label_id', 'post_id', "
                . "but Table 'pivot_posts' relation \$tags declared it with 'post_id', 'tag_id'. Both sides of one pivot name the same two columns."],
            $collector->getErrors(),
        );
    }
}
