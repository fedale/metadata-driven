<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\OAuth\Entity;

use League\OAuth2\Server\Entities\UserEntityInterface;

/** The member who allows the application, by email. */
final readonly class UserEntity implements UserEntityInterface
{
    /**
     * @param non-empty-string $email
     */
    public function __construct(
        private string $email,
    ) {
    }

    public function getIdentifier(): string
    {
        return $this->email;
    }
}
