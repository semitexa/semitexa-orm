<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\QueryResult;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Application\Console\Command\OrmSyncCommand;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Orm\Application\Service\Sync\AuditLogger;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Domain\Enum\DdlOperationType;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\Domain\Model\ExecutionPlan;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Fixture\Schema\SharedColumnBaseModel;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * tk-orm-sync-loses-its-history-on-a-read-only-project: orm:sync changed the database, wrote no history of it and
 * said "Executed 2 operation(s)".
 */
final class SyncHistoryTest extends TestCase
{
    private const TWO = ['CREATE TABLE a (id INT)', 'CREATE TABLE b (id INT)'];

    private string $dir;

    private string|false $errorLog;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/semitexa-sync-history-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/a-file', '');
        $this->errorLog = ini_set('error_log', $this->dir . '/error.log');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->errorLog);
        foreach ([...(glob($this->dir . '/history/*') ?: []), ...(glob($this->dir . '/*.*') ?: []), $this->dir . '/a-file'] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir . '/history');
        rmdir($this->dir);
    }

    #[Test]
    public function what_was_run_is_kept_as_json_and_as_sql(): void
    {
        self::assertCount(2, $this->engine('history')->execute(self::plan(self::TWO)));

        self::assertSame(self::TWO, $this->history());
        self::assertSame('', $this->said());
    }

    /** Nothing can be made under a file, by root either: it stands for a project mounted read-only. */
    #[Test]
    public function a_history_that_cannot_be_written_is_said_with_the_sql(): void
    {
        self::assertCount(2, $this->engine('a-file/history')->execute(self::plan(self::TWO)), 'the database has them');

        $said = $this->said();
        self::assertStringContainsString("The schema was changed, and its history could not be written to '{$this->dir}/a-file/history'", $said);
        foreach (self::TWO as $sql) {
            self::assertStringContainsString("[Semitexa] {$sql};\n", $said);
        }
    }

    /** PHP may write its errors to a file, and whoever ran the command would not know of them. */
    #[Test]
    public function it_is_said_on_stderr_too_when_the_error_log_is_a_file(): void
    {
        $command = new AuditLogger($this->dir . '/a-file/history', $this->dir . '/stderr.txt');
        $command->log(array_values(self::plan(self::TWO)->getOperations()));

        self::assertSame(
            "The schema was changed, and its history could not be written to '{$this->dir}/a-file/history': let this user write there. The statements that were run:\n" . implode(";\n", self::TWO) . ";\n",
            file_get_contents($this->dir . '/stderr.txt'),
        );
        self::assertSame(3, substr_count($this->said(), '[Semitexa] '));

        unlink($this->dir . '/stderr.txt');
        ini_set('error_log', '');
        $command->log(array_values(self::plan(['SELECT 1'])->getOperations()));
        self::assertFileDoesNotExist($this->dir . '/stderr.txt', 'the error log is STDERR itself then: not said twice');
    }

    /** One of the two files is not the whole history. */
    #[Test]
    #[TestWith(['json'])]
    #[TestWith(['sql'])]
    public function one_file_that_cannot_be_written_is_enough_to_say_it(string $refused): void
    {
        $wrapper = new class {
            public static string $refused = '';

            /** @var resource|null */
            public $context;

            public function stream_open(string $path): bool
            {
                return !str_ends_with($path, '.' . self::$refused);
            }

            public function stream_write(string $data): int
            {
                return strlen($data);
            }

            /** @return array{mode: int} a directory */
            public function url_stat(): array
            {
                return ['mode' => 0040755];
            }
        };
        $wrapper::$refused = $refused;
        stream_wrapper_register('synchistory', $wrapper::class);
        try {
            (new AuditLogger('synchistory://history', $this->dir . '/stderr.txt'))->log(array_values(self::plan(self::TWO)->getOperations()));
        } finally {
            stream_wrapper_unregister('synchistory');
        }

        self::assertStringContainsString(self::TWO[1], $this->said());
    }

    /** MySQL commits each statement by itself: those before the refused one are there. */
    #[Test]
    public function a_plan_that_stops_half_way_on_mysql_keeps_the_history_of_its_first_half(): void
    {
        $adapter = $this->createStub(DatabaseAdapterInterface::class);
        $adapter->method('execute')->willReturnCallback(static fn (string $sql): QueryResult => str_contains($sql, 'broken') ? throw new \PDOException('no') : new QueryResult([], 0, '0'));

        self::assertStringContainsString('no', $this->stopped(new SyncEngine($adapter, new AuditLogger($this->dir . '/history'))));
        self::assertSame(self::TWO, $this->history());
    }

    #[Test]
    public function a_plan_that_sqlite_took_back_whole_has_no_history(): void
    {
        self::assertStringContainsString('syntax error', $this->stopped($this->engine('history')));

        self::assertSame([], glob($this->dir . '/history/*'));
    }

    #[Test]
    public function a_plan_that_cannot_be_saved_to_a_file_stops_the_sync_before_it_changes_anything(): void
    {
        $discovery = $this->createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn([SharedColumnBaseModel::class]);
        $registry = new ConnectionRegistry();
        $registry->register('default', new OrmManager($discovery, new ConnectionConfig(driver: 'sqlite', sqlitePath: $this->dir . '/app.sqlite')));
        $command = new OrmSyncCommand();
        (new \ReflectionProperty(OrmSyncCommand::class, 'connections'))->setValue($command, $registry);
        $tester = new CommandTester($command);

        self::assertSame(Command::FAILURE, $tester->execute(['--output' => $this->dir . '/a-file/plan.sql']), $tester->getDisplay());
        self::assertStringContainsString('the database was not changed', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        $tables = (new \PDO('sqlite:' . $this->dir . '/app.sqlite'))->query("SELECT name FROM sqlite_master WHERE name = 'shared_column_items'");
        self::assertSame([], $tables === false ? null : $tables->fetchAll());
    }

    private function engine(string $history): SyncEngine
    {
        return new SyncEngine(new SqliteAdapter('sqlite::memory:'), new AuditLogger($this->dir . '/' . $history, $this->dir . '/stderr.txt'));
    }

    private function stopped(SyncEngine $engine): string
    {
        try {
            $engine->execute(self::plan([...self::TWO, 'CREATE broken']));
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        self::fail('The third statement was not refused.');
    }

    /** @param list<string> $statements */
    private static function plan(array $statements): ExecutionPlan
    {
        $plan = new ExecutionPlan();
        foreach ($statements as $sql) {
            $plan->addOperation(new DdlOperation($sql, DdlOperationType::CreateTable, 'x', false, 'made'));
        }

        return $plan;
    }

    /** @return list<string> the statements both files of the one run name */
    private function history(): array
    {
        [$json, $sql] = [glob($this->dir . '/history/*_sync.json') ?: [], glob($this->dir . '/history/*_sync.sql') ?: []];
        self::assertSame([1, 1], [count($json), count($sql)]);
        $kept = json_decode((string) file_get_contents($json[0]), true);
        self::assertIsArray($kept);
        self::assertIsArray($kept['operations']);
        $statements = [];
        foreach (array_column($kept['operations'], 'sql') as $statement) {
            self::assertIsString($statement);
            self::assertStringContainsString($statement . ";\n", (string) file_get_contents($sql[0]));
            $statements[] = $statement;
        }
        self::assertSame(count($statements), $kept['operations_count']);

        return $statements;
    }

    private function said(): string
    {
        return (string) @file_get_contents($this->dir . '/error.log');
    }
}
