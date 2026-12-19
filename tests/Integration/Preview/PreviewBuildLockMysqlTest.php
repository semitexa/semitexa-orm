<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Preview;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Application\Service\Preview\PreviewBuildLock;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Support\RequiresDatabase;

/** Review, orm#157: on MySQL the build lock is a GET_LOCK held by a connection of its own. */
final class PreviewBuildLockMysqlTest extends TestCase
{
    use RequiresDatabase;

    #[Test]
    public function one_build_holds_the_database_until_it_lets_go(): void
    {
        $orm = self::mysqlOrm('GET_LOCK is MySQL\'s');
        $database = $orm->getDatabaseName() . '-' . bin2hex(random_bytes(4));
        $connect = static fn (): OrmManager => self::configuredOrm();

        $first = PreviewBuildLock::acquire(DialectResolver::forDriver('mysql'), $database, $connect);
        self::assertNotNull($first);
        try {
            self::assertNull(PreviewBuildLock::acquire(DialectResolver::forDriver('mysql'), $database, $connect), 'a second run is kept out');
            $orm->shutdown(); // a build step's shutdown does not end the lock
            self::assertNull(PreviewBuildLock::acquire(DialectResolver::forDriver('mysql'), $database, $connect));
        } finally {
            $first->release();
        }

        $next = PreviewBuildLock::acquire(DialectResolver::forDriver('mysql'), $database, $connect);
        self::assertNotNull($next, 'released, the next run takes it');
        $next->release();
    }
}
