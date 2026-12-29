<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Application\Service\Schema\SchemaComparator;
use Semitexa\Orm\Attribute\BelongsTo;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Domain\Enum\ForeignKeyAction;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Domain\Model\DdlOperation;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Support\RequiresDatabase;

#[FromTable(name: 'twin_image')]
final readonly class TwinImage
{
    public function __construct(#[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id) {}
}

#[FromTable(name: 'twin_user')]
final readonly class TwinUser
{
    public function __construct(#[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id) {}
}

#[FromTable(name: 'twin_user_profile')]
final readonly class TwinUserProfile
{
    public function __construct(#[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id) {}
}

/** fk_twin_user_profile_image_id */
#[FromTable(name: 'twin_user')]
final readonly class TwinUserWithAnImage
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'profile_image_id', type: MySqlType::Bigint, nullable: true)] public ?int $profile_image_id = null,
        #[BelongsTo(target: TwinImage::class, foreignKey: 'profile_image_id')] public ?TwinImage $image = null,
    ) {}
}

/** fk_twin_user_profile_image_id as well */
#[FromTable(name: 'twin_user_profile')]
final readonly class TwinUserProfileWithAnImage
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'image_id', type: MySqlType::Bigint, nullable: true)] public ?int $image_id = null,
        #[BelongsTo(target: TwinImage::class, foreignKey: 'image_id')] public ?TwinImage $image = null,
    ) {}
}

/** One release later: the profile goes with its image. */
#[FromTable(name: 'twin_user_profile')]
final readonly class TwinUserProfileGoesWithItsImage
{
    public function __construct(
        #[PrimaryKey(strategy: 'auto')] #[Column(type: MySqlType::Bigint)] public ?int $id,
        #[Column(name: 'image_id', type: MySqlType::Bigint, nullable: true)] public ?int $image_id = null,
        #[BelongsTo(target: TwinImage::class, foreignKey: 'image_id', onDelete: ForeignKeyAction::Cascade)] public ?TwinImage $image = null,
    ) {}
}

/** A key's name is made of its table and its column, and two can come out the same: one of them was never made. */
final class ForeignKeysOfOneNameTest extends TestCase
{
    use RequiresDatabase;

    private const TABLES = ['twin_user', 'twin_user_profile', 'twin_image'];
    private const ASIDE = ['twin_aside_a', 'twin_aside_b', 'twin_aside_c'];
    private const NAME = 'fk_twin_user_profile_image_id';
    private const BASE = [TwinImage::class, TwinUser::class, TwinUserProfile::class];
    private const BOTH = [TwinImage::class, TwinUserWithAnImage::class, TwinUserProfileWithAnImage::class];

    private OrmManager $orm;

    protected function tearDown(): void
    {
        if (isset($this->orm)) {
            foreach ([...self::ASIDE, ...self::TABLES] as $table) {
                $this->orm->getAdapter()->execute("DROP TABLE IF EXISTS {$table}");
            }
            $this->orm->shutdown();
        }
    }

    /**
     * @param list<class-string> $before
     * @param list<string>       $there  the keys made before
     */
    #[Test]
    #[TestWith(['sqlite', [], []])]
    #[TestWith(['sqlite', self::BASE, []])]
    #[TestWith(['sqlite', [TwinImage::class, TwinUser::class, TwinUserProfileWithAnImage::class], ['twin_user_profile.image_id']])]
    #[TestWith(['sqlite', [TwinImage::class, TwinUserWithAnImage::class, TwinUserProfile::class], ['twin_user.profile_image_id']])]
    #[TestWith(['mysql', [], []])]
    #[TestWith(['mysql', self::BASE, []])]
    #[TestWith(['mysql', [TwinImage::class, TwinUser::class, TwinUserProfileWithAnImage::class], ['twin_user_profile.image_id']])]
    #[TestWith(['mysql', [TwinImage::class, TwinUserWithAnImage::class, TwinUserProfile::class], ['twin_user.profile_image_id']])]
    public function both_are_made_and_the_one_that_is_there_stays(string $driver, array $before, array $there): void
    {
        $this->database($driver);
        if ($before !== []) {
            $this->sync($before);
        }
        $first = $this->keys();
        self::assertSame($there, array_keys($first));

        $done = $this->sync(self::BOTH);
        $both = $this->keys();

        self::assertSame(['twin_user.profile_image_id', 'twin_user_profile.image_id'], array_keys($both));
        self::assertSame($first, array_intersect_key($both, $first));
        self::assertSame([true, 0], [$done !== [], count(array_filter($done, static fn (string $what): bool => str_starts_with($what, 'Drop')))]);
        self::assertSame([], $this->sync(self::BOTH), 'nothing is left to do');
        self::assertSame([], $this->sync(array_reverse(self::BOTH)), 'in whatever order the classes are found');
    }

    /** @param list<class-string> $code */
    #[Test]
    #[TestWith([[TwinImage::class, TwinUser::class, TwinUserProfileWithAnImage::class], 'twin_user_profile.image_id'])]
    #[TestWith([[TwinImage::class, TwinUserWithAnImage::class, TwinUserProfile::class], 'twin_user.profile_image_id'])]
    public function one_goes_and_the_other_stays_under_its_name(array $code, string $stays): void
    {
        $this->database('mysql');
        $this->sync(self::BOTH);
        $both = $this->keys();
        self::assertEqualsCanonicalizing([self::NAME, self::NAME . '_'], array_map(static fn (string $name): string => substr($name, 0, strlen(self::NAME) + 1), $both));

        $this->sync($code, allowDestructive: true); // marks the column
        $this->sync($code, allowDestructive: true);

        self::assertSame([$stays => $both[$stays] ?? 'none'], $this->keys());
        self::assertSame([], $this->sync($code, allowDestructive: true));
    }

    #[Test]
    public function a_table_put_aside_takes_the_name_of_its_key_along(): void
    {
        $this->database('mysql');
        $code = [TwinImage::class, TwinUser::class, TwinUserProfileWithAnImage::class];
        $names = [];
        foreach ([...self::ASIDE, null] as $aside) {
            $this->sync($code, allowDestructive: true);
            $names[] = $this->keys()['twin_user_profile.image_id'] ?? 'none';
            self::assertSame([], $this->sync($code, allowDestructive: true), 'nothing is left to do');
            if ($aside !== null) {
                $this->orm->getAdapter()->execute("RENAME TABLE twin_user_profile TO {$aside}");
            }
        }

        self::assertSame([self::NAME, 4, false], [$names[0], count(array_unique($names)), in_array('none', $names, true)]);
        self::assertSame(array_slice($names, 0, 3), $this->names("SELECT CONSTRAINT_NAME AS name FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('" . implode("', '", self::ASIDE) . "') AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME"), 'it is left alone, and so is its key');
    }

    #[Test]
    public function another_definition_of_the_one_named_apart_replaces_only_it(): void
    {
        $this->database('mysql');
        $this->sync(self::BOTH);
        $before = $this->keys();
        $code = [TwinImage::class, TwinUserWithAnImage::class, TwinUserProfileGoesWithItsImage::class];
        $done = $this->sync($code);
        $after = $this->keys();

        self::assertSame(["Replace FK constraint '{$before['twin_user_profile.image_id']}' on 'twin_user_profile'.image_id with '{$after['twin_user_profile.image_id']}': ON DELETE: SET NULL → CASCADE"], $done);
        self::assertSame(['twin_user.profile_image_id'], array_keys(array_intersect_assoc($before, $after)), 'the other one keeps its name');
        self::assertCount(2, $after);
        self::assertSame([], $this->sync($code, allowDestructive: true));
    }

    /** SQLite has no names for them: these are made up for the message. */
    #[Test]
    public function on_sqlite_both_are_named_when_the_code_has_neither(): void
    {
        $this->database('sqlite');
        $this->sync(self::BOTH);

        $plan = $this->orm->getSyncEngine()->buildPlan($this->orm->getSchemaComparator()->compare($this->code(self::BASE)));

        self::assertStringContainsString("foreign key '" . self::NAME . "' of 'twin_user', still in force", $plan->getSummary());
        self::assertStringContainsString("foreign key '" . self::NAME . "' of 'twin_user_profile', still in force", $plan->getSummary());
    }

    private function database(string $driver): void
    {
        $this->orm = $driver === 'sqlite'
            ? new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true))
            : self::mysqlOrm('the names of foreign keys are unique in its databases');
        foreach ([...self::ASIDE, ...self::TABLES] as $table) {
            $this->orm->getAdapter()->execute("DROP TABLE IF EXISTS {$table}");
        }
    }

    /**
     * @param list<class-string> $code
     * @return list<string> what was done
     */
    private function sync(array $code, bool $allowDestructive = false): array
    {
        $schema = $this->code($code);
        if ($this->orm->getDriver() === 'sqlite') {
            $diff = $this->orm->getSchemaComparator()->compare($schema);
        } else {
            // The code knows three tables: any other of a shared database would read as one to mark for a drop.
            $others = array_diff($this->names('SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'), self::TABLES);
            $diff = (new SchemaComparator($this->orm->getAdapter(), $this->names('SELECT DATABASE() AS name')[0] ?? '', $others))->compare($schema);
        }
        $engine = $this->orm->getSyncEngine();

        return array_values(array_map(static fn (DdlOperation $done): string => $done->description, $engine->execute($engine->buildPlan($diff), $allowDestructive)));
    }

    /**
     * @param list<class-string> $code
     * @return array<string, \Semitexa\Orm\Domain\Model\TableDefinition>
     */
    private function code(array $code): array
    {
        $discovery = $this->createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn($code);

        return (new SchemaCollector($discovery, $this->orm->getDriver()))->collect();
    }

    /** @return array<string, string> the names of the foreign keys, by table and column */
    private function keys(): array
    {
        $keys = [];
        foreach (['twin_user', 'twin_user_profile'] as $table) {
            $rows = $this->orm->getDriver() === 'sqlite'
                ? "SELECT \"from\" || ' has no name' AS name FROM pragma_foreign_key_list('{$table}')"
                : "SELECT CONCAT(COLUMN_NAME, ' ', CONSTRAINT_NAME) AS name FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND REFERENCED_TABLE_NAME = 'twin_image'";
            foreach ($this->names($rows) as $key) {
                [$column, $name] = explode(' ', $key, 2);
                $keys["{$table}.{$column}"] = $name;
            }
        }

        return $keys;
    }

    /** @return list<string> */
    private function names(string $sql): array
    {
        return array_map(static fn (array $row): string => is_string($row['name']) ? $row['name'] : '', array_values($this->orm->getAdapter()->query($sql)->fetchAll()));
    }
}
