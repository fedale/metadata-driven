<?php

declare(strict_types=1);

namespace App\Module\Portal\Infrastructure\Security;

use App\Module\Portal\Application\PortalSignIn;
use App\Module\Portal\Application\Security\PortalLogin;
use App\Module\Portal\Application\Security\PortalUser;
use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use App\Shared\Workspace\CurrentWorkspace;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The portal firewall's users: the current workspace's portal identities that may sign in (a
 * password chosen, active), read from its data schema. The back office's provider
 * (UserProvider) never sees them, and this one never sees a member: the two firewalls refuse
 * each other's accounts by construction.
 *
 * The sign-in (PortalLoginAuthenticator) gives "<object>/<value typed>", looked up in that
 * portal object's sign-in fields (PortalSignIn); a session's user is refreshed by its
 * identifier, "portal:<id>". Unknown, invited and deactivated identities, and a value naming two
 * identities, get the same error.
 *
 * @implements UserProviderInterface<PortalUser>
 */
final class PortalUserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    public function __construct(
        private readonly PortalIdentityRepository $identities,
        private readonly CurrentWorkspace $workspace,
        private readonly PortalSignIn $signIn,
    ) {
    }

    public function loadUserByIdentifier(string $identifier): PortalUser
    {
        $identity = $this->find($identifier);
        if (null === $identity || !$identity->maySignIn()) {
            $exception = new UserNotFoundException();
            $exception->setUserIdentifier($identifier);

            throw $exception;
        }

        return PortalUser::of($identity, $this->workspace->id());
    }

    public function refreshUser(UserInterface $user): PortalUser
    {
        if (!$user instanceof PortalUser) {
            throw new UnsupportedUserException(\sprintf('Unsupported user class "%s".', get_debug_type($user)));
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    public function supportsClass(string $class): bool
    {
        return PortalUser::class === $class;
    }

    /**
     * Rehashes the password on sign-in when the hashing algorithm or its cost changed.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        $identity = $user instanceof PortalUser ? $this->find($user->getUserIdentifier()) : null;
        if (null !== $identity) {
            $identity->rehash($newHashedPassword);
            $this->identities->save($identity);
        }
    }

    private function find(string $identifier): ?PortalIdentity
    {
        // No workspace (the system console's host, a command in the system session): no portal.
        if (!$this->workspace->isSelected()) {
            return null;
        }
        if (str_starts_with($identifier, PortalIdentity::RBAC_PREFIX)) {
            $id = substr($identifier, \strlen(PortalIdentity::RBAC_PREFIX));

            return Uuid::isValid($id) ? $this->identities->find(Uuid::fromString($id)) : null;
        }

        $login = PortalLogin::parse($identifier);

        return null === $login ? null : $this->signIn->identityFor($login[0], $login[1]);
    }
}
