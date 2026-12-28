<?php

declare(strict_types=1);

namespace App\Module\Api\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Domain\ApiKey;
use App\Module\Api\Domain\ApiKeyScope;
use App\Module\Api\Domain\ApiKeyStorage;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Workspace\CurrentWorkspace;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The workspace's API keys (phase 0 of docs/internal/rest-api-plan.md): made, listed, revoked,
 * and the door's check of a token.
 *
 * A key acts as one role of the workspace, as a workflow's act_as step does, and with the same
 * rule: whoever makes it gives only a role they could grant (AccessCheckerInterface::canGrant()),
 * and must still be able to, on every call, as an active member of the workspace (a member
 * removed or deactivated keeps their roles, unused). A key made on the command line (no one signed in) is
 * the installation's operator's: only its role must still exist.
 *
 * A personal token acts as its owner, within its scope: its owner must hold api.tokens, as an
 * active member, on every call.
 */
final readonly class ApiKeyManager
{
    public const int NAME_MAX_LENGTH = 100;

    public const int MAX_EXPIRY_DAYS = 3650;

    /** A personal token always expires, in a year at most. */
    public const int MAX_TOKEN_EXPIRY_DAYS = 365;

    public function __construct(
        private ApiKeyStorage $keys,
        private WorkspaceRolesInterface $roles,
        private AccessCheckerInterface $access,
        private ClockInterface $clock,
        private UserManagerInterface $users,
        private CurrentWorkspace $workspace,
    ) {
    }

    /**
     * @param string|null $createdBy whoever makes it, by email; null on the command line
     *
     * @throws \InvalidArgumentException a blank or long name, a role that is no role of the
     *                                   workspace or one its maker may not give, a wrong expiry
     */
    public function create(string $name, string $role, ?int $expiresInDays, ?string $createdBy): IssuedApiKey
    {
        $name = trim($name);
        if ('' === $name || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('A key is named, in %d characters at most.', self::NAME_MAX_LENGTH));
        }
        if (!\array_key_exists($role, $this->roles->roles())) {
            throw new \InvalidArgumentException(\sprintf('"%s" is no role of this workspace.', $role));
        }
        if (null !== $createdBy && !$this->access->userCanGrant($createdBy, $role)) {
            throw new \InvalidArgumentException(\sprintf('You cannot give the role %s: a key you make may not act as it.', $role));
        }
        if (null !== $expiresInDays && ($expiresInDays < 1 || $expiresInDays > self::MAX_EXPIRY_DAYS)) {
            throw new \InvalidArgumentException(\sprintf('A key expires in 1 to %d days, or never.', self::MAX_EXPIRY_DAYS));
        }

        $now = $this->now();
        $token = ApiKeyToken::generate();
        $key = new ApiKey(
            Uuid::v7()->toRfc4122(),
            $name,
            $role,
            $token->prefix,
            $createdBy,
            $now,
            null === $expiresInDays ? null : $now->modify(\sprintf('+%d days', $expiresInDays)),
        );
        $this->keys->add($key, $token->hash());

        return new IssuedApiKey($key, (string) $token);
    }

    /**
     * A personal token, acting as $owner within $scope (phase 4 of docs/internal/rest-api-plan.md).
     *
     * @param bool $messages whether it opens their messages too, while they hold messages.use
     *
     * @throws \InvalidArgumentException a blank or long name, an owner who may not make one
     *                                   (api.tokens, an active member), a wrong expiry
     */
    public function createPersonal(string $name, string $owner, ApiKeyScope $scope, int $expiresInDays, bool $messages = false): IssuedApiKey
    {
        $name = trim($name);
        if ('' === $name || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('A token is named, in %d characters at most.', self::NAME_MAX_LENGTH));
        }
        if (!$this->ownerAllowed($owner)) {
            throw new \InvalidArgumentException('You may not make personal tokens in this workspace.');
        }
        if ($expiresInDays < 1 || $expiresInDays > self::MAX_TOKEN_EXPIRY_DAYS) {
            throw new \InvalidArgumentException(\sprintf('A token expires in 1 to %d days.', self::MAX_TOKEN_EXPIRY_DAYS));
        }

        $now = $this->now();
        $token = ApiKeyToken::generate(true);
        $key = new ApiKey(
            Uuid::v7()->toRfc4122(),
            $name,
            null,
            $token->prefix,
            $owner,
            $now,
            $now->modify(\sprintf('+%d days', $expiresInDays)),
            owner: $owner,
            scope: $scope,
            messages: $messages,
        );
        $this->keys->add($key, $token->hash());

        return new IssuedApiKey($key, (string) $token);
    }

    /**
     * A member's personal tokens.
     *
     * @return list<ApiKey> newest first
     */
    public function ownedBy(string $owner): array
    {
        return $this->keys->ofOwner($owner);
    }

    /**
     * Revokes a personal token of $owner's only.
     *
     * @return bool false for no such token of theirs, or one revoked already
     */
    public function revokeOwn(string $id, string $owner): bool
    {
        $key = $this->find($id);

        return null !== $key && $key->owner === $owner && $this->revoke($id);
    }

    /**
     * A member's personal tokens in the current workspace, revoked: their password was reset.
     */
    public function revokeOwnedBy(string $owner): int
    {
        return $this->keys->revokeOfOwner($owner, $this->now());
    }

    /**
     * A deleted account, in the current workspace: its personal tokens deleted, the workspace keys
     * it made revoked (still listed, for the admins). Both name it by email: left as they were,
     * they would act again once the address signs up and gets the rights back.
     */
    public function forgetAccount(string $email): void
    {
        $this->keys->deleteOfOwner($email);
        $this->keys->revokeMadeBy($email, $this->now());
    }

    /**
     * @return list<ApiKey> newest first, the personal tokens too
     */
    public function all(): array
    {
        return $this->keys->all();
    }

    public function find(string $id): ?ApiKey
    {
        return Uuid::isValid($id) ? $this->keys->find($id) : null;
    }

    /**
     * @return bool false for no such key, or one revoked already
     */
    public function revoke(string $id): bool
    {
        return Uuid::isValid($id) && $this->keys->revoke($id, $this->now());
    }

    /**
     * The roles of the workspace a key may be given by whoever makes it (null: the command line,
     * every role).
     *
     * @return array<string, string|null> role name => description, by name
     */
    public function rolesGivableBy(?string $email): array
    {
        return array_filter(
            $this->roles->roles(),
            fn (string $role): bool => null === $email || $this->access->userCanGrant($email, $role),
            \ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The key of a token, checked: the door of every /api/ request. Its last use recorded.
     *
     * @throws ApiKeyRefused
     */
    public function authenticate(string $token, ?string $ip): ApiKey
    {
        $parsed = ApiKeyToken::parse($token) ?? throw ApiKeyRefused::invalid();
        [$key, $hash] = $this->keys->findByPrefix($parsed->prefix) ?? throw ApiKeyRefused::invalid();
        // A key's token is md_, a personal token's mdp_: the other way round is no token.
        if (!$parsed->matches($hash) || $parsed->personal !== $key->isPersonal()) {
            throw ApiKeyRefused::invalid();
        }
        $now = $this->now();
        if ($key->isRevoked()) {
            throw ApiKeyRefused::revoked();
        }
        if ($key->isExpired($now)) {
            throw ApiKeyRefused::expired();
        }
        if (null !== $key->owner) {
            if (!$this->ownerAllowed($key->owner)) {
                throw ApiKeyRefused::ownerNoLongerAllowed();
            }
        } elseif (!$this->roleStillGiven($key)) {
            throw ApiKeyRefused::roleNoLongerGiven((string) $key->role);
        }
        $this->keys->touch($key->id, $now, $ip);

        return $key;
    }

    /**
     * The role a key acts as now, null once it may act no more (revoked, expired, its role no
     * longer given): what a workflow run by its write is checked against, after the request.
     */
    public function activeRole(string $id): ?string
    {
        $key = $this->find($id);

        return null === $key || $key->isPersonal() || $key->isRevoked() || $key->isExpired($this->now()) || !$this->roleStillGiven($key) ? null : $key->role;
    }

    /**
     * Its maker can still give its role, as an active member of the workspace (a member removed
     * or deactivated keeps their roles, unused); a key made on the command line, its role exists.
     */
    private function roleStillGiven(ApiKey $key): bool
    {
        $role = (string) $key->role;

        return null === $key->createdBy
            ? \array_key_exists($role, $this->roles->roles())
            : $this->users->isActiveMember($key->createdBy, $this->workspace->id()) && $this->access->userCanGrant($key->createdBy, $role);
    }

    /**
     * A member may have personal tokens: an active member of the workspace holding api.tokens.
     */
    private function ownerAllowed(string $owner): bool
    {
        return $this->users->isActiveMember($owner, $this->workspace->id()) && $this->access->userHolds($owner, Permissions::API_TOKENS);
    }

    private function now(): \DateTimeImmutable
    {
        // To the second, as the table keeps it.
        $now = $this->clock->now();

        return $now->setTime((int) $now->format('H'), (int) $now->format('i'), (int) $now->format('s'));
    }
}
