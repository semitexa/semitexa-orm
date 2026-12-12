<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Owner;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\OwnerScopeEscapes;

final class OwnerScopeEscapesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/owner-escapes-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/nested', 0o777, true);
    }

    protected function tearDown(): void
    {
        foreach (['/nested/Job.php', '/Store.php', '/Notes.txt', '/Aliased.php', '/Grouped.php', '/Qualified.php', '/Unproven.php', '/Broken.php'] as $file) {
            @unlink($this->dir . $file);
        }
        @rmdir($this->dir . '/nested');
        @rmdir($this->dir);
    }

    #[Test]
    public function every_call_is_listed_and_nothing_else(): void
    {
        file_put_contents($this->dir . '/Store.php', <<<'PHP'
            <?php
            final class Store
            {
                // acrossOwners() in a comment is not a call
                public function acrossOwners(): void {}

                public function all(): array
                {
                    $text = 'acrossOwners(';
                    return $this->repo
                        ->acrossOwners($this->token)
                        ->findBy([]);
                }
            }
            PHP);
        file_put_contents($this->dir . '/nested/Job.php', "<?php\n\$q = \$r?->acrossOwners(\$t);\n\$q->withOwnerScope(\\Semitexa\\Orm\\Query\\OwnerScope::across(\$t));\n\$s = OwnerScope::of('x');\n");
        file_put_contents($this->dir . '/Notes.txt', "->acrossOwners(\$t)\n");
        file_put_contents($this->dir . '/Aliased.php', "<?php\nuse Semitexa\\Orm\\Query\\OwnerScope as Scope;\n\$q->withOwnerScope(Scope::across(\$t));\n\$q->withOwnerScope(Scope::of('x'));\n\\App\\Scope::across(\$v);\n\\Other\\OwnerScope::across(\$v);\n");
        // A namespace import: Q\OwnerScope is resolved through it.
        file_put_contents($this->dir . '/Qualified.php', "<?php\nuse App\\Other as Q;\nuse Semitexa\\Orm\\Query as R;\nQ\\OwnerScope::across(\$t);\nR\\OwnerScope::across(\$t);\n");
        // Shapes the import reader does not prove another class: listed, the safe side.
        file_put_contents($this->dir . '/Unproven.php', "<?php\nnamespace Semitexa\\Orm\\Query;\nuse App\\A, Semitexa\\Orm\\Query\\OwnerScope as Comma;\nuse Semitexa\\Orm\\Query\\{function f, OwnerScope as G};\nComma::across(\$t);\nG::across(\$t);\nnamespace\\OwnerScope::across(\$t);\n");
        // Grouped, and an OwnerScope of another namespace under an alias.
        file_put_contents($this->dir . '/Grouped.php', "<?php\nuse Semitexa\\Orm\\Query\\{AmbientOwner, OwnerScope as S};\nuse App\\Other\\OwnerScope as Elsewhere;\nS::across(\$t);\nElsewhere::across(\$t);\n");

        $found = (new OwnerScopeEscapes())->find([$this->dir, $this->dir . '/nested', $this->dir . '/missing']);

        $real = realpath($this->dir);
        self::assertSame([
            ['file' => $real . '/Aliased.php', 'line' => 3],
            ['file' => $real . '/Grouped.php', 'line' => 4],
            ['file' => $real . '/Qualified.php', 'line' => 5],
            ['file' => $real . '/Store.php', 'line' => 11],
            ['file' => $real . '/Unproven.php', 'line' => 5],
            ['file' => $real . '/Unproven.php', 'line' => 6],
            ['file' => $real . '/Unproven.php', 'line' => 7],
            ['file' => $real . '/nested/Job.php', 'line' => 2],
            ['file' => $real . '/nested/Job.php', 'line' => 3],
        ], $found);
    }

    #[Test]
    public function a_file_it_cannot_read_fails_the_audit(): void
    {
        symlink($this->dir . '/missing.php', $this->dir . '/Broken.php');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Broken.php');

        (new OwnerScopeEscapes())->find([$this->dir]);
    }
}
