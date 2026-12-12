<?php

declare(strict_types=1);

namespace Semitexa\Orm\Query;

use Semitexa\Orm\Application\Service\Hydration\TypeCaster;
use Semitexa\Orm\Exception\OwnerScopeMissingException;
use Semitexa\Orm\Metadata\ColumnMetadata;
use Semitexa\Orm\Metadata\ResourceModelMetadata;

/**
 * Whose rows one read or write of an #[OwnerScoped] model touches: the
 * signed-in account (ambient, the default), a named one, or every owner.
 *
 * The ambient owner is resolved when the operation runs, never when a
 * repository is built: a repository is shared by every coroutine of a worker,
 * and the account is the current coroutine's (its request-scoped auth
 * context). Immutable; carried on the call stack like the tenant scope.
 *
 * @api
 */
final readonly class OwnerScope
{
    private function __construct(
        private ?string $owner,
        private bool $across,
    ) {}

    /**
     * The signed-in account of the current request, looked up when the operation runs.
     *
     * @api
     */
    public static function ambient(): self
    {
        return new self(null, false);
    }

    /**
     * A named account: a job or a command, which has no session.
     *
     * @api
     */
    public static function of(string $owner): self
    {
        if (trim($owner) === '') {
            throw new \InvalidArgumentException('forOwner() needs an account id; an empty one names nobody.');
        }

        return new self($owner, false);
    }

    /**
     * Every owner: operator code, erasure, export. The token is the audit
     * marker; `orm:owner-escapes` lists every call.
     *
     * @api
     */
    public static function across(SystemScopeToken $token): self
    {
        return new self(null, true);
    }

    /**
     * The owner column, the owner id, and that id as the column stores it
     * (bound in a WHERE: a Binary(16) column matches its bytes, not the text),
     * or null when the model is not owner-scoped or the scope spans every owner.
     *
     * @return array{ColumnMetadata, string, mixed}|null
     * @throws OwnerScopeMissingException when nobody is signed in and no owner is named
     */
    public function resolveFor(ResourceModelMetadata $metadata, string $operation): ?array
    {
        if ($metadata->ownerPolicy === null || $this->across) {
            return null;
        }
        $column = $metadata->ownerColumn();
        if ($column === null) {
            return null;
        }
        $owner = $this->owner ?? AmbientOwner::accountId();
        if ($owner === null) {
            throw OwnerScopeMissingException::for($metadata->className, $operation);
        }

        return [$column, $owner, (new TypeCaster())->castToDb($owner, $column->toDefinition())];
    }
}
