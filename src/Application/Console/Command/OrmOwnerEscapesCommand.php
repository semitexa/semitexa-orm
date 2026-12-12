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
#[AsCommand(name: 'orm:owner-escapes', description: 'List every acrossOwners() call and every #[OwnerScoped] model (reads src, bin, config, scripts, tests, non-empty autoload roots and the Semitexa packages)')]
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
        $directories = [$root . '/src', $root . '/bin', $root . '/config', $root . '/scripts', $root . '/tests', ...self::autoloadRoots($root)];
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

    /**
     * The source roots the project's composer.json autoloads (psr-4, psr-0,
     * classmap, autoload-dev too), so code kept outside src/ is read as well.
     *
     * @return list<string>
     */
    private static function autoloadRoots(string $root): array
    {
        $path = $root . '/composer.json';
        if (!is_file($path)) {
            return [];
        }
        $contents = @file_get_contents($path);
        // An audit that cannot read the manifest cannot know which roots it misses.
        if ($contents === false) {
            throw new \RuntimeException(sprintf('orm:owner-escapes cannot read %s.', $path));
        }
        $manifest = json_decode($contents, true);
        if (!is_array($manifest)) {
            return [];
        }
        $roots = [];
        foreach (['autoload', 'autoload-dev'] as $section) {
            $autoload = $manifest[$section] ?? null;
            if (!is_array($autoload)) {
                continue;
            }
            foreach (['psr-4', 'psr-0', 'classmap'] as $kind) {
                foreach ((array) ($autoload[$kind] ?? []) as $paths) {
                    foreach ((array) $paths as $path) {
                        // A classmap may name a file; the scan walks directories.
                        if (is_string($path) && $path !== '' && !str_starts_with($path, 'vendor/') && is_dir($root . '/' . $path)) {
                            $roots[] = $root . '/' . rtrim($path, '/');
                        }
                    }
                }
            }
        }

        return $roots;
    }
}
