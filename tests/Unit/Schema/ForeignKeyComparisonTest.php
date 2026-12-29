<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Domain\Enum\ForeignKeyAction;
use Semitexa\Orm\Domain\Model\ForeignKeyDefinition;
use Semitexa\Orm\Domain\Model\SchemaDiff;
use Semitexa\Orm\Domain\Model\TableDefinition;

/** What is done about the foreign keys of the code and of the database, on every driver. */
final class ForeignKeyComparisonTest extends TestCase
{
    private const NAME = 'fk_user_profile_image_id';
    /** user.profile_image_id under a name of its own */
    private const USER_APART = self::NAME . '_c3a5b0bb';
    /** user_profile.image_id under a name of its own */
    private const PROFILE_APART = self::NAME . '_963e6295';
    private const PROFILE_APART_AGAIN = self::NAME . '_7c93cdb3';

    /** @return iterable<string, array{list<string>, list<array{name: string, table: string, column: string, referencedTable: string, referencedColumn: string, onDelete: string, onUpdate: string}>, list<string>}> */
    public static function keys(): iterable
    {
        yield 'none is there' => [['user.profile_image_id'], [], ['+ ' . self::NAME . ' user']];
        yield 'it is there' => [['user.profile_image_id'], [self::there('user', 'profile_image_id')], []];
        yield 'it points at another table' => [['user.profile_image_id'], [self::there('user', 'profile_image_id', referencedTable: 'picture')], ['~ ' . self::NAME . ' user, ' . self::USER_APART . ', to: picture.id → image.id']];
        yield 'it points at another column' => [['user.profile_image_id'], [self::there('user', 'profile_image_id', referencedColumn: 'uuid')], ['~ ' . self::NAME . ' user, ' . self::USER_APART . ', to: image.uuid → image.id']];
        yield 'it does something else on a delete' => [['user.profile_image_id'], [self::there('user', 'profile_image_id', onDelete: 'RESTRICT')], ['~ ' . self::NAME . ' user, ' . self::USER_APART . ', ON DELETE: RESTRICT → SET NULL']];
        yield 'it does something else on an update' => [['user.profile_image_id'], [self::there('user', 'profile_image_id', onUpdate: 'RESTRICT')], ['~ ' . self::NAME . ' user, ' . self::USER_APART . ', ON UPDATE: RESTRICT → CASCADE']];
        yield 'it does two other things' => [['user.profile_image_id'], [self::there('user', 'profile_image_id', onDelete: 'cascade', onUpdate: 'no action')], ['~ ' . self::NAME . ' user, ' . self::USER_APART . ', ON DELETE: CASCADE → SET NULL, ON UPDATE: NO ACTION → CASCADE']];
        yield 'its column, its name and its rules in other letters' => [['user.Profile_Image_Id'], [self::there('user', 'profile_image_id', onDelete: 'set null', onUpdate: 'cascade')], []];
        yield 'its name there in other letters' => [['user.profile_image_id'], [self::there('user', 'profile_image_id', name: 'FK_User_Profile_Image_ID')], []];
        yield 'its name apart there, its column in other letters now' => [['user.profile_image_id', 'user_profile.Image_ID'], [self::there('user', 'profile_image_id'), self::there('user_profile', 'image_id', name: 'fk_user_profile_image_id_963e6295')], []];
        yield 'two of one table' => [['user.profile_image_id', 'user.cover_image_id'], [], ['+ ' . self::NAME . ' user', '+ fk_user_cover_image_id user']];
        yield 'the code has it no more' => [[], [self::there('user', 'profile_image_id')], ['- ' . self::NAME . ' user']];
        yield 'it is of a table that is not to be touched' => [[], [self::there('left_alone', 'image_id')], []];
        yield 'it comes with its new table' => [['made_with_its_keys.image_id'], [], []];

        yield 'two new ones of one name' => [['user.profile_image_id', 'user_profile.image_id'], [], ['+ ' . self::NAME . ' user', '+ ' . self::PROFILE_APART . ' user_profile']];
        yield 'two new ones, found the other way round' => [['user_profile.image_id', 'user.profile_image_id'], [], ['+ ' . self::NAME . ' user_profile', '+ ' . self::USER_APART . ' user']];
        yield 'the first is there' => [['user.profile_image_id', 'user_profile.image_id'], [self::there('user', 'profile_image_id')], ['+ ' . self::PROFILE_APART . ' user_profile']];
        yield 'the second is there' => [['user.profile_image_id', 'user_profile.image_id'], [self::there('user_profile', 'image_id')], ['+ ' . self::USER_APART . ' user']];
        yield 'both are there' => [['user.profile_image_id', 'user_profile.image_id'], [self::there('user', 'profile_image_id'), self::there('user_profile', 'image_id', name: self::PROFILE_APART)], []];
        yield 'both are there without names, as on SQLite' => [['user.profile_image_id', 'user_profile.image_id'], [self::there('user', 'profile_image_id'), self::there('user_profile', 'image_id')], []];
        yield 'the code has neither any more, as on SQLite' => [[], [self::there('user', 'profile_image_id'), self::there('user_profile', 'image_id')], ['- ' . self::NAME . ' user', '- ' . self::NAME . ' user_profile']];
        yield 'the name is that of a key the code has no more' => [['user_profile.image_id'], [self::there('user', 'profile_image_id')], ['- ' . self::NAME . ' user', '+ ' . self::PROFILE_APART . ' user_profile']];
        yield 'the name is that of a table left alone' => [['user_profile.image_id'], [self::there('left_alone', 'image_id', name: self::NAME)], ['+ ' . self::PROFILE_APART . ' user_profile']];
        yield 'its name apart is another key\'s' => [['user.profile_image_id', 'user.profile_image_id_963e6295', 'user_profile.image_id'], [self::there('user', 'profile_image_id'), self::there('user', 'profile_image_id_963e6295')], ['+ ' . self::PROFILE_APART_AGAIN . ' user_profile']];
        yield 'its name apart is that of a table left alone' => [['user.profile_image_id', 'user_profile.image_id'], [self::there('user', 'profile_image_id'), self::there('left_alone', 'image_id', name: self::PROFILE_APART)], ['+ ' . self::PROFILE_APART_AGAIN . ' user_profile']];
        yield 'three of its names are other keys\'' => [['user.profile_image_id', 'user.profile_image_id_963e6295', 'user.profile_image_id_7c93cdb3', 'user_profile.image_id'], [self::there('user', 'profile_image_id'), self::there('user', 'profile_image_id_963e6295'), self::there('user', 'profile_image_id_7c93cdb3')], ['+ ' . self::NAME . '_70cc69e8 user_profile']];
        yield 'it has the fourth of its names' => [['user.profile_image_id', 'user_profile.image_id'], [self::there('user', 'profile_image_id'), self::there('user_profile', 'image_id', name: self::NAME . '_70cc69e8')], []];
        yield 'it has the third of its names' => [['user.profile_image_id', 'user_profile.image_id'], [self::there('user', 'profile_image_id'), self::there('user_profile', 'image_id', name: self::PROFILE_APART_AGAIN)], []];
        yield 'the one named apart is alone' => [['user_profile.image_id'], [self::there('user_profile', 'image_id', name: self::PROFILE_APART)], []];
        yield 'the one named apart does something else' => [['user_profile.image_id'], [self::there('user_profile', 'image_id', onDelete: 'CASCADE', name: self::PROFILE_APART)], ['~ ' . self::PROFILE_APART . ' user_profile, ' . self::NAME . ', ON DELETE: CASCADE → SET NULL']];
        yield 'the one named apart does something else, and the usual name is taken' => [['user.profile_image_id', 'user_profile.image_id'], [self::there('user', 'profile_image_id'), self::there('user_profile', 'image_id', onDelete: 'CASCADE', name: self::PROFILE_APART)], ['~ ' . self::PROFILE_APART . ' user_profile, ' . self::PROFILE_APART_AGAIN . ', ON DELETE: CASCADE → SET NULL']];
        yield 'one does something else and a new one is of its name' => [['user.profile_image_id', 'user_profile.image_id'], [self::there('user', 'profile_image_id', onDelete: 'CASCADE')], ['~ ' . self::NAME . ' user, ' . self::USER_APART . ', ON DELETE: CASCADE → SET NULL', '+ ' . self::PROFILE_APART . ' user_profile']];
        yield 'one key under both names' => [['user_profile.image_id'], [self::there('user_profile', 'image_id'), self::there('user_profile', 'image_id', name: self::PROFILE_APART)], ['- ' . self::PROFILE_APART . ' user_profile']];
        yield 'of its two names, the second is the key of now' => [['user_profile.image_id'], [self::there('user_profile', 'image_id', onDelete: 'CASCADE'), self::there('user_profile', 'image_id', name: self::PROFILE_APART)], ['- ' . self::NAME . ' user_profile']];
        yield 'of its two names, neither is the key of now' => [['user_profile.image_id'], [self::there('user_profile', 'image_id', onDelete: 'CASCADE'), self::there('user_profile', 'image_id', onDelete: 'RESTRICT', name: self::PROFILE_APART)], ['~ ' . self::NAME . ' user_profile, fk_user_profile_image_id_7c93cdb3, ON DELETE: CASCADE → SET NULL', '- ' . self::PROFILE_APART . ' user_profile']];
        yield 'two names that differ in their letters only' => [['User.profile_image_id', 'user_profile.image_id'], [], ['+ fk_User_profile_image_id User', '+ ' . self::PROFILE_APART . ' user_profile']];
        yield 'two names that differ in their letters only, the other way round' => [['user_profile.image_id', 'User.profile_image_id'], [], ['+ ' . self::NAME . ' user_profile', '+ fk_User_profile_image_id_d5085aad User']];
        yield 'two tables that differ in their letters only' => [['User.image_id', 'user.image_id'], [self::there('User', 'image_id')], ['+ fk_user_image_id_72a77a15 user']];
        yield 'a name of ours with more after it is not ours' => [['user_profile.image_id'], [self::there('user_profile', 'image_id', name: self::PROFILE_APART . '0')], ['- ' . self::PROFILE_APART . '0' . ' user_profile', '+ ' . self::NAME . ' user_profile']];
        yield 'a name of ours with more before it is not ours' => [['user_profile.image_id'], [self::there('user_profile', 'image_id', name: 'my_' . self::PROFILE_APART)], ['- ' . 'my_' . self::PROFILE_APART . ' user_profile', '+ ' . self::NAME . ' user_profile']];
        yield 'a name with a word for a mark is not ours' => [['user_profile.image_id'], [self::there('user_profile', 'image_id', name: self::NAME . '_somebody')], ['- ' . self::NAME . '_somebody' . ' user_profile', '+ ' . self::NAME . ' user_profile']];
        yield 'a name of digits only is not ours' => [['user_profile.image_id'], [self::there('user_profile', 'image_id', name: '123')], ['- ' . '123' . ' user_profile', '+ ' . self::NAME . ' user_profile']];
        yield 'a key named by hand is not ours' => [['user.profile_image_id'], [self::there('user', 'profile_image_id', name: 'image_of_a_user')], ['- image_of_a_user user', '+ ' . self::NAME . ' user']];

        // MySQL has room for 64 characters, and a table renamed to a longer name keeps the names of its keys.
        $long = str_repeat('a', 57);
        $apart = 'fk_' . str_repeat('a', 52) . '_';
        yield 'a name of 64 characters' => [["{$long}.x_y"], [], ["+ fk_{$long}_x_y {$long}"]];
        yield 'a name of 65' => [["{$long}z.x_y"], [], ["+ {$apart}a8652798 {$long}z"]];
        yield 'a name of 65, for a key that does something else' => [["{$long}z.x_y"], [self::there("{$long}z", 'x_y', onDelete: 'CASCADE', name: $apart . '0123abcd')], ["~ {$apart}0123abcd {$long}z, {$apart}a8652798, ON DELETE: CASCADE → SET NULL"]];
    }

    /**
     * @param list<string>                $code "<table>.<column>" of each key to image.id
     * @param list<array{name: string, table: string, column: string, referencedTable: string, referencedColumn: string, onDelete: string, onUpdate: string}> $there
     * @param list<string>                $done
     */
    #[Test]
    #[DataProvider('keys')]
    public function a_key_is_known_by_its_table_and_column(array $code, array $there, array $done): void
    {
        $schema = [];
        foreach ($code as $key) {
            [$table, $column] = explode('.', $key);
            $schema[$table] ??= new TableDefinition($table);
            $schema[$table]->addForeignKey(new ForeignKeyDefinition($table, $column, 'image', 'id', ForeignKeyAction::SetNull, ForeignKeyAction::Cascade));
        }
        $diff = new SchemaDiff();

        (new FkAwareComparatorStub([]))->runCompareForeignKeys($schema, $there, $diff, ['left_alone'], ['made_with_its_keys' => true]);

        self::assertSame($done, [
            ...array_map(static fn (array $key): string => "~ {$key['constraintName']} {$key['by']->table}, {$key['by']->constraintName()}, " . implode(', ', $key['changes']), $diff->getReplacedForeignKeys()),
            ...array_map(static fn (array $drop): string => "- {$drop['constraintName']} {$drop['table']}", $diff->getDropForeignKeys()),
            ...array_map(static fn (ForeignKeyDefinition $add): string => "+ {$add->constraintName()} {$add->table}", $diff->getAddForeignKeys()),
        ]);
        foreach ($diff->getReplacedForeignKeys() as ['constraintName' => $name, 'was' => $was]) {
            $old = array_column($there, null, 'name')[$name];
            self::assertSame([$old['referencedTable'], $old['referencedColumn']], $was);
        }
    }

    /** @return array{name: string, table: string, column: string, referencedTable: string, referencedColumn: string, onDelete: string, onUpdate: string} */
    private static function there(string $table, string $column, string $referencedTable = 'image', string $referencedColumn = 'id', string $onDelete = 'SET NULL', string $onUpdate = 'CASCADE', ?string $name = null): array
    {
        return ['name' => $name ?? "fk_{$table}_{$column}", 'table' => $table, 'column' => $column, 'referencedTable' => $referencedTable, 'referencedColumn' => $referencedColumn, 'onDelete' => $onDelete, 'onUpdate' => $onUpdate];
    }
}
