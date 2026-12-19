<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Preview;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\Exception\ServiceUnavailableException;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Request;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Orm\Application\Service\Preview\PreviewDatabase;
use Semitexa\Orm\Application\Service\Preview\RefuseUnbuiltPreviewDatabaseListener;
use Semitexa\Orm\Application\Service\Sync\SchemaReset;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;

/** A preview serves only from a database preview:database built (tk-preview-seed-only-database). */
final class RefuseUnbuiltPreviewDatabaseListenerTest extends TestCase
{
    private string|false $appEnv;

    private string $file;

    private ?OrmManager $orm = null;

    private mixed $heldGate = null;

    protected function setUp(): void
    {
        $this->appEnv = getenv('APP_ENV');
        $this->file = sys_get_temp_dir() . '/semitexa-preview-gate-' . bin2hex(random_bytes(4)) . '.sqlite';
        // Each test starts as a fresh worker that has seen no mark; the gate held before is put back.
        $gate = new \ReflectionProperty(RefuseUnbuiltPreviewDatabaseListener::class, 'gate');
        $this->heldGate = $gate->getValue();
        $gate->setValue(null, null);
    }

    protected function tearDown(): void
    {
        putenv($this->appEnv === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnv);
        (new \ReflectionProperty(RefuseUnbuiltPreviewDatabaseListener::class, 'gate'))->setValue(null, $this->heldGate);
        $this->orm?->shutdown();
        @unlink($this->file);
    }

    #[Test]
    public function a_preview_on_a_database_it_did_not_build_answers_503_naming_the_command(): void
    {
        putenv('APP_ENV=preview');
        $this->orm()->getAdapter()->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');

        try {
            $this->listener()->handle($this->context());
            self::fail('refused');
        } catch (ServiceUnavailableException $e) {
            self::assertStringContainsString('run bin/semitexa preview:database', $e->getMessage());
            self::assertSame(RefuseUnbuiltPreviewDatabaseListener::RETRY_AFTER, $e->getRetryAfter());
        }
    }

    /** Review, orm#156: a live region's re-run reads the same database and is refused too. */
    #[Test]
    public function a_live_region_re_run_is_refused_on_an_unbuilt_database(): void
    {
        putenv('APP_ENV=preview');
        $this->orm()->getAdapter()->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        $context = $this->context();
        $context->reRun = true;

        try {
            $this->listener()->handle($context);
            self::fail('refused');
        } catch (ServiceUnavailableException $e) {
            self::assertSame(RefuseUnbuiltPreviewDatabaseListener::RETRY_AFTER, $e->getRetryAfter());
        }
    }

    #[Test]
    public function a_preview_on_its_marked_database_is_served(): void
    {
        putenv('APP_ENV=preview');
        PreviewDatabase::mark($this->orm()->getAdapter(), PreviewDatabase::startBuilding($this->orm()->getAdapter()), new \DateTimeImmutable());
        $context = $this->context();

        $this->listener()->handle($context);

        self::assertSame(['semitexa_preview_database', 'semitexa_preview_database_build'], $this->tables(), 'the check changed nothing');
    }

    #[Test]
    public function outside_a_preview_nothing_is_asked(): void
    {
        foreach (['dev', 'prod', 'test', ''] as $env) {
            putenv('APP_ENV=' . $env);
            // No connection registry is injected: asking the database would throw.
            $listener = new RefuseUnbuiltPreviewDatabaseListener();
            $listener->handle($this->context());
            self::assertNull((new \ReflectionProperty(RefuseUnbuiltPreviewDatabaseListener::class, 'gate'))->getValue(), $env);
        }
    }

    #[Test]
    public function a_database_it_cannot_read_answers_503_too(): void
    {
        putenv('APP_ENV=preview');
        $registry = new ConnectionRegistry();
        // A directory is no SQLite file: opening it fails.
        $registry->register('default', new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqlitePath: sys_get_temp_dir())));
        $listener = new RefuseUnbuiltPreviewDatabaseListener();
        (new \ReflectionProperty(RefuseUnbuiltPreviewDatabaseListener::class, 'connections'))->setValue($listener, $registry);

        try {
            $listener->handle($this->context());
            self::fail('refused');
        } catch (ServiceUnavailableException $e) {
            self::assertSame('This preview could not read its database to confirm preview:database built it.', $e->getMessage());
        }
    }

    private function listener(): RefuseUnbuiltPreviewDatabaseListener
    {
        $registry = new ConnectionRegistry();
        $registry->register('default', $this->orm());
        $listener = new RefuseUnbuiltPreviewDatabaseListener();
        (new \ReflectionProperty(RefuseUnbuiltPreviewDatabaseListener::class, 'connections'))->setValue($listener, $registry);

        return $listener;
    }

    private function context(): RequestPipelineContext
    {
        return new RequestPipelineContext(
            requestDto: new \stdClass(),
            route: (new \ReflectionClass(DiscoveredRoute::class))->newInstanceWithoutConstructor(),
            request: new Request('GET', '/', [], [], [], [], []),
        );
    }

    private function orm(): OrmManager
    {
        return $this->orm ??= new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqlitePath: $this->file));
    }

    /** @return list<string> */
    private function tables(): array
    {
        return (new SchemaReset($this->orm()->getAdapter(), 'sqlite', $this->orm()->getDatabaseName()))->tables();
    }
}
