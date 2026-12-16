<?php

declare(strict_types=1);

namespace Semitexa\Orm\Pipeline;

use Semitexa\Core\Attribute\AsPipelineListener;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Auth\ActsForAccountInterface;
use Semitexa\Core\Auth\AuthContextInterface;
use Semitexa\Core\Auth\AuthSubjectType;
use Semitexa\Core\Pipeline\AuthCheck;
use Semitexa\Core\Pipeline\PipelineListenerInterface;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Orm\Query\AmbientOwner;

/**
 * Binds the request's auth context as the ambient owner of #[OwnerScoped]
 * models, after authorization (priority 0) has authenticated the caller. Only
 * a user is an owner; a service caller gets none.
 */
#[AsPipelineListener(phase: AuthCheck::class, priority: 10)]
final class BindAmbientOwnerListener implements PipelineListenerInterface
{
    #[InjectAsMutable]
    protected AuthContextInterface $authContext;

    public function handle(RequestPipelineContext $context): void
    {
        // A machine caller (a signed webhook, an API credential) is nobody's
        // account: its id stamped as an owner, or matched against one, would
        // read or write a stranger's rows. It names the owner with forOwner().
        $result = $context->authResult;
        if ($result !== null && $result->success && $result->subjectType === AuthSubjectType::Service) {
            // Unless it acts as one account (a personal access token): then that account, by id.
            // It stays a service, with no session; its credential id is never the owner.
            $principal = $result->user;
            AmbientOwner::bindAccount($principal instanceof ActsForAccountInterface ? $principal->actingAccountId() : null);

            return;
        }
        // Left uninjected, no owner rather than a failed request: owner-scoped
        // queries then refuse to run, everything else works.
        AmbientOwner::bind(isset($this->authContext) ? $this->authContext : null);
    }
}
