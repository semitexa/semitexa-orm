<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Core\Environment;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Adapter\MysqlAdapter;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Orm\Application\Service\Preview\PinnedConnectionPool;
use Semitexa\Orm\Application\Service\Preview\PreviewBuildLock;
use Semitexa\Orm\Application\Service\Preview\PreviewDatabase;
use Semitexa\Orm\Application\Service\Schema\IgnoredTables;
use Semitexa\Orm\Application\Service\Schema\SchemaComparator;
use Semitexa\Orm\Application\Service\Sync\AuditLogger;
use Semitexa\Orm\Application\Service\Sync\SchemaReset;
use Semitexa\Orm\Application\Service\Sync\SchemaSyncLock;
use Semitexa\Orm\Application\Service\Sync\SeedRunner;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\OrmManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Builds a preview's database from nothing: every table dropped, the schema synced from the
 * code, the project's seeds run, and the database marked as a preview's. Nothing is copied
 * from anywhere (operator decision d-20261210-cloud-preview-shape).
 *
 * Runs only with APP_ENV preview, and only on an empty database or one it built before: a
 * database with tables and no mark was made another way and may hold a client's rows, so it
 * is refused before anything is touched.
 */
#[AsCommand(name: 'preview:database', description: "Build a preview's database from the schema and the seeds alone (APP_ENV preview; refuses a database it did not build)")]
final class PreviewDatabaseCommand extends BaseCommand
{
    public const PREVIEW = 'preview';

    #[InjectAsReadonly]
    protected ConnectionRegistry $connections;

    public function __construct()
    {
        parent::__construct('preview:database');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        // Read here, not through core's SandboxGuard::inPreview(): the released core this
        // package floors on predates it, and both read the same APP_ENV.
        $env = strtolower(trim((string) Environment::getEnvValue('APP_ENV', '')));
        if ($env !== self::PREVIEW) {
            $io->error(sprintf('preview:database runs only with APP_ENV preview (this is "%s").', $env));

            return Command::FAILURE;
        }
        // orm:seed seeds the default connection, so the preview's database is that one.
        $orm = $this->connections->manager('default');
        // Every step opens its own connection: an in-memory SQLite is a new, empty database for
        // each, so what was checked would not be what is built (review, orm#155).
        if ($orm->getDatabaseName() === ':memory:') {
            $io->error('preview:database needs a database that outlives a connection; an in-memory SQLite (DB_SQLITE_MEMORY) is a new one for every step.');

            return Command::FAILURE;
        }
        // One build at a time, from the check to the mark (review, orm#157): held by this process
        // across the steps' shutdowns, and freed when it ends, however it ends.
        $lock = PreviewBuildLock::acquire(DialectResolver::for($orm->getAdapter()), $orm->getDatabaseName(), static fn (): OrmManager => $orm->sibling('preview-build-lock'));
        if ($lock === null) {
            $io->error(sprintf('Another preview:database run is building %s; nothing was touched. Run it again once that one has finished.', $orm->getDatabaseName()));
            $orm->shutdown();

            return Command::FAILURE;
        }
        try {
            return $this->build($io, $output, $orm, $lock);
        } finally {
            $lock->release();
        }
    }

    private function build(SymfonyStyle $io, OutputInterface $output, OrmManager $orm, PreviewBuildLock $lock): int
    {
        $collector = $orm->getSchemaCollector();
        $collector->collect();
        if ($collector->getErrors() !== []) {
            $io->error('Schema validation errors; nothing was dropped:');
            $io->listing($collector->getErrors());
            $orm->shutdown();

            return Command::FAILURE;
        }
        // On a server database every write of the build goes through the lock's own session, never
        // replaced: once it ends, the build can write nothing more (review, orm#157).
        $pinned = $lock->writePool();
        $fenced = $pinned !== null ? new MysqlAdapter($pinned, 'default') : null;
        $writer = $fenced ?? $orm->getAdapter();
        $reset = new SchemaReset($writer, $orm->getDriver(), $orm->getDatabaseName());
        $tables = $reset->tables();
        if (!PreviewDatabase::mayBuildOn($writer, $tables)) {
            $io->error(sprintf(
                'Database %s holds %d table(s) and was not built by preview:database; it may hold real rows, so a preview never drops or reuses it. Point the preview at an empty database. Nothing was touched.',
                $orm->getDatabaseName(),
                count($tables),
            ));
            $orm->shutdown();

            return Command::FAILURE;
        }
        // The build takes the database first (its row, then the mark dropped): SchemaReset drops in
        // name order, and a table gone with the mark still readable is a half-reset database a
        // server would serve (review, orm#156). Both tables outlive the reset, so a build stopped
        // anywhere from here is retried by the next run (tk-preview-build-recoverable-after-interruption).
        if (!$lock->holds()) {
            return $this->lockLost($io, $orm);
        }
        $token = PreviewDatabase::startBuilding($writer);
        $dropped = $reset->dropAll(keep: PreviewDatabase::TABLES);
        $io->text(sprintf('Dropped %d table(s) from %s.', count($dropped), $orm->getDatabaseName()));
        if ($fenced !== null) {
            return $this->syncSeedAndMarkOn($fenced, $pinned, $orm, $token, $io);
        }
        $orm->shutdown();

        $application = $this->getApplication() ?? throw new \LogicException('preview:database runs inside the console application');
        foreach (['orm:sync' => ['--connection' => 'default'], 'orm:seed' => []] as $step => $arguments) {
            if (!$lock->holds()) {
                return $this->lockLost($io, $orm);
            }
            $result = $application->find($step)->run(new ArrayInput($arguments), $output);
            if ($result !== Command::SUCCESS) {
                $io->error(sprintf('%s failed; the database is held by this build, so it is not served; run preview:database again to rebuild it.', $step));

                return $result;
            }
        }

        // Marked last, by this build's token only: a build that stopped half-way is never served.
        if (!$lock->holds()) {
            return $this->lockLost($io, $orm);
        }
        try {
            PreviewDatabase::mark($orm->getAdapter(), $token, new \DateTimeImmutable());
        } catch (\RuntimeException $e) {
            $io->error('Not marked: ' . $e->getMessage() . '.');
            $orm->shutdown();

            return Command::FAILURE;
        }
        $orm->shutdown();
        $io->success(sprintf('Preview database %s built from the schema and the seeds.', $orm->getDatabaseName()));

        return Command::SUCCESS;
    }

    /**
     * The schema synced and the seeds run in this process, on the lock's session alone, then the
     * mark: orm:sync and orm:seed would write through pooled connections that reconnect, which
     * no lock fences (review, orm#157). A server database only; SQLite's flock ends only with
     * this process, so its steps run as commands.
     */
    private function syncSeedAndMarkOn(MysqlAdapter $writer, PinnedConnectionPool $pinned, OrmManager $orm, string $token, SymfonyStyle $io): int
    {
        try {
            // Compared under the schema lock, as orm:sync compares, so a sync that ran meanwhile is
            // seen and its DDL not run twice; the lock, the comparison and the DDL all on the lock's
            // session, so the build needs no other (review, orm#157).
            $schema = $orm->getSchemaCollector()->collect();
            $executed = (new SchemaSyncLock($orm, pool: $pinned))->run(static function () use ($writer, $pinned, $orm, $schema): array {
                $diff = (new SchemaComparator($writer, $orm->getDatabaseName(), IgnoredTables::resolve($orm->getClassDiscovery())))->compare($schema);
                if ($diff->isEmpty()) {
                    return [];
                }
                $engine = new SyncEngine($writer, new AuditLogger(ProjectRoot::get() . '/var/migrations/history'), $pinned, 'default');

                return $engine->execute($engine->buildPlan($diff));
            });
            $seeded = (new SeedRunner($writer, $orm->getClassDiscovery(), 'default'))->run();
            PreviewDatabase::mark($writer, $token, new \DateTimeImmutable());
        } catch (\Throwable $e) {
            $io->error('The build stopped: ' . rtrim($e->getMessage(), '.') . '. The database is held by this build, so it is not served; run preview:database again to rebuild it.');
            $orm->shutdown();

            return Command::FAILURE;
        }
        $orm->shutdown();
        $io->success(sprintf('Preview database %s built from the schema (%d operation(s)) and the seeds (%d table(s)).', $orm->getDatabaseName(), count($executed), count($seeded)));

        return Command::SUCCESS;
    }

    /** The build lost its lock (its session ended): it stops, unmarked, and writes nothing more. */
    private function lockLost(SymfonyStyle $io, OrmManager $orm): int
    {
        $io->error('This build lost its lock on the database (its session ended), so another run may hold it now; it stops without writing more. The database is not served until a build marks it.');
        $orm->shutdown();

        return Command::FAILURE;
    }
}
