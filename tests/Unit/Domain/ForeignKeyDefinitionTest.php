<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Domain;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Domain\Enum\ForeignKeyAction;
use Semitexa\Orm\Domain\Model\ForeignKeyDefinition;

final class ForeignKeyDefinitionTest extends TestCase
{
    #[Test]
    public function two_keys_with_one_name_have_two_apart(): void
    {
        $user = self::key('user', 'profile_image_id');
        $profile = self::key('user_profile', 'image_id');

        self::assertSame(['fk_user_profile_image_id', 'fk_user_profile_image_id'], [$user->constraintName(), $profile->constraintName()]);
        self::assertSame(['fk_user_profile_image_id_c3a5b0bb', 'fk_user_profile_image_id_963e6295'], [$user->namedApart()->constraintName(), $profile->namedApart()->constraintName()]);
        self::assertSame([$user->namedApart()->constraintName(), 'user', 'profile_image_id', 'image', 'id', ForeignKeyAction::SetNull, ForeignKeyAction::Cascade], [
            $user->namedApart()->namedApart()->constraintName(), $user->namedApart()->table, $user->namedApart()->column, $user->namedApart()->referencedTable,
            $user->namedApart()->referencedColumn, $user->namedApart()->onDelete, $user->namedApart()->onUpdate,
        ], 'the rest of it is the same key');
        self::assertSame(
            ['fk_user_profile_image_id', 'fk_user_profile_image_id_c3a5b0bb', 'fk_user_profile_image_id_9a06e16e'],
            array_map(static fn (ForeignKeyDefinition $key): string => $key->constraintName(), $user->underEachName()),
        );
    }

    /** MySQL refuses a longer name (1059). */
    #[Test]
    #[TestWith(['notes_of_a_customer_who_ordered_something_last_year', 'responsible_manager_id'])]
    #[TestWith(['нотатки_клієнта_що_замовляв_торік_щось_велике_й_гарне', 'відповідальна_особа_id'])]
    public function the_name_apart_fits_into_64_characters(string $table, string $column): void
    {
        [, $first, $second] = array_map(static fn (ForeignKeyDefinition $key): string => $key->constraintName(), self::key($table, $column)->underEachName());

        self::assertSame([64, 64], [mb_strlen($first), mb_strlen($second)]);
        self::assertStringStartsWith('fk_' . mb_substr($table, 0, 52) . '_', $first);
    }

    private static function key(string $table, string $column): ForeignKeyDefinition
    {
        return new ForeignKeyDefinition($table, $column, 'image', 'id', ForeignKeyAction::SetNull, ForeignKeyAction::Cascade);
    }
}
