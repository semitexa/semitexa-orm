<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Preview;

use Semitexa\Core\Attribute\AsPipelineListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Environment;
use Semitexa\Core\Exception\ServiceUnavailableException;
use Semitexa\Core\Pipeline\AuthCheck;
use Semitexa\Core\Pipeline\PipelineListenerInterface;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Orm\Application\Console\Command\PreviewDatabaseCommand;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Orm\Application\Service\Sync\SchemaReset;

/**
 * A preview serves only from a database preview:database built (operator decision
 * d-20261210-cloud-preview-shape): any other may hold a client's real rows. Until the mark is
 * there every route answers 503 with a Retry-After, naming the command; the worker keeps
 * running, so the preview serves once the build is done, with no restart and no crash loop.
 * The answer is asked again every few seconds (PreviewDatabaseGate), so a rebuild, which
 * turns the mark to building first, stops this worker serving too.
 *
 * First in the pipeline (before authorization at 0), so no listener reads the database first.
 * Outside APP_ENV preview it does nothing and asks nothing.
 */
#[AsPipelineListener(phase: AuthCheck::class, priority: -100)]
final class RefuseUnbuiltPreviewDatabaseListener implements PipelineListenerInterface
{
    public const RETRY_AFTER = 5;

    #[InjectAsReadonly]
    protected ConnectionRegistry $connections;

    #[WorkerState('Whether this worker has seen the preview mark; derived from the database, never from a request.')]
    private static ?PreviewDatabaseGate $gate = null;

    public function handle(RequestPipelineContext $context): void
    {
        // A live region's re-run is asked too: it reads the same database, and a rebuild may
        // have turned the mark to building since the request was admitted (review, orm#156). The answer
        // is held per worker, so this adds no query.
        // The same APP_ENV preview:database reads (see there for why not SandboxGuard).
        if (strtolower(trim((string) Environment::getEnvValue('APP_ENV', ''))) !== PreviewDatabaseCommand::PREVIEW) {
            return;
        }
        $gate = self::$gate ??= new PreviewDatabaseGate();
        $message = match ($gate->state($this->isMarked(...))) {
            PreviewDatabaseGate::SERVED => null,
            PreviewDatabaseGate::UNREADABLE => 'This preview could not read its database to confirm preview:database built it.',
            PreviewDatabaseGate::CHECKING => 'This preview is checking its database; try again in a moment.',
            PreviewDatabaseGate::UNBUILT => "This preview's database was not built by preview:database; run bin/semitexa preview:database and it is served within seconds.",
        };
        if ($message !== null) {
            throw new ServiceUnavailableException($message, self::RETRY_AFTER);
        }
    }

    private function isMarked(): bool
    {
        // The database preview:database builds: the default connection.
        $orm = $this->connections->manager('default');
        $tables = (new SchemaReset($orm->getAdapter(), $orm->getDriver(), $orm->getDatabaseName()))->tables();

        return PreviewDatabase::isMarked($orm->getAdapter(), $tables);
    }
}
