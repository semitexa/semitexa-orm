<?php

declare(strict_types=1);

namespace Semitexa\Orm\Attribute;

use Attribute;

/**
 * A model whose rows belong to one account inside its tenant: every read is
 * filtered on the owner column and every write fills it, as #[TenantScoped]
 * does for the tenant. The two are independent and usually stand together.
 *
 * The owner is the account the operation acts for:
 *
 *  - by default the signed-in account of the current request (resolved when
 *    the query or write runs, per coroutine);
 *  - or one named explicitly with forOwner($accountId), which a queued job
 *    or a console command does: it has no session to take it from;
 *  - or every owner, with acrossOwners($systemScopeToken): operator code,
 *    erasure and export. It is greppable on purpose; `orm:owner-escapes`
 *    lists every use.
 *
 * Fail-closed: with no signed-in account and no owner named, the query or
 * write throws OwnerScopeMissingException before any SQL runs. A machine
 * caller (a service-authenticated request) has no account and names one with
 * forOwner(). Every model that declares it is listed by OwnerScopedModels,
 * which account erasure and export read.
 *
 * Without #[TenantScoped] beside it, owner ids must be unique across the
 * whole database: the tenant scope is what keeps the same id in two sites
 * apart. What it does not cover: a row of an unscoped model that points at
 * an owner-scoped one (its foreign key is not checked against the owner, as
 * it is not against the tenant), and seeds (orm:seed writes the owner column
 * as the seed gives it).
 *
 * @api
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class OwnerScoped
{
    public function __construct(
        /** The property or column holding the owning account's id. */
        public string $column = 'owner_id',
    ) {}
}
