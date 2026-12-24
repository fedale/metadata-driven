<?php

declare(strict_types=1);

namespace App\Module\User\Application;

use App\Module\User\Domain\Exception\InvalidUser;
use App\Module\User\Domain\Model\User;
use App\Module\User\Domain\Repository\UserRepository;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

/**
 * The account's password, asked again before a change to how it signs in (two-factor
 * authentication, a passkey): a session left open is no way to make it.
 */
final class AccountPassword
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly PasswordHasherFactoryInterface $hashers,
        // config/packages/rate_limiter.yaml: the same tries as changing the password.
        private readonly RateLimiterFactoryInterface $passwordChangeLimiter,
    ) {
    }

    /**
     * The account, its password right.
     */
    public function check(string $email, #[\SensitiveParameter] string $password): User
    {
        $user = $this->users->findByEmail(User::normalizeEmail($email)) ?? throw InvalidUser::notFound($email);
        // The try taken before the check: concurrent requests can't make more.
        if (!$this->passwordChangeLimiter->create($user->getEmail())->consume()->isAccepted()) {
            throw InvalidUser::tooManyTries();
        }
        if (!$this->hashers->getPasswordHasher(PasswordAuthenticatedUserInterface::class)->verify($user->getPasswordHash(), $password)) {
            throw InvalidUser::wrongPassword();
        }

        return $user;
    }
}
