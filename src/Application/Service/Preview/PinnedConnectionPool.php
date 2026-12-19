<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Preview;

use Semitexa\Orm\Adapter\ConnectionPoolInterface;

/**
 * One connection, never replaced: the preview build writes through the session that holds its
 * lock and through no other (review, orm#157). A pooled connection that died is quietly replaced
 * by a fresh session without the lock; this one is not, so once the lock's session ends, every
 * write of the build fails, and none can land beside the run that took the database over.
 */
final class PinnedConnectionPool implements ConnectionPoolInterface
{
    public function __construct(private ?\PDO $connection) {}

    public function pop(?float $timeout = null): \PDO
    {
        return $this->connection ?? throw new \RuntimeException('The preview build has let its lock go; it writes nothing more.');
    }

    public function push(\PDO $connection): void
    {
    }

    public function close(): void
    {
        $this->connection = null;
    }

    public function getSize(): int
    {
        return 1;
    }

    public function getAvailable(): int
    {
        return $this->connection === null ? 0 : 1;
    }

    public function switchTo(string $tenantId): void
    {
        throw new \LogicException(sprintf('The preview build writes on the database it holds the lock for; it switches to no tenant (requested: %s).', $tenantId));
    }
}
