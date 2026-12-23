<?php

declare(strict_types=1);

namespace App\Module\Api\Domain\OAuth;

/**
 * The workspace's applications and what the authorization server issued them (core.oauth_*,
 * row-level security: the current workspace's only).
 */
interface OAuthStorage
{
    public function addClient(OAuthClient $client, ?string $secretHash): void;

    /**
     * Its metadata document read again: its name and redirect URIs, when.
     *
     * @param list<string> $redirectUris
     */
    public function refreshClient(string $id, string $name, array $redirectUris, \DateTimeImmutable $at): void;

    public function findClient(string $id): ?OAuthClient;

    public function findClientByClientId(string $clientId): ?OAuthClient;

    /** The SHA-256 of a confidential client's secret, null for a public one. */
    public function clientSecretHash(string $id): ?string;

    /**
     * @return list<OAuthClient> newest first
     */
    public function clients(): array;

    /**
     * The redirect URIs of the workspace's live portal applications: where the browsers that may
     * call the API from another origin come from (ApiCors).
     *
     * @return list<string>
     */
    public function portalRedirectUris(): array;

    /** Revokes it, and every token it holds. */
    public function revokeClient(string $id, \DateTimeImmutable $at): bool;

    public function touchClient(string $id, \DateTimeImmutable $at): void;

    /**
     * @param string|null $nonce the authorization request's (OpenID Connect), put in the ID token the code is exchanged for
     */
    public function addAuthCode(string $id, string $client, string $member, \DateTimeImmutable $expiresAt, ?string $nonce = null): void;

    /** The nonce kept with the code, if its request sent one. */
    public function authCodeNonce(string $id): ?string;

    public function revokeAuthCode(string $id, \DateTimeImmutable $at): void;

    public function isAuthCodeRevoked(string $id): bool;

    /**
     * @param list<string> $scopes
     */
    public function addAccessToken(string $tokenHash, string $client, string $member, array $scopes, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void;

    public function revokeAccessToken(string $tokenHash, \DateTimeImmutable $at): void;

    public function isAccessTokenRevoked(string $tokenHash): bool;

    public function findAccess(string $tokenHash): ?OAuthAccess;

    public function addRefreshToken(string $id, string $client, string $member, string $accessTokenHash, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void;

    public function revokeRefreshToken(string $id, \DateTimeImmutable $at): void;

    public function isRefreshTokenRevoked(string $id): bool;

    /**
     * The applications the member allowed that still hold a grant (a refresh or an access token
     * not revoked nor expired).
     *
     * @return list<AllowedApp> newest first
     */
    public function allowedBy(string $member, \DateTimeImmutable $now): array;

    /** Revokes the member's tokens of the application: it acts for them no more. */
    public function revokeGrants(string $member, string $client, \DateTimeImmutable $at): int;

    /** Deletes the member's tokens and codes, every application's: an account deleted. */
    public function forgetMember(string $member): int;

    /**
     * The portal roles a portal application is kept to; none: every person of its portal.
     *
     * @param list<string> $roles
     */
    public function changePortalRoles(string $id, array $roles): void;

    /** A portal role renamed: the applications kept to it follow. */
    public function renamePortalRole(string $role, string $newName): void;

    /** The portal object renamed: the applications registered for its portal follow. */
    public function renamePortalObject(string $object, string $newName): void;

    /**
     * Deletes the codes and tokens expired before $expiredBefore, and the applications that
     * registered themselves or were known by their document, unused since $unusedSince and holding
     * no token.
     *
     * @return array{tokens: int, clients: int}
     */
    public function collect(\DateTimeImmutable $expiredBefore, \DateTimeImmutable $unusedSince): array;
}
