<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Orm\Application\Service\OwnerScopedModels;
use Semitexa\Orm\Application\Service\OwnerScopeEscapes;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * What can see every account's rows: each acrossOwners() call in the
 * project and its Semitexa packages, and the owner-scoped models.
 */
#[AsCommand(name: 'orm:owner-escapes', description: 'List every acrossOwners() call and every #[OwnerScoped] model')]
class OrmOwnerEscapesCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('orm:owner-escapes')
            ->setDescription('List every acrossOwners() call and every #[OwnerScoped] model')
            ->addOption('json', null, InputOption::VALUE_NONE, 'One JSON object: escapes and models');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $root = ProjectRoot::get();
        // The project's own code (application, scripts, config, tests) and its Semitexa packages.
        $directories = [$root . '/src', $root . '/bin', $root . '/config', $root . '/scripts', $root . '/tests'];
        foreach ([...(glob($root . '/packages/*/src') ?: []), ...(glob($root . '/vendor/semitexa/*/src') ?: [])] as $directory) {
            $directories[] = $directory;
        }
        $escapes = array_map(
            static fn (array $e): array => ['file' => self::relative($e['file'], $root), 'line' => $e['line']],
            (new OwnerScopeEscapes())->find($directories),
        );
        $models = [];
        foreach ((new OwnerScopedModels())->all() as $class => $metadata) {
            $models[] = ['model' => $class, 'table' => $metadata->tableName, 'owner_column' => $metadata->ownerColumn()?->columnName];
        }

        if ($input->getOption('json') === true) {
            $output->writeln((string) json_encode(['schema_version' => 1, 'escapes' => $escapes, 'models' => $models], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        }

        $io = new SymfonyStyle($input, $output);
        $io->section(sprintf('acrossOwners() calls: %d', count($escapes)));
        $escapes === []
            ? $io->text('None: no code reads or writes across owners.')
            : $io->table(['File', 'Line'], array_map(static fn (array $e): array => [$e['file'], (string) $e['line']], $escapes));
        $io->section(sprintf('#[OwnerScoped] models: %d', count($models)));
        $models === []
            ? $io->text('None.')
            : $io->table(['Model', 'Table', 'Owner column'], array_map(static fn (array $m): array => [$m['model'], $m['table'], (string) $m['owner_column']], $models));

        return Command::SUCCESS;
    }

    private static function relative(string $path, string $root): string
    {
        return str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;
    }
}
