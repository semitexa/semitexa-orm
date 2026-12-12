<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Console\Command\OrmDiffCommand;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Orm\Domain\Model\IndexDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;
use Semitexa\Orm\Adapter\MySqlType;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `orm:diff` is what an operator reads before --allow-destructive. Index
 * changes printed after every column section with no heading of their own,
 * so a DROP INDEX of one table read as part of the table printed last.
 */
final class OrmDiffGroupsByTableTest extends TestCase
{
    private string|false $columns = false;

    /**
     * SymfonyStyle asks the terminal for its width with proc_open unless
     * COLUMNS is set, and a Swoole hook left on by an earlier test of the run
     * refuses proc_open outside a coroutine.
     */
    protected function setUp(): void
    {
        $this->columns = getenv('COLUMNS');
        putenv('COLUMNS=120');
    }

    protected function tearDown(): void
    {
        putenv($this->columns === false ? 'COLUMNS' : 'COLUMNS=' . $this->columns);
    }

    #[Test]
    public function a_dropped_index_is_printed_under_its_own_table(): void
    {
        $diff = new SchemaDiff();
        $diff->addAddColumn('orders', new ColumnDefinition(name: 'note', type: MySqlType::Varchar, phpType: 'string', length: 255));
        $diff->addDropIndex('customers', 'idx_customers_email');
        $diff->addAddIndex('invoices', new IndexDefinition(columns: ['number'], unique: true, name: 'idx_invoices_number'), 'idx_invoices_number');

        $sections = self::sections($diff);

        self::assertEqualsCanonicalizing(['orders', 'customers', 'invoices'], array_keys($sections));
        self::assertStringContainsString('ADD COLUMN note', $sections['orders']);
        self::assertStringNotContainsString('INDEX', $sections['orders']);
        self::assertStringContainsString('DROP INDEX idx_customers_email', $sections['customers']);
        self::assertStringContainsString('ADD INDEX idx_invoices_number (number)', $sections['invoices']);
    }

    #[Test]
    public function a_table_with_column_and_index_changes_gets_one_section(): void
    {
        $diff = new SchemaDiff();
        $diff->addAddColumn('orders', new ColumnDefinition(name: 'note', type: MySqlType::Varchar, phpType: 'string', length: 255));
        $diff->addDropIndex('orders', 'idx_orders_old');

        $sections = self::sections($diff);

        self::assertSame(['orders'], array_keys($sections));
        self::assertStringContainsString('ADD COLUMN note', $sections['orders']);
        self::assertStringContainsString('DROP INDEX idx_orders_old', $sections['orders']);
    }

    /** @return array<string, string> table => the text printed under its heading */
    private static function sections(SchemaDiff $diff): array
    {
        $output = new BufferedOutput();
        OrmDiffCommand::renderAlterTables(new SymfonyStyle(new ArrayInput([]), $output), $diff);
        $text = $output->fetch();

        $parts = preg_split('/^~ ALTER TABLE `([^`]+)`\R-+\R/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $sections = [];
        for ($i = 1; $i + 1 < count($parts); $i += 2) {
            self::assertArrayNotHasKey($parts[$i], $sections, "`{$parts[$i]}` has two ALTER TABLE sections");
            $sections[$parts[$i]] = $parts[$i + 1];
        }
        self::assertNotSame([], $sections, 'no section was printed: ' . $text);

        return $sections;
    }
}
