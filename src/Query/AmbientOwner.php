<?php

declare(strict_types=1);

namespace Semitexa\Orm\Query;

use Semitexa\Core\Auth\AuthContextInterface;
use Semitexa\Core\Lifecycle\CarriedContext;
use Semitexa\Core\Lifecycle\PerRequestStateRegistry;
use Semitexa\Core\Support\CoroutineLocal;

/**
 * Whose request this coroutine serves, for #[OwnerScoped] models: the auth
 * context bound by {@see \Semitexa\Orm\Pipeline\BindAmbientOwnerListener}
 * once the request is authenticated, read when a query runs (a sign-in later
 * in the same request counts).
 *
 * Kept in {@see CoroutineLocal}: two requests of one worker never see each
 * other's, a new coroutine starts with none (fail-closed), work run after the
 * response gets the request's ({@see CarriedContext}), and the request clears
 * it on the way out ({@see PerRequestStateRegistry}). A queued job binds
 * nothing: it names its owner with forOwner().
 *
 * @api
 */
final class AmbientOwner
{
    private const KEY = '__orm_ambient_owner';
    private const REGISTRY_NAME = 'orm_ambient_owner';

    #[\Semitexa\Core\Attribute\WorkerState('Set once per worker when the first request binds its owner; the value is per coroutine.')]
    private static bool $registered = false;

    public static function bind(?AuthContextInterface $auth): void
    {
        self::register();
        CoroutineLocal::set(self::KEY, $auth);
    }

    /**
     * The owner by account id, for a caller that is not a person but acts as
     * one account ({@see \Semitexa\Core\Auth\ActsForAccountInterface}): a
     * personal access token's rows are its account's, never its own id's.
     * Null or blank binds nobody.
     */
    public static function bindAccount(?string $accountId): void
    {
        self::register();
        CoroutineLocal::set(self::KEY, $accountId === null || trim($accountId) === '' ? null : $accountId);
    }

    private static function register(): void
    {
        if (!self::$registered) {
            CarriedContext::carry(self::KEY);
            PerRequestStateRegistry::register(self::REGISTRY_NAME, static function (): void {
                self::clear();
            });
            self::$registered = true;
        }
    }

    public static function clear(): void
    {
        CoroutineLocal::remove(self::KEY);
    }

    /** The id of the account signed in to this coroutine's request; null for a guest or none bound. */
    public static function accountId(): ?string
    {
        $auth = CoroutineLocal::get(self::KEY);
        if (is_string($auth)) {
            return $auth;
        }
        if (!$auth instanceof AuthContextInterface || $auth->isGuest()) {
            return null;
        }
        $id = $auth->getUser()?->getId();

        return $id === null || trim($id) === '' ? null : $id;
    }
}
