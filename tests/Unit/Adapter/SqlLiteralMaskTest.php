<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Adapter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Orm\Adapter\QueryRecorder;
use Semitexa\Orm\Adapter\SlowQueryLog;
use Semitexa\Orm\Adapter\SqlLiteralMask;
use Semitexa\Orm\Application\Service\Transaction\SingleConnectionAdapter;

/**
 * A value written into SQL text reached traces and the slow-query log as it
 * was: only bindings went through redaction. The recorder and the slow log
 * now keep the text with its quoted literals masked.
 */
final class SqlLiteralMaskTest extends TestCase
{
    /** @var array<string, mixed> process-global state as the test found it */
    private array $before = [];

    protected function setUp(): void
    {
        $this->before = [
            'env' => getenv('DB_SLOW_QUERY_MS'),
            'logger' => self::statics(StaticLoggerBridge::class),
            'recorder' => self::statics(QueryRecorder::class),
            'slow' => self::statics(SlowQueryLog::class),
        ];
    }

    protected function tearDown(): void
    {
        $env = $this->before['env'];
        is_string($env) ? putenv('DB_SLOW_QUERY_MS=' . $env) : putenv('DB_SLOW_QUERY_MS');
        foreach (['logger' => StaticLoggerBridge::class, 'recorder' => QueryRecorder::class, 'slow' => SlowQueryLog::class] as $key => $class) {
            $saved = $this->before[$key];
            self::assertIsArray($saved);
            foreach ($saved as $name => $value) {
                (new \ReflectionProperty($class, (string) $name))->setValue(null, $value);
            }
        }
    }

    /**
     * @param class-string $class
     * @return array<string, mixed>
     */
    private static function statics(string $class): array
    {
        $values = [];
        foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
            $values[$property->getName()] = $property->getValue();
        }

        return $values;
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function statements(): iterable
    {
        yield 'a string literal' => [
            "SELECT * FROM users WHERE api_key = 'sk-live-123' AND id = 7",
            false,
            "SELECT * FROM users WHERE api_key = '?' AND id = 7",
        ];
        yield 'a doubled quote stays inside its literal' => [
            "UPDATE notes SET body = 'it''s secret' WHERE id = :id",
            false,
            "UPDATE notes SET body = '?' WHERE id = :id",
        ];
        yield 'MySQL: a backslash that cannot change the literals is read either way' => [
            "SELECT 1 FROM t WHERE a = 'C:\\\\dir' AND b = ?",
            true,
            "SELECT 1 FROM t WHERE a = '?' AND b = ?",
        ];
        // verify:accept-test-change a backslash-escaped quote now reads two ways (NO_BACKSLASH_ESCAPES), so the statement is outlined, fail-closed (CodeRabbit, orm#134)
        yield 'MySQL: a backslash-escaped quote is outlined, the session may not escape' => [
            "SELECT 1 FROM t WHERE a = 'x\\'still secret' AND b = ?",
            true,
            'SELECT t /* not shown: a quoted literal is not closed */',
        ];
        yield 'MySQL with NO_BACKSLASH_ESCAPES: the two readings disagree, nothing after is kept' => [
            "SELECT 'a\\', 'sk_live_abc' -- 'closing quote",
            true,
            'SELECT /* not shown: a quoted literal is not closed */',
        ];
        yield 'SQLite: a bracket name is an identifier, an apostrophe in it opens nothing' => [
            "SELECT 1 AS [a'b], 'sk_live_abc' AS [cd] FROM [t]",
            false,
            "SELECT 1 AS '?', '?' AS [cd] FROM [t]",
        ];
        yield 'MySQL: a double-quoted string is a literal' => [
            'SELECT * FROM `users` WHERE `token` = "abc"',
            true,
            "SELECT * FROM `users` WHERE `token` = '?'",
        ];
        yield 'standard SQL: a double-quoted name is an identifier' => [
            'SELECT "token" FROM "users" WHERE "token" = \'abc\'',
            false,
            'SELECT "token" FROM "users" WHERE "token" = \'?\'',
        ];
        yield 'a quote inside a quoted identifier opens nothing' => [
            "SELECT `it's` FROM t WHERE x = 'v'",
            true,
            "SELECT `it's` FROM t WHERE x = '?'",
        ];
        yield 'comments are copied, a quote in them opens nothing' => [
            "SELECT 1 -- don't\nFROM t /* it's */ WHERE a = 'v' # isn't\n",
            true,
            "SELECT 1 -- don't\nFROM t /* it's */ WHERE a = '?' # isn't\n",
        ];
        yield 'numbers and placeholders stay' => [
            'SELECT * FROM t WHERE a = 1.5 AND b IN (:in0, :in1) AND c = ? LIMIT 10',
            false,
            'SELECT * FROM t WHERE a = 1.5 AND b IN (:in0, :in1) AND c = ? LIMIT 10',
        ];
        yield 'a literal never closed keeps only the keyword and the table' => [
            "SELECT * FROM users WHERE password = 'hunter2",
            false,
            'SELECT users /* not shown: a quoted literal is not closed */',
        ];
        yield 'a closed literal before the open one is not read back as the table' => [
            "SELECT 'rotated from sk_live_abc123' AS note, 'oops",
            false,
            'SELECT /* not shown: a quoted literal is not closed */',
        ];
        yield 'MySQL: `--` with no space after is minus, not a comment' => [
            "SELECT * FROM t WHERE x = 1--'sk-live-abc'",
            true,
            "SELECT * FROM t WHERE x = 1--'?'",
        ];
        yield 'MySQL: an executable comment is scanned as SQL' => [
            "SELECT * FROM t WHERE 1 /*!50000 AND api_key = 'sk-live-abc' */ /*+ BKA(t) */",
            true,
            "SELECT * FROM t WHERE 1 /*!50000 AND api_key = '?' */ /*+ BKA(t) */",
        ];
        yield 'standard SQL: a double-quoted text that is not a plain name is masked' => [
            'SELECT count(*) FROM t WHERE api_key = "sk-live-abc"',
            false,
            "SELECT count(*) FROM t WHERE api_key = '?'",
        ];
        yield 'a table named after the open quote is not read from the literal' => [
            "INSERT INTO audit (note) VALUES ('FROM secrets",
            false,
            'INSERT audit /* not shown: a quoted literal is not closed */',
        ];
    }

    #[Test]
    #[DataProvider('statements')]
    public function quoted_literals_are_masked(string $sql, bool $mysql, string $expected): void
    {
        self::assertSame($expected, SqlLiteralMask::mask($sql, $mysql));
    }

    #[Test]
    public function the_mask_is_not_a_positional_placeholder(): void
    {
        $masked = SqlLiteralMask::mask("SELECT * FROM t WHERE note = 'why?' AND email = ?");

        // One `?` outside quotes, as before: a bare `?` would shift every
        // binding after it onto the wrong column.
        self::assertSame(1, preg_match_all("/\\?(?=(?:[^']*'[^']*')*[^']*$)/", $masked));
    }

    #[Test]
    public function the_recorder_keeps_the_masked_text_and_hands_it_to_the_observer(): void
    {
        QueryRecorder::start();
        $seen = [];
        QueryRecorder::observe(static function (string $sql) use (&$seen): void {
            $seen[] = $sql;
        });

        QueryRecorder::record("SELECT * FROM users WHERE token = \"t0k\" AND id = :id", ['id' => 1], 1.0, mysqlQuoting: true);

        $expected = "SELECT * FROM users WHERE token = '?' AND id = :id";
        self::assertSame([$expected], $seen);
        self::assertSame([['sql' => $expected, 'params' => ['id' => 1], 'timeMs' => 1.0]], QueryRecorder::drain());
    }

    #[Test]
    public function a_transactions_connection_masks_by_its_own_driver(): void
    {
        QueryRecorder::start();
        // SQLite reads "sk" as a string when no column has that name; MySQL
        // always does. The same statement on a connection whose driver is
        // MySQL is masked, on SQLite the plain name is kept as a name.
        $sqlite = new \PDO('sqlite::memory:');
        $mysql = new class ('sqlite::memory:') extends \PDO {
            public function getAttribute(int $attribute): mixed
            {
                return $attribute === \PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
            }
        };

        (new SingleConnectionAdapter($mysql, '8.0.0'))->query('SELECT "sk"');
        (new SingleConnectionAdapter($sqlite, '3.45.0'))->query('SELECT "sk"');

        self::assertSame(["SELECT '?'", 'SELECT "sk"'], array_column(QueryRecorder::drain(), 'sql'));
    }

    #[Test]
    public function the_slow_query_log_writes_the_masked_text(): void
    {
        $logger = new class () implements LoggerInterface {
            /** @var list<array{message: string, context: array<string, mixed>}> */
            public array $warnings = [];

            public function warning(string $message, array $context = []): void
            {
                $this->warnings[] = ['message' => $message, 'context' => $context];
            }

            public function error(string $message, array $context = []): void
            {
            }

            public function critical(string $message, array $context = []): void
            {
            }

            public function info(string $message, array $context = []): void
            {
            }

            public function notice(string $message, array $context = []): void
            {
            }

            public function debug(string $message, array $context = []): void
            {
            }
        };
        StaticLoggerBridge::set($logger);
        putenv('DB_SLOW_QUERY_MS=1');
        SlowQueryLog::resetForTests();

        SlowQueryLog::maybeLog("SELECT * FROM users WHERE api_key = 'sk-live-123'", 50.0);

        self::assertCount(1, $logger->warnings);
        self::assertSame("SELECT * FROM users WHERE api_key = '?'", $logger->warnings[0]['context']['sql'] ?? null);
    }
}
