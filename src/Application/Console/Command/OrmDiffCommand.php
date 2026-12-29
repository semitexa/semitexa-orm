<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Orm\Domain\Model\SchemaDiff;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'orm:diff', description: 'Show differences between code schema and database')]
class OrmDiffCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected ConnectionRegistry $connections;

    protected function configure(): void
    {
        $this->setName('orm:diff')
            ->setDescription('Show differences between code schema and database')
            ->addOption('connection', 'c', InputOption::VALUE_REQUIRED, 'Connection name to diff', 'default');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $connectionOption = $input->getOption('connection');
        if (!is_string($connectionOption)) {
            $io->error('Invalid --connection option value.');

            return Command::FAILURE;
        }

        $connection = trim($connectionOption);
        if ($connection === '') {
            $io->error('The --connection option must not be empty.');

            return Command::FAILURE;
        }

        try {
            $orm = $this->connections->manager($connection);

            // 1. Collect schema from code
            $collector = $orm->getSchemaCollector();
            $codeSchema = $collector->collect();

            $errors = $collector->getErrors();
            if ($errors !== []) {
                $io->error('Schema validation errors:');
                $io->listing($errors);
                return Command::FAILURE;
            }

            // 2. Compare with DB
            $comparator = $orm->getSchemaComparator();
            $diff = $comparator->compare($codeSchema);

            if ($diff->isEmpty()) {
                $io->success('No differences. Database matches code schema.');

                return Command::SUCCESS;
            }

            // Display diff
            foreach ($diff->getRestoreTables() as $tableName) {
                $io->section("~ RESTORE TABLE `{$tableName}` (back in code: clear its deprecation mark)");
            }

            foreach ($diff->getCreateTables() as $table) {
                $io->section("+ CREATE TABLE `{$table->name}`");
                foreach ($table->getColumns() as $col) {
                    $io->text("    + {$col->name} ({$col->type->canonicalName($col->length, $col->precision, $col->scale)})");
                }
            }

            $stays = !DialectResolver::for($orm->getAdapter())->hasComments();
            self::renderAlterTables($io, $diff, $stays);

            foreach ($diff->getAddForeignKeys() as $fk) {
                $io->text("    <fg=green>+ ADD FK</> `{$fk->constraintName()}` ({$fk->table}.{$fk->column} → {$fk->referencedTable}.{$fk->referencedColumn}) ON DELETE {$fk->onDelete->value}");
            }

            foreach ($diff->getReplacedForeignKeys() as ['constraintName' => $old, 'by' => $new, 'changes' => $changes]) {
                $io->text("    <fg=yellow>~ FK</> `{$old}` ({$new->table}.{$new->column}) " . implode(', ', $changes) . ($stays ? ' (stays as it is: SQLite changes no key of a table that is there)' : ''));
            }

            foreach ($diff->getDropForeignKeys() as $entry) {
                $io->text($stays
                    ? "    <fg=red>- FK</> `{$entry['constraintName']}` of `{$entry['table']}` (not in the code any more, stays in the database)"
                    : "    <fg=red>- DROP FK</> `{$entry['constraintName']}` from `{$entry['table']}`");
            }

            foreach ($diff->getDropTables() as $dbTable) {
                if ($stays) {
                    $io->section("- TABLE `{$dbTable->name}` (not in the code any more, stays in the database)");
                    continue;
                }
                $phase = $dbTable->tableComment === \Semitexa\Orm\Application\Service\Sync\SyncEngine::DEPRECATED_COMMENT ? 'phase 2 — DROP' : 'phase 1 — deprecate';
                $io->section("- DROP TABLE `{$dbTable->name}` ({$phase})");
            }

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $io->error('Diff failed: ' . $e->getMessage());
            if ($output->isVerbose()) {
                $io->text($e->getTraceAsString());
            }
            return Command::FAILURE;
        }
    }

    /**
     * One `~ ALTER TABLE` section per table, holding every column and index
     * change of that table. Index changes used to print after the column
     * sections with no heading of their own, so a DROP INDEX read as part of
     * whichever table came last, and an operator deciding on
     * --allow-destructive read the wrong table.
     */
    public static function renderAlterTables(SymfonyStyle $io, SchemaDiff $diff, bool $droppedStay = false): void
    {
        $tables = array_unique(array_merge(
            array_keys($diff->getAddColumns()),
            array_keys($diff->getAlterColumns()),
            array_keys($diff->getDropColumns()),
            array_keys($diff->getAddIndexes()),
            array_keys($diff->getDropIndexes()),
        ));

        foreach ($tables as $tableName) {
            $io->section("~ ALTER TABLE `{$tableName}`");
            foreach ($diff->getAddColumns()[$tableName] ?? [] as $col) {
                $io->text("    <info>+ ADD COLUMN</info> {$col->name} ({$col->type->canonicalName($col->length, $col->precision, $col->scale)})");
            }
            foreach ($diff->getAlterColumns()[$tableName] ?? [] as $alt) {
                $changes = implode(', ', $alt['changes']);
                $io->text("    <comment>~ MODIFY COLUMN</comment> {$alt['column']->name}: {$changes}");
            }
            foreach ($diff->getDropColumns()[$tableName] ?? [] as $colInfo) {
                $io->text($droppedStay
                    ? "    <fg=red>- COLUMN</> {$colInfo['name']} (not in the code any more, stays in the database)"
                    : "    <fg=red>- DROP COLUMN</> {$colInfo['name']}");
            }
            foreach ($diff->getAddIndexes()[$tableName] ?? [] as $entry) {
                $cols = implode(', ', $entry['index']->columns);
                $io->text("    <info>+ ADD INDEX</info> {$entry['name']} ({$cols})");
            }
            foreach ($diff->getDropIndexes()[$tableName] ?? [] as $name) {
                $io->text("    <fg=red>- DROP INDEX</> {$name}");
            }
        }
    }
}
