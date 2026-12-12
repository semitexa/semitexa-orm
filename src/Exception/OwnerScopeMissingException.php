<?php

declare(strict_types=1);

namespace Semitexa\Orm\Exception;

/**
 * A read or write of an owner-scoped model with no owner to scope it to: no
 * signed-in account in this request or coroutine, and none named with
 * forOwner(). Thrown before any SQL runs.
 *
 * @api
 */
final class OwnerScopeMissingException extends \LogicException
{
    public static function for(string $resourceModelClass, string $operation): self
    {
        return new self(sprintf(
            '%s of owner-scoped resource model %s has no owner: nobody is signed in here. '
            . 'A job or command names the account with forOwner($accountId); operator code that must see every owner uses acrossOwners($systemScopeToken).',
            $operation,
            $resourceModelClass,
        ));
    }
}
