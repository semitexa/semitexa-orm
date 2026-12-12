<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Owner;

use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Support\RequiresDatabase;
use Semitexa\Orm\Tests\Unit\Owner\OwnerScopedRepositoryTest;

/** Every owner-scope case again, on MySQL: the same isolation on both dialects. */
final class OwnerScopedRepositoryMysqlTest extends OwnerScopedRepositoryTest
{
    use RequiresDatabase;

    protected function ormWithNotesTable(): OrmManager
    {
        $orm = self::mysqlOrm('the owner scope must isolate accounts on MySQL as on SQLite');
        $orm->getAdapter()->execute('DROP TABLE IF EXISTS owned_notes');
        $orm->getAdapter()->execute(
            'CREATE TABLE owned_notes (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, owner_id VARCHAR(64) NOT NULL,'
            . ' body VARCHAR(255) NOT NULL) ENGINE=InnoDB',
        );

        return $orm;
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->orm)) {
                try {
                    $this->orm->getAdapter()->execute('DROP TABLE IF EXISTS owned_notes');
                } finally {
                    $this->orm->shutdown();
                }
            }
        } finally {
            // The base class restores the registrations AmbientOwner::bind() made.
            parent::tearDown();
        }
    }
}
