<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Fixture\Owner;

use Semitexa\Core\Auth\AuthContextInterface;
use Semitexa\Core\Auth\AuthenticatableInterface;

/** A request's auth context: signed in as the account named, or a guest for null. */
final class OwnerTestAuth implements AuthContextInterface
{
    public function __construct(private ?string $account) {}

    public function getUser(): ?AuthenticatableInterface
    {
        if ($this->account === null) {
            return null;
        }
        $id = $this->account;

        return new class ($id) implements AuthenticatableInterface {
            public function __construct(private string $id) {}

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
        };
    }

    public function isGuest(): bool
    {
        return $this->account === null;
    }

    public function setUser(?AuthenticatableInterface $user): void
    {
        $this->account = $user?->getId();
    }

    public static function get(): ?self
    {
        return null;
    }

    public static function getOrFail(): self
    {
        throw new \LogicException('not used');
    }
}
