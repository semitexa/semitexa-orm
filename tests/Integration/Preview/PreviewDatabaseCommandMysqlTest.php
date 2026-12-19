<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Preview;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Application\Console\Command\PreviewDatabaseCommand;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Orm\Application\Service\Preview\PreviewDatabase;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Fixture\Query\BookedNightResourceModel;
use Semitexa\Orm\Tests\Support\RequiresDatabase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Review, orm#157: on MySQL, preview:database syncs, seeds and marks on the session that holds
 * its build lock, in a database of its own (the test makes one and drops it).
 */
final class PreviewDatabaseCommandMysqlTest extends TestCase
{
    use RequiresDatabase;

    private OrmManager $server;
    private ?OrmManager $preview = null;
    private string $database = '';
    private string|false $appEnv = false;

    protected function setUp(): void
    {
        $this->server = self::mysqlOrm('the build writes through a MySQL lock session');
        $this->database = 'preview_build_' . bin2hex(random_bytes(4));
        $this->server->getAdapter()->execute("CREATE DATABASE `{$this->database}`");
        $this->appEnv = getenv('APP_ENV');
    }

    protected function tearDown(): void
    {
        putenv($this->appEnv === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnv);
        $this->preview?->shutdown();
        if ($this->database !== '') {
            $this->server->getAdapter()->execute("DROP DATABASE IF EXISTS `{$this->database}`");
        }
        $this->server->shutdown();
    }

    #[Test]
    public function it_builds_and_marks_its_own_database_through_the_lock_session(): void
    {
        putenv('APP_ENV=preview');
        $env = ConnectionConfig::fromEnvironment('default');
        $discovery = new class () extends ClassDiscovery {
            public function findClassesWithAttribute(string $attributeClass): array
            {
                return $attributeClass === FromTable::class ? [BookedNightResourceModel::class] : [];
            }
        };
        $this->preview = new OrmManager($discovery, new ConnectionConfig(
            driver: 'mysql', host: $env->host, port: $env->port, database: $this->database,
            username: $env->username, password: $env->password, cliHost: $env->cliHost, cliPort: $env->cliPort,
        ));
        $registry = new ConnectionRegistry();
        $registry->register('default', $this->preview);
        $command = new PreviewDatabaseCommand();
        (new \ReflectionProperty(PreviewDatabaseCommand::class, 'connections'))->setValue($command, $registry);
        $application = new Application();
        $application->setAutoExit(false);
        $application->add($command);
        $tester = new CommandTester($command);

        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());

        $tables = array_values(array_filter(array_map(static fn (array $row): mixed => array_values($row)[0] ?? null, $this->server->getAdapter()->execute("SHOW TABLES FROM `{$this->database}`")->fetchAll()), is_string(...)));
        sort($tables);
        self::assertSame(['orm_test_booked_nights', PreviewDatabase::MARKER_TABLE, PreviewDatabase::BUILD_TABLE], $tables);
        self::assertTrue(PreviewDatabase::isMarked($this->preview->getAdapter(), $tables));
    }
}
