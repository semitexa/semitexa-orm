<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Owner;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Application\Service\Factory\ResourceModelFactory;
use Semitexa\Orm\Application\Service\OwnerScopedModels;
use Semitexa\Orm\Domain\Enum\ResourceChangeOperation;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Query\OwnerScope;
use Semitexa\Orm\Exception\OwnerScopeMissingException;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Exception\InvalidTenantPolicyException;
use Semitexa\Orm\Metadata\ResourceModelMetadataExtractor;
use Semitexa\Orm\Metadata\ResourceModelMetadataValidator;
use Semitexa\Orm\Tests\Fixture\Owner\BinaryOwnedNoteResource;
use Semitexa\Orm\Tests\Fixture\Owner\OwnedNoteResource;
use Semitexa\Orm\Tests\Fixture\Owner\SharedTenantOwnerColumnResource;
use Semitexa\Orm\Tests\Fixture\Owner\UndeclaredOwnerColumnResource;
use Semitexa\Orm\Tests\Fixture\Upsert\UpsertSettingResource;

final class OwnerScopedModelsTest extends TestCase
{
    #[Test]
    public function the_registry_lists_every_owner_scoped_model_with_its_column(): void
    {
        $discovery = new class extends ClassDiscovery {
            public function __construct() {}

            public function findClassesWithAttribute(string $attributeClass): array
            {
                return [UpsertSettingResource::class, OwnedNoteResource::class];
            }
        };

        $models = (new OwnerScopedModels($discovery))->all();

        self::assertSame([OwnedNoteResource::class], array_keys($models));
        self::assertSame('owner_id', $models[OwnedNoteResource::class]->ownerColumn()?->columnName);
    }

    #[Test]
    public function the_factory_writes_the_owner_it_is_given_and_refuses_none(): void
    {
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $orm->getAdapter()->execute(
            'CREATE TABLE owned_notes (id TEXT PRIMARY KEY, tenant_id TEXT NOT NULL, owner_id TEXT NOT NULL, body TEXT NOT NULL)',
        );
        try {
            $row = ResourceModelFactory::for(OwnedNoteResource::class)->forTenant('site')->forOwner('carol')->createOne($orm);
            self::assertInstanceOf(OwnedNoteResource::class, $row);
            self::assertSame('carol', $row->ownerId);
            self::assertSame('carol', $orm->getAdapter()->query('SELECT owner_id FROM owned_notes')->rows[0]['owner_id'] ?? null);

            $this->expectException(OwnerScopeMissingException::class);
            ResourceModelFactory::for(OwnedNoteResource::class)->forTenant('site')->createOne($orm);
        } finally {
            $orm->shutdown();
        }
    }

    #[Test]
    public function a_binary_owner_column_matches_the_bytes_it_stores(): void
    {
        $alice = '0190f5a2-7c1e-7d3a-9b2f-1a2b3c4d5e6f';
        $bob = '0190f5a2-7c1e-7d3a-9b2f-ffffffffffff';
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $orm->getAdapter()->execute(
            'CREATE TABLE binary_owned_notes (id TEXT PRIMARY KEY, tenant_id TEXT NOT NULL, owner_id BLOB NOT NULL, body TEXT NOT NULL)',
        );
        try {
            ResourceModelFactory::for(BinaryOwnedNoteResource::class)->forTenant('site')->forOwner($alice)->createOne($orm);
            ResourceModelFactory::for(BinaryOwnedNoteResource::class)->forTenant('site')->forOwner($bob)->createOne($orm);
            $stored = $orm->getAdapter()->query('SELECT owner_id FROM binary_owned_notes LIMIT 1')->rows[0]['owner_id'] ?? null;
            self::assertIsString($stored);
            self::assertSame(16, strlen($stored));

            $mine = $orm->query(BinaryOwnedNoteResource::class)->forTenant('site')->withOwnerScope(OwnerScope::of($alice))->fetchAll();

            self::assertCount(1, $mine, 'the owner reads its own row, stored as bytes, by its uuid text');
            self::assertInstanceOf(BinaryOwnedNoteResource::class, $mine[0]);
            self::assertSame($alice, $mine[0]->ownerId);

            // A write is guarded by the same cast: the owner deletes its own row, bob's stays.
            $orm->getAggregateWriteEngine()->write(ResourceChangeOperation::Delete, $mine[0], 'site', null, OwnerScope::of($alice));
            self::assertEquals(1, $orm->getAdapter()->query('SELECT COUNT(*) AS n FROM binary_owned_notes')->rows[0]['n'] ?? null);
        } finally {
            $orm->shutdown();
        }
    }

    #[Test]
    public function one_column_for_tenant_and_owner_is_refused(): void
    {
        $metadata = (new ResourceModelMetadataExtractor())->extract(SharedTenantOwnerColumnResource::class);

        $this->expectException(InvalidTenantPolicyException::class);
        $this->expectExceptionMessage('is also its tenant column "tenant_id"');

        (new ResourceModelMetadataValidator())->validate($metadata);
    }

    #[Test]
    public function an_owner_column_the_model_does_not_declare_is_refused(): void
    {
        $metadata = (new ResourceModelMetadataExtractor())->extract(UndeclaredOwnerColumnResource::class);

        $this->expectException(InvalidTenantPolicyException::class);
        $this->expectExceptionMessage('Owner policy column "account_id" is not a declared column');

        (new ResourceModelMetadataValidator())->validate($metadata);
    }
}
