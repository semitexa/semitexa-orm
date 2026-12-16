<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Unit\Owner;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\Mapping\MapperRegistry;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Exception\OwnerScopeMissingException;
use Semitexa\Orm\Exception\TenantScopeViolationException;
use Semitexa\Orm\OrmManager;
use Semitexa\Core\Auth\ActsForAccountInterface;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Lifecycle\CarriedContext;
use Semitexa\Core\Lifecycle\PerRequestStateRegistry;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Orm\Pipeline\BindAmbientOwnerListener;
use Semitexa\Orm\Query\AmbientOwner;
use Semitexa\Orm\Query\SystemScopeToken;
use Semitexa\Orm\Repository\DomainRepository;
use Semitexa\Orm\Tests\Fixture\Owner\OwnedNote;
use Semitexa\Orm\Tests\Fixture\Owner\OwnedNoteMapper;
use Semitexa\Orm\Tests\Fixture\Owner\OwnedNoteResource;
use Semitexa\Orm\Tests\Fixture\Owner\OwnerTestAuth;

/**
 * Two accounts in one site: each sees and changes only its own rows, the
 * owner comes from the signed-in account of the request, and with nobody
 * signed in and no owner named nothing runs at all.
 */
class OwnerScopedRepositoryTest extends TestCase
{
    protected OrmManager $orm;
    private DomainRepository $notes;

    /** @var array{mixed, mixed, mixed} the process-wide registrations AmbientOwner::bind() makes once */
    private array $registrations;

    protected function setUp(): void
    {
        $this->registrations = [
            (new \ReflectionProperty(AmbientOwner::class, 'registered'))->getValue(),
            (new \ReflectionProperty(CarriedContext::class, 'keys'))->getValue(),
            (new \ReflectionProperty(PerRequestStateRegistry::class, 'resetters'))->getValue(),
        ];
        $this->orm = $this->ormWithNotesTable();
        $registry = new MapperRegistry();
        $registry->build(mapperClasses: [OwnedNoteMapper::class], domainModelClasses: [OwnedNote::class]);
        $this->notes = (new DomainRepository(
            OwnedNoteResource::class,
            OwnedNote::class,
            $this->orm->getAdapter(),
            $registry,
            writeEngine: $this->orm->getAggregateWriteEngine(),
        ))->forTenant('site');

        $this->notes->forOwner('alice')->insert(new OwnedNote('a1', 'x', 'x', 'alice one'));
        $this->notes->forOwner('alice')->insert(new OwnedNote('a2', 'x', 'x', 'alice two'));
        $this->notes->forOwner('bob')->insert(new OwnedNote('b1', 'x', 'x', 'bob one'));
    }

    protected function tearDown(): void
    {
        AmbientOwner::clear();
        [$registered, $keys, $resetters] = $this->registrations;
        (new \ReflectionProperty(AmbientOwner::class, 'registered'))->setValue(null, $registered);
        (new \ReflectionProperty(CarriedContext::class, 'keys'))->setValue(null, $keys);
        (new \ReflectionProperty(PerRequestStateRegistry::class, 'resetters'))->setValue(null, $resetters);
    }

    protected function ormWithNotesTable(): OrmManager
    {
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $orm->getAdapter()->execute(
            'CREATE TABLE owned_notes (id TEXT PRIMARY KEY, tenant_id TEXT NOT NULL, owner_id TEXT NOT NULL, body TEXT NOT NULL)',
        );

        return $orm;
    }

    #[Test]
    public function the_signed_in_account_reads_only_its_own_rows(): void
    {
        self::assertSame(['a1', 'a2'], $this->as('alice', fn (): array => $this->ids($this->notes->findBy([]))));
        self::assertSame(['b1'], $this->as('bob', fn (): array => $this->ids($this->notes->findBy([]))));
        self::assertNotNull($this->as('alice', fn (): ?object => $this->notes->findById('a1')), 'the owner reads its own row by its id');
        self::assertNull($this->as('bob', fn (): ?object => $this->notes->findById('a1')), 'another account\'s row reads as missing');
        self::assertNull($this->as('bob', fn (): ?object => $this->notes->findById('never')), 'the same answer as an id that never existed');
        self::assertSame(2, $this->as('alice', fn (): int => $this->notes->count()));
    }

    #[Test]
    public function a_write_is_stamped_with_the_signed_in_account_whatever_the_model_says(): void
    {
        $this->as('bob', fn (): object => $this->notes->insert(new OwnedNote('b2', 'x', 'alice', 'spoofed owner')));

        self::assertSame('bob', $this->ownerOf('b2'));
    }

    #[Test]
    public function another_accounts_row_cannot_be_updated_or_deleted_by_its_id(): void
    {
        foreach (['update', 'delete'] as $write) {
            try {
                $this->as('bob', fn (): mixed => $this->notes->{$write}(new OwnedNote('a1', 'site', 'alice', 'taken over')));
                self::fail("bob's {$write} of alice's row went through");
            } catch (TenantScopeViolationException) {
                // Missing and foreign read the same.
            }
        }

        self::assertSame('alice one', $this->bodyOf('a1'));
    }

    #[Test]
    public function an_update_cannot_move_a_row_to_another_owner(): void
    {
        $this->as('alice', fn (): object => $this->notes->update(new OwnedNote('a1', 'site', 'bob', 'still mine')));

        self::assertSame('alice', $this->ownerOf('a1'));
        self::assertSame('still mine', $this->bodyOf('a1'));
    }

    /** @return iterable<string, array{\Closure(DomainRepository): mixed}> */
    public static function operations(): iterable
    {
        yield 'a read' => [static fn (DomainRepository $r): mixed => $r->findBy([])];
        yield 'a count' => [static fn (DomainRepository $r): mixed => $r->count()];
        yield 'an insert' => [static fn (DomainRepository $r): mixed => $r->insert(new OwnedNote('n1', 'site', 'alice', 'x'))];
        yield 'an update' => [static fn (DomainRepository $r): mixed => $r->update(new OwnedNote('a1', 'site', 'alice', 'x'))];
        yield 'a delete' => [static function (DomainRepository $r): void {
            $r->delete(new OwnedNote('a1', 'site', 'alice', 'x'));
        }];
        yield 'a bulk delete' => [static fn (DomainRepository $r): mixed => $r->deleteWhere(static function ($q): void {})];
    }

    /** @param \Closure(DomainRepository): mixed $operation */
    #[Test]
    #[DataProvider('operations')]
    public function with_nobody_signed_in_and_no_owner_named_nothing_runs(\Closure $operation): void
    {
        $before = $this->rows();
        try {
            $operation($this->notes);
            self::fail('an owner-scoped operation ran with no owner');
        } catch (OwnerScopeMissingException $refused) {
            self::assertStringContainsString(OwnedNoteResource::class, $refused->getMessage());
        }

        self::assertSame($before, $this->rows(), 'nothing changed');
    }

    #[Test]
    public function a_guest_is_nobody(): void
    {
        $this->expectException(OwnerScopeMissingException::class);

        $this->as(null, fn (): array => $this->notes->findBy([]));
    }

    #[Test]
    public function a_named_owner_and_the_escape_are_explicit(): void
    {
        self::assertSame(['b1'], $this->ids($this->notes->forOwner('bob')->findBy([])));
        self::assertSame(['a1', 'a2', 'b1'], $this->ids($this->notes->acrossOwners(SystemScopeToken::issue())->findBy([])));
        // A named owner wins over the signed-in one: a job acting for its account.
        self::assertSame(['b1'], $this->as('alice', fn (): array => $this->ids($this->notes->forOwner('bob')->findBy([]))));
    }

    #[Test]
    public function the_tenant_bypass_does_not_lift_the_owner_scope(): void
    {
        $this->expectException(OwnerScopeMissingException::class);

        $this->notes->withoutTenantScope(SystemScopeToken::issue())->findBy([]);
    }

    #[Test]
    public function a_query_built_before_sign_in_resolves_the_owner_when_it_runs(): void
    {
        $query = $this->notes->query();

        self::assertCount(1, $this->as('bob', fn (): array => $query->fetchAll()));
    }

    #[Test]
    public function the_same_owner_in_another_tenant_sees_none_of_these_rows(): void
    {
        $otherSite = $this->notes->forTenant('other-site');
        $this->as('alice', fn (): object => $otherSite->insert(new OwnedNote('o1', 'x', 'x', 'alice elsewhere')));

        self::assertSame(['o1'], $this->as('alice', fn (): array => $this->ids($otherSite->findBy([]))));
        self::assertSame(['a1', 'a2'], $this->as('alice', fn (): array => $this->ids($this->notes->findBy([]))));
    }

    #[Test]
    public function the_request_clears_its_owner_on_the_way_out_and_carries_it_to_after_response_work(): void
    {
        AmbientOwner::bind(new OwnerTestAuth('alice'));
        $carried = CarriedContext::capture();
        // Only this store's reset: resetAll() would wipe other packages' state mid-suite.
        $resetters = (new \ReflectionProperty(PerRequestStateRegistry::class, 'resetters'))->getValue();
        self::assertIsArray($resetters);
        self::assertArrayHasKey('orm_ambient_owner', $resetters, 'the store is wired into the request lifecycle');
        self::assertIsCallable($resetters['orm_ambient_owner']);
        ($resetters['orm_ambient_owner'])();

        self::assertNull(AmbientOwner::accountId(), 'the next request starts with no owner');
        self::assertSame(
            ['a1', 'a2'],
            CarriedContext::runWith($carried, fn (): array => $this->ids($this->notes->findBy([]))),
            'work run after the response acts for the request\'s account',
        );
    }

    #[Test]
    public function the_pipeline_binds_the_authenticated_request_context(): void
    {
        $listener = new BindAmbientOwnerListener();
        $property = new \ReflectionProperty($listener, 'authContext');
        $property->setValue($listener, new OwnerTestAuth('bob'));
        $context = (new \ReflectionClass(RequestPipelineContext::class))->newInstanceWithoutConstructor();

        try {
            $listener->handle($context);
            self::assertSame(['b1'], $this->ids($this->notes->findBy([])));
        } finally {
            AmbientOwner::clear();
        }
    }

    #[Test]
    public function a_machine_caller_is_nobody_s_account(): void
    {
        $listener = new BindAmbientOwnerListener();
        (new \ReflectionProperty($listener, 'authContext'))->setValue($listener, new OwnerTestAuth('webhook-endpoint'));
        $context = (new \ReflectionClass(RequestPipelineContext::class))->newInstanceWithoutConstructor();
        $principal = (new OwnerTestAuth('webhook-endpoint'))->getUser();
        self::assertNotNull($principal);
        $context->authResult = AuthResult::successAsService($principal);

        try {
            $listener->handle($context);
            $this->expectException(OwnerScopeMissingException::class);
            $this->notes->findBy([]);
        } finally {
            AmbientOwner::clear();
        }
    }

    /**
     * A machine caller that acts as one account (a personal access token) reads that
     * account's rows: by the account's id, never the credential's, and still as a service.
     */
    #[Test]
    public function a_machine_caller_acting_as_an_account_sees_that_account_s_rows(): void
    {
        $listener = new BindAmbientOwnerListener();
        $context = (new \ReflectionClass(RequestPipelineContext::class))->newInstanceWithoutConstructor();
        $context->authResult = AuthResult::successAsService(self::token('cred-42', 'bob'));

        try {
            $listener->handle($context);
            self::assertSame('bob', AmbientOwner::accountId());
            self::assertSame(['b1'], $this->ids($this->notes->findBy([])));

            // One that acts as nobody is nobody's account, as before.
            $context->authResult = AuthResult::successAsService(self::token('cred-43', null));
            $listener->handle($context);
            self::assertNull(AmbientOwner::accountId());
        } finally {
            AmbientOwner::clear();
        }
    }

    private static function token(string $id, ?string $account): AuthenticatableInterface
    {
        return new class ($id, $account) implements AuthenticatableInterface, ActsForAccountInterface {
            public function __construct(private string $id, private ?string $account) {}

            public function getId(): string
            {
                return $this->id;
            }

            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): mixed
            {
                return $this->id;
            }

            public function actingAccountId(): ?string
            {
                return $this->account;
            }
        };
    }

    #[Test]
    public function two_requests_at_once_each_see_their_own_account(): void
    {
        $seen = [];
        \Swoole\Coroutine\run(function () use (&$seen): void {
            $wg = new \Swoole\Coroutine\WaitGroup();
            foreach (['alice', 'bob'] as $account) {
                $wg->add();
                \Swoole\Coroutine::create(function () use ($account, &$seen, $wg): void {
                    $seen[$account] = $this->as($account, function (): array {
                        $first = $this->ids($this->notes->findBy([]));
                        // The other request runs here, under its own account.
                        \Swoole\Coroutine::sleep(0.01);

                        return [$first, $this->ids($this->notes->findBy([]))];
                    });
                    $wg->done();
                });
            }
            $wg->wait();
        });

        self::assertSame([['a1', 'a2'], ['a1', 'a2']], $seen['alice']);
        self::assertSame([['b1'], ['b1']], $seen['bob']);
    }

    #[Test]
    public function a_child_coroutine_without_the_context_has_no_owner(): void
    {
        $refused = false;
        \Swoole\Coroutine\run(function () use (&$refused): void {
            $this->as('alice', function () use (&$refused): void {
                $wg = new \Swoole\Coroutine\WaitGroup(1);
                \Swoole\Coroutine::create(function () use (&$refused, $wg): void {
                    try {
                        $this->notes->findBy([]);
                    } catch (OwnerScopeMissingException) {
                        $refused = true;
                    }
                    $wg->done();
                });
                $wg->wait();
            });
        });

        self::assertTrue($refused, 'a child coroutine read with no owner instead of failing closed');
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function as(?string $account, \Closure $work): mixed
    {
        AmbientOwner::bind(new OwnerTestAuth($account));
        try {
            return $work();
        } finally {
            AmbientOwner::clear();
        }
    }

    /**
     * @param list<object> $notes
     * @return list<string>
     */
    private function ids(array $notes): array
    {
        $ids = array_map(static fn (object $n): string => $n instanceof OwnedNote ? $n->getId() : '?', $notes);
        sort($ids);

        return $ids;
    }

    private function ownerOf(string $id): mixed
    {
        return $this->orm->getAdapter()->query("SELECT owner_id FROM owned_notes WHERE id = '{$id}'")->rows[0]['owner_id'] ?? null;
    }

    private function bodyOf(string $id): mixed
    {
        return $this->orm->getAdapter()->query("SELECT body FROM owned_notes WHERE id = '{$id}'")->rows[0]['body'] ?? null;
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return array_values($this->orm->getAdapter()->query('SELECT * FROM owned_notes ORDER BY id')->rows);
    }
}
