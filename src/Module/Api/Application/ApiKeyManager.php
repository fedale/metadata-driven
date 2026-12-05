<?php

declare(strict_types=1);

namespace App\Module\Api\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Domain\ApiKey;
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
 */
final readonly class ApiKeyManager
{
    public const int NAME_MAX_LENGTH = 100;

    public const int MAX_EXPIRY_DAYS = 3650;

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
     * @return list<ApiKey> newest first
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
        if (!$parsed->matches($hash)) {
            throw ApiKeyRefused::invalid();
        }
        $now = $this->now();
        if ($key->isRevoked()) {
            throw ApiKeyRefused::revoked();
        }
        if ($key->isExpired($now)) {
            throw ApiKeyRefused::expired();
        }
        if (!$this->roleStillGiven($key)) {
            throw ApiKeyRefused::roleNoLongerGiven($key->role);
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

        return null === $key || $key->isRevoked() || $key->isExpired($this->now()) || !$this->roleStillGiven($key) ? null : $key->role;
    }

    /**
     * Its maker can still give its role, as an active member of the workspace (a member removed
     * or deactivated keeps their roles, unused); a key made on the command line, its role exists.
     */
    private function roleStillGiven(ApiKey $key): bool
    {
        return null === $key->createdBy
            ? \array_key_exists($key->role, $this->roles->roles())
            : $this->users->isActiveMember($key->createdBy, $this->workspace->id()) && $this->access->userCanGrant($key->createdBy, $key->role);
    }

    private function now(): \DateTimeImmutable
    {
        // To the second, as the table keeps it.
        $now = $this->clock->now();

        return $now->setTime((int) $now->format('H'), (int) $now->format('i'), (int) $now->format('s'));
    }
}
