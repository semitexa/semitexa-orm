<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Preview;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\Preview\PinnedConnectionPool;

final class PinnedConnectionPoolTest extends TestCase
{
    /** Review, orm#157: a switch it cannot make is refused, not ignored on the original database. */
    #[Test]
    public function a_tenant_switch_is_refused(): void
    {
        $pool = new PinnedConnectionPool(new \PDO('sqlite::memory:'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The preview build writes on the database it holds the lock for; it switches to no tenant (requested: tenant-b).');

        $pool->switchTo('tenant-b');
    }

    /** The one session, handed out until the build lets its lock go, and never replaced. */
    #[Test]
    public function it_hands_out_its_one_session_until_closed(): void
    {
        $session = new \PDO('sqlite::memory:');
        $pool = new PinnedConnectionPool($session);

        self::assertSame($session, $pool->pop());
        $pool->push(new \PDO('sqlite::memory:'));
        self::assertSame($session, $pool->pop());
        $pool->close();
        $this->expectExceptionMessage('The preview build has let its lock go; it writes nothing more.');
        $pool->pop();
    }
}
