<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Orm\Application\Service\Sync\SchemaSyncLock;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\OrmManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'orm:sync', description: 'Synchronize ORM schema with the database')]
class OrmSyncCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected ConnectionRegistry $connections;

    protected function configure(): void
    {
        $this->setName('orm:sync')
            ->setDescription('Synchronize ORM schema with the database')
            ->addOption('connection', 'c', InputOption::VALUE_REQUIRED, 'Connection name to sync', 'default')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show SQL plan without executing')
            ->addOption('allow-destructive', null, InputOption::VALUE_NONE, 'Allow destructive operations (DROP, type narrowing)')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Save SQL plan to file');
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

        $dryRun = (bool) $input->getOption('dry-run');
        $allowDestructive = (bool) $input->getOption('allow-destructive');
        $outputOption = $input->getOption('output');
        $outputFile = is_string($outputOption) && $outputOption !== '' ? $outputOption : null;

        try {
            $orm = $this->connections->manager($connection);

            // 1. Collect schema from code
            $io->section("Collecting schema from code (connection: {$connection})...");
            $collector = $orm->getSchemaCollector();
            $codeSchema = $collector->collect();

            $errors = $collector->getErrors();
            if ($errors !== []) {
                $io->error('Schema validation errors:');
                $io->listing($errors);
                return Command::FAILURE;
            }

            $warnings = $collector->getWarnings();
            if ($warnings !== []) {
                $io->warning('Schema warnings:');
                $io->listing($warnings);
            }

            $io->text(sprintf('Found %d table(s) in code.', count($codeSchema)));

            // 2-4. Compare, plan and apply — under the schema lock, so nodes
            // deploying together do not run the same DDL twice. A dry run
            // changes nothing and takes no lock.
            $cycle = fn (): int => $this->compareAndApply($orm, $codeSchema, $io, $output, $dryRun, $allowDestructive, $outputFile);
            $result = $dryRun ? $cycle() : (new SchemaSyncLock($orm))->run($cycle);

            $orm->shutdown();
            return $result;
        } catch (\Throwable $e) {
            $io->error('Sync failed: ' . $e->getMessage());
            if ($output->isVerbose()) {
                $io->text($e->getTraceAsString());
            }
            return Command::FAILURE;
        }
    }

    /**
     * @param array<string, \Semitexa\Orm\Domain\Model\TableDefinition> $codeSchema
     */
    private function compareAndApply(
        OrmManager $orm,
        array $codeSchema,
        SymfonyStyle $io,
        OutputInterface $output,
        bool $dryRun,
        bool $allowDestructive,
        ?string $outputFile,
    ): int {
        // 2. Compare with DB
        $io->section('Comparing with database...');
        $comparator = $orm->getSchemaComparator();
        $diff = $comparator->compare($codeSchema);

        if ($diff->isEmpty()) {
            $io->success('Database is up to date. No changes needed.');

            return Command::SUCCESS;
        }

        // 3. Build execution plan
        $syncEngine = $orm->getSyncEngine();
        $plan = $syncEngine->buildPlan($diff);

        $io->text($plan->getSummary($allowDestructive));
        $io->newLine();

        // Show plan details
        $refusedOps = $plan->getRefusedOperations($allowDestructive);
        $canRun = static fn (DdlOperation $op): bool => !in_array($op, $refusedOps, true);
        $safeOps = array_filter($plan->getSafeOperations(), $canRun);
        $destructiveOps = array_filter($plan->getDestructiveOperations(), $canRun);

        if ($refusedOps !== []) {
            $io->section('Refused operations:');
            foreach ($refusedOps as $op) {
                $io->text("  <fg=red>[{$op->type->value}]</> {$op->description}");
            }
        }

        if ($safeOps !== []) {
            $io->section('Safe operations:');
            foreach ($safeOps as $op) {
                $io->text("  <info>[{$op->type->value}]</info> {$op->description}");
                if ($output->isVerbose()) {
                    $io->text("    SQL: {$op->sql}");
                }
            }
        }

        if ($destructiveOps !== []) {
            $io->section('Destructive operations:');
            foreach ($destructiveOps as $op) {
                $io->text("  <fg=red>[{$op->type->value}]</> {$op->description}");
                if ($output->isVerbose()) {
                    $io->text("    SQL: {$op->sql}");
                }
            }

            if (!$allowDestructive) {
                $io->warning('Destructive operations will be skipped. Use --allow-destructive to include them.');
            }
        }

        // Save to file if requested
        if ($outputFile !== null) {
            $statements = $plan->toSqlStatements($allowDestructive);
            $content = $statements === [] ? '' : implode(";\n", $statements) . ";\n";
            if (@file_put_contents($outputFile, $content) === false) {
                $io->error("The SQL plan could not be saved to '{$outputFile}'; the database was not changed.");

                return Command::FAILURE;
            }
            $io->text("SQL plan saved to: {$outputFile}");
        }

        // Execute if not dry-run
        if ($dryRun) {
            $io->note('Dry run mode — no changes applied.');
            if ($refusedOps !== []) {
                $io->error('The sync would refuse this plan and change nothing: SQLite cannot make the refused operations in an existing table.');

                return Command::FAILURE;
            }

            return Command::SUCCESS;
        }

        $executed = $syncEngine->execute($plan, $allowDestructive);
        $io->success(sprintf('Executed %d operation(s).', count($executed)));

        return Command::SUCCESS;
    }
}
