<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\Dbal;

use App\Module\Api\Domain\OAuth\AllowedApp;
use App\Module\Api\Domain\OAuth\OAuthAccess;
use App\Module\Api\Domain\OAuth\OAuthClient;
use App\Module\Api\Domain\OAuth\OAuthClientKind;
use App\Module\Api\Domain\OAuth\OAuthStorage;
use App\Shared\Database\WorkspaceScope;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * core.oauth_client, core.oauth_auth_code, core.oauth_access_token, core.oauth_refresh_token:
 * the current workspace's rows (its id set by the triggers on insert).
 */
#[AsAlias(OAuthStorage::class)]
final readonly class DbalOAuthStorage implements OAuthStorage
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s';

    private const string CLIENT_COLUMNS = 'c.id, c.client_id, c.name, c.kind, c.redirect_uris, c.secret_hash, c.created_by, c.created_at, c.metadata_fetched_at, c.last_used_at, c.revoked_at, c.portal_object, c.first_party, c.portal_roles';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function addClient(OAuthClient $client, ?string $secretHash): void
    {
        $this->connection->insert('core.oauth_client', [
            'id' => $client->id,
            'client_id' => $client->clientId,
            'name' => $client->name,
            'kind' => $client->kind->value,
            'redirect_uris' => json_encode($client->redirectUris, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES),
            'secret_hash' => $secretHash,
            'created_by' => $client->createdBy,
            'created_at' => $client->createdAt->format(self::TIME_FORMAT),
            'metadata_fetched_at' => $client->metadataFetchedAt?->format(self::TIME_FORMAT),
            'portal_object' => $client->portalObject,
            'first_party' => $client->firstParty,
            'portal_roles' => json_encode($client->portalRoles, \JSON_THROW_ON_ERROR),
        ], ['first_party' => ParameterType::BOOLEAN]);
    }

    public function refreshClient(string $id, string $name, array $redirectUris, \DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            \sprintf('UPDATE core.oauth_client SET name = ?, redirect_uris = ?, metadata_fetched_at = ? WHERE workspace_id = %s AND id = ?', WorkspaceScope::CURRENT),
            [$name, json_encode($redirectUris, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), $at->format(self::TIME_FORMAT), $id],
        );
    }

    public function findClient(string $id): ?OAuthClient
    {
        if (!self::isUuid($id)) {
            return null;
        }
        $row = $this->connection->fetchAssociative(\sprintf('SELECT %s FROM core.oauth_client c WHERE c.workspace_id = %s AND c.id = ?', self::CLIENT_COLUMNS, WorkspaceScope::CURRENT), [$id]);

        return false === $row ? null : self::client($row);
    }

    public function findClientByClientId(string $clientId): ?OAuthClient
    {
        $row = $this->connection->fetchAssociative(\sprintf('SELECT %s FROM core.oauth_client c WHERE c.workspace_id = %s AND c.client_id = ?', self::CLIENT_COLUMNS, WorkspaceScope::CURRENT), [$clientId]);

        return false === $row ? null : self::client($row);
    }

    public function clientSecretHash(string $id): ?string
    {
        $hash = $this->connection->fetchOne(\sprintf('SELECT secret_hash FROM core.oauth_client WHERE workspace_id = %s AND id = ?', WorkspaceScope::CURRENT), [$id]);

        return \is_string($hash) ? $hash : null;
    }

    public function clients(): array
    {
        $rows = $this->connection->fetchAllAssociative(\sprintf('SELECT %s FROM core.oauth_client c WHERE c.workspace_id = %s ORDER BY c.created_at DESC, c.id DESC', self::CLIENT_COLUMNS, WorkspaceScope::CURRENT));

        return array_map(self::client(...), $rows);
    }

    public function portalRedirectUris(): array
    {
        $uris = [];
        foreach ($this->connection->fetchFirstColumn(\sprintf('SELECT redirect_uris FROM core.oauth_client WHERE workspace_id = %s AND portal_object IS NOT NULL AND revoked_at IS NULL', WorkspaceScope::CURRENT)) as $json) {
            array_push($uris, ...self::list($json));
        }

        return $uris;
    }

    public function revokeClient(string $id, \DateTimeImmutable $at): bool
    {
        $revoked = 1 === $this->connection->executeStatement(
            \sprintf('UPDATE core.oauth_client SET revoked_at = ? WHERE workspace_id = %s AND id = ? AND revoked_at IS NULL', WorkspaceScope::CURRENT),
            [$at->format(self::TIME_FORMAT), $id],
        );
        foreach (['oauth_access_token', 'oauth_refresh_token', 'oauth_auth_code'] as $table) {
            $this->connection->executeStatement(
                \sprintf('UPDATE core.%s SET revoked_at = ? WHERE workspace_id = %s AND client = ? AND revoked_at IS NULL', $table, WorkspaceScope::CURRENT),
                [$at->format(self::TIME_FORMAT), $id],
            );
        }

        return $revoked;
    }

    public function touchClient(string $id, \DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            \sprintf('UPDATE core.oauth_client SET last_used_at = :at WHERE workspace_id = %s AND id = :id
             AND (last_used_at IS NULL OR last_used_at < CAST(:at AS TIMESTAMP) - INTERVAL \'1 minute\')', WorkspaceScope::CURRENT),
            ['at' => $at->format(self::TIME_FORMAT), 'id' => $id],
        );
    }

    public function addAuthCode(string $id, string $client, string $member, \DateTimeImmutable $expiresAt, ?string $nonce = null): void
    {
        $this->connection->insert('core.oauth_auth_code', [
            'id' => $id,
            'client' => $client,
            'member' => $member,
            'expires_at' => $expiresAt->format(self::TIME_FORMAT),
            'nonce' => $nonce,
        ]);
    }

    public function authCodeNonce(string $id): ?string
    {
        $nonce = $this->connection->fetchOne(\sprintf('SELECT nonce FROM core.oauth_auth_code WHERE workspace_id = %s AND id = ?', WorkspaceScope::CURRENT), [$id]);

        return \is_string($nonce) ? $nonce : null;
    }

    public function revokeAuthCode(string $id, \DateTimeImmutable $at): void
    {
        $this->revoke('oauth_auth_code', 'id', $id, $at);
    }

    public function isAuthCodeRevoked(string $id): bool
    {
        return $this->isRevoked('oauth_auth_code', 'id', $id);
    }

    public function addAccessToken(string $tokenHash, string $client, string $member, array $scopes, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void
    {
        $this->connection->insert('core.oauth_access_token', [
            'token_hash' => $tokenHash,
            'client' => $client,
            'member' => $member,
            'scopes' => json_encode($scopes, \JSON_THROW_ON_ERROR),
            'created_at' => $createdAt->format(self::TIME_FORMAT),
            'expires_at' => $expiresAt->format(self::TIME_FORMAT),
        ]);
    }

    public function revokeAccessToken(string $tokenHash, \DateTimeImmutable $at): void
    {
        $this->revoke('oauth_access_token', 'token_hash', $tokenHash, $at);
    }

    public function isAccessTokenRevoked(string $tokenHash): bool
    {
        return $this->isRevoked('oauth_access_token', 'token_hash', $tokenHash);
    }

    public function findAccess(string $tokenHash): ?OAuthAccess
    {
        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT %s, t.member, t.scopes, t.expires_at AS token_expires_at, t.revoked_at AS token_revoked_at
             FROM core.oauth_access_token t JOIN core.oauth_client c ON c.id = t.client
             WHERE t.workspace_id = %s AND t.token_hash = ?', self::CLIENT_COLUMNS, WorkspaceScope::CURRENT),
            [$tokenHash],
        );
        if (false === $row) {
            return null;
        }

        return new OAuthAccess(
            self::client($row),
            self::string($row['member']),
            self::list($row['scopes']),
            new \DateTimeImmutable(self::string($row['token_expires_at'])),
            self::time($row['token_revoked_at']),
        );
    }

    public function addRefreshToken(string $id, string $client, string $member, string $accessTokenHash, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void
    {
        $this->connection->insert('core.oauth_refresh_token', [
            'id' => $id,
            'client' => $client,
            'member' => $member,
            'access_token_hash' => $accessTokenHash,
            'created_at' => $createdAt->format(self::TIME_FORMAT),
            'expires_at' => $expiresAt->format(self::TIME_FORMAT),
        ]);
    }

    public function revokeRefreshToken(string $id, \DateTimeImmutable $at): void
    {
        $this->revoke('oauth_refresh_token', 'id', $id, $at);
    }

    public function isRefreshTokenRevoked(string $id): bool
    {
        return $this->isRevoked('oauth_refresh_token', 'id', $id);
    }

    public function allowedBy(string $member, \DateTimeImmutable $now): array
    {
        // The live grants, access and refresh tokens alike; the scopes of the latest access token.
        $rows = $this->connection->fetchAllAssociative(
            \sprintf(<<<'SQL'
                WITH live AS (
                    SELECT client, created_at, expires_at FROM core.oauth_access_token
                     WHERE workspace_id = %2$s AND member = :member AND revoked_at IS NULL AND expires_at > :now
                    UNION ALL
                    SELECT client, created_at, expires_at FROM core.oauth_refresh_token
                     WHERE workspace_id = %2$s AND member = :member AND revoked_at IS NULL AND expires_at > :now
                )
                SELECT %1$s, min(l.created_at) AS since, max(l.expires_at) AS until,
                       (SELECT t.scopes FROM core.oauth_access_token t WHERE t.workspace_id = %2$s AND t.member = :member AND t.client = c.id ORDER BY t.created_at DESC LIMIT 1) AS scopes
                  FROM live l JOIN core.oauth_client c ON c.id = l.client
                 WHERE c.revoked_at IS NULL
                 GROUP BY c.id
                 ORDER BY since DESC
                SQL, self::CLIENT_COLUMNS, WorkspaceScope::CURRENT),
            ['member' => $member, 'now' => $now->format(self::TIME_FORMAT)],
        );

        return array_map(static fn (array $row): AllowedApp => new AllowedApp(
            self::client($row),
            self::list($row['scopes']),
            new \DateTimeImmutable(self::string($row['since'])),
            new \DateTimeImmutable(self::string($row['until'])),
        ), $rows);
    }

    public function revokeGrants(string $member, string $client, \DateTimeImmutable $at): int
    {
        $count = 0;
        foreach (['oauth_access_token', 'oauth_refresh_token', 'oauth_auth_code'] as $table) {
            $count += (int) $this->connection->executeStatement(
                \sprintf('UPDATE core.%s SET revoked_at = ? WHERE workspace_id = %s AND member = ? AND client = ? AND revoked_at IS NULL', $table, WorkspaceScope::CURRENT),
                [$at->format(self::TIME_FORMAT), $member, $client],
            );
        }

        return $count;
    }

    public function changePortalRoles(string $id, array $roles): void
    {
        $this->connection->executeStatement(
            \sprintf('UPDATE core.oauth_client SET portal_roles = ? WHERE workspace_id = %s AND id = ?', WorkspaceScope::CURRENT),
            [json_encode(array_values(array_unique($roles)), \JSON_THROW_ON_ERROR), $id],
        );
    }

    public function renamePortalRole(string $role, string $newName): void
    {
        $this->connection->executeStatement(
            \sprintf('UPDATE core.oauth_client SET portal_roles = (SELECT jsonb_agg(CASE WHEN r = ? THEN ? ELSE r END) FROM jsonb_array_elements_text(portal_roles) r) WHERE workspace_id = %s AND portal_roles @> jsonb_build_array(?::text)', WorkspaceScope::CURRENT),
            [$role, $newName, $role],
        );
    }

    public function renamePortalObject(string $object, string $newName): void
    {
        $this->connection->executeStatement(\sprintf('UPDATE core.oauth_client SET portal_object = ? WHERE workspace_id = %s AND portal_object = ?', WorkspaceScope::CURRENT), [$newName, $object]);
    }

    public function forgetMember(string $member): int
    {
        $count = 0;
        foreach (['oauth_access_token', 'oauth_refresh_token', 'oauth_auth_code'] as $table) {
            $count += (int) $this->connection->executeStatement(\sprintf('DELETE FROM core.%s WHERE workspace_id = %s AND member = ?', $table, WorkspaceScope::CURRENT), [$member]);
        }

        return $count;
    }

    public function collect(\DateTimeImmutable $expiredBefore, \DateTimeImmutable $unusedSince): array
    {
        $at = $expiredBefore->format(self::TIME_FORMAT);
        $tokens = 0;
        foreach (['oauth_access_token', 'oauth_refresh_token', 'oauth_auth_code'] as $table) {
            $tokens += (int) $this->connection->executeStatement(\sprintf('DELETE FROM core.%s WHERE workspace_id = %s AND expires_at < ?', $table, WorkspaceScope::CURRENT), [$at]);
        }
        // Those an admin registered stay until revoked by hand; the revoked ones stay too, so that
        // one known by its metadata document is not known again at its next authorization.
        $clients = (int) $this->connection->executeStatement(
            \sprintf(<<<'SQL'
                DELETE FROM core.oauth_client c
                 WHERE c.workspace_id = %1$s AND c.kind <> 'registered' AND c.revoked_at IS NULL AND COALESCE(c.last_used_at, c.created_at) < ?
                   AND NOT EXISTS (SELECT 1 FROM core.oauth_access_token t WHERE t.workspace_id = %1$s AND t.client = c.id)
                   AND NOT EXISTS (SELECT 1 FROM core.oauth_refresh_token r WHERE r.workspace_id = %1$s AND r.client = c.id)
                SQL, WorkspaceScope::CURRENT),
            [$unusedSince->format(self::TIME_FORMAT)],
        );

        return ['tokens' => $tokens, 'clients' => $clients];
    }

    private function revoke(string $table, string $key, string $value, \DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            \sprintf('UPDATE core.%s SET revoked_at = ? WHERE workspace_id = %s AND %s = ? AND revoked_at IS NULL', $table, WorkspaceScope::CURRENT, $key),
            [$at->format(self::TIME_FORMAT), $value],
        );
    }

    /**
     * Revoked, or never issued here: a code or token this workspace doesn't know is no good.
     */
    private function isRevoked(string $table, string $key, string $value): bool
    {
        $row = $this->connection->fetchAssociative(\sprintf('SELECT revoked_at FROM core.%s WHERE workspace_id = %s AND %s = ?', $table, WorkspaceScope::CURRENT, $key), [$value]);

        return false === $row || null !== $row['revoked_at'];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function client(array $row): OAuthClient
    {
        return new OAuthClient(
            self::string($row['id']),
            self::string($row['client_id']),
            self::string($row['name']),
            OAuthClientKind::tryFrom(self::string($row['kind'])) ?? OAuthClientKind::Dynamic,
            self::list($row['redirect_uris']),
            \is_string($row['secret_hash'] ?? null),
            self::nullable($row['created_by']),
            new \DateTimeImmutable(self::string($row['created_at'])),
            self::time($row['metadata_fetched_at']),
            self::time($row['last_used_at']),
            self::time($row['revoked_at']),
            self::nullable($row['portal_object']),
            true === $row['first_party'],
            self::list($row['portal_roles'] ?? '[]'),
        );
    }

    /**
     * @return list<string>
     */
    private static function list(mixed $json): array
    {
        $values = \is_string($json) ? json_decode($json, true) : null;

        return \is_array($values) ? array_values(array_filter($values, \is_string(...))) : [];
    }

    private static function isUuid(string $id): bool
    {
        return 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id);
    }

    private static function string(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function nullable(mixed $value): ?string
    {
        return \is_scalar($value) ? (string) $value : null;
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        return \is_string($value) ? new \DateTimeImmutable($value) : null;
    }
}
