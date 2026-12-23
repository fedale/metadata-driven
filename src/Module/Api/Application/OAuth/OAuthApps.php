<?php

declare(strict_types=1);

namespace App\Module\Api\Application\OAuth;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Event\RoleRenamed;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RoleAudience;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyRefused;
use App\Module\Api\Domain\OAuth\AllowedApp;
use App\Module\Api\Domain\OAuth\ClientMetadataSource;
use App\Module\Api\Domain\OAuth\OAuthAccess;
use App\Module\Api\Domain\OAuth\OAuthClient;
use App\Module\Api\Domain\OAuth\OAuthClientKind;
use App\Module\Api\Domain\OAuth\OAuthStorage;
use App\Module\Api\Domain\OAuth\RedirectUris;
use App\Module\Portal\Contract\Event\PortalAccessEnded;
use App\Module\Portal\Contract\Event\PortalObjectRenamed;
use App\Module\Portal\Contract\Event\PortalPasswordChanged;
use App\Module\Portal\Contract\PortalIdentitiesInterface;
use Fedale\SettingBundle\Contract\SettingsManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Uid\Uuid;

/**
 * The applications a member may allow to act for them (OAuth 2, phase 0 of
 * docs/internal/mcp-plan.md): an assistant such as claude.ai, Claude Code, any MCP client.
 *
 * Off until an admin turns them on, per workspace. An application is known three ways: an admin
 * registers it (its secret shown once), it registers itself (RFC 7591, public, marked
 * unverified), or its client_id is the URL of its metadata document (read when a member opens the
 * consent page, again after a day). Each acts as the member who allowed it, within the scopes
 * they gave and their own rights, as long as they are an active member holding api.tokens.
 */
final readonly class OAuthApps
{
    public const string SETTING = 'api.apps_enabled';

    public const int NAME_MAX_LENGTH = 100;

    /** How long a metadata document is trusted before it is read again. */
    private const string METADATA_TTL = '-1 day';

    public function __construct(
        private OAuthStorage $storage,
        private ClientMetadataSource $documents,
        private OAuthMembers $members,
        private SettingsManagerInterface $settings,
        private ClockInterface $clock,
        #[Autowire(param: 'app.oauth.unused_client_days')]
        private int $unusedClientDays,
        private PortalIdentitiesInterface $portal,
        private AccessCheckerInterface $access,
        private WorkspaceRolesInterface $roles,
    ) {
    }

    public function enabled(): bool
    {
        return true === $this->settings->get(self::SETTING, false);
    }

    public function enable(bool $enabled): void
    {
        $this->settings->set(self::SETTING, $enabled, type: 'bool');
    }

    /**
     * An application an admin registers, confidential (a secret, shown once) or public; for a
     * portal object's people ($portalObject), and then perhaps the workspace's own ($firstParty:
     * allowed without the consent page), kept to some of the portal roles ($portalRoles) or not.
     *
     * @param list<string> $redirectUris
     * @param list<string> $portalRoles
     *
     * @throws \InvalidArgumentException a blank or long name, redirect URIs not acceptable, no such portal object, a members' application marked first-party or kept to roles, no such portal role
     */
    public function register(string $name, array $redirectUris, bool $confidential, string $createdBy, ?string $portalObject = null, bool $firstParty = false, array $portalRoles = []): RegisteredApp
    {
        $this->assertPortalRoles($portalObject, $portalRoles);
        if (null !== $portalObject && !\array_key_exists($portalObject, $this->portal->objects())) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a portal object.', $portalObject));
        }
        // The members' applications keep their consent page: an assistant, a tool, never the
        // workspace's own frontend.
        if ($firstParty && null === $portalObject) {
            throw new \InvalidArgumentException('Only a portal\'s application can be the workspace\'s own.');
        }
        // Allowed without its people seeing it, it acts with every portal role they hold, today's
        // and tomorrow's: only a super admin, who could grant any of them, registers one.
        if ($firstParty && !$this->access->canGrant(Permissions::SUPER_ADMIN_ROLE)) {
            throw new \InvalidArgumentException('Only a super admin registers the workspace\'s own application.');
        }
        $name = trim($name);
        if ('' === $name || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('An application is named, in %d characters at most.', self::NAME_MAX_LENGTH));
        }
        $uris = RedirectUris::parse($redirectUris) ?? throw new \InvalidArgumentException(\sprintf('From 1 to %d redirect URIs, https or http on localhost, without a fragment.', RedirectUris::MAX));

        return $this->add($name, OAuthClientKind::Registered, $uris, $confidential, $createdBy, $portalObject, $firstParty, $portalRoles);
    }

    /**
     * Keeps a portal's application to some of the portal roles, or opens it to every person of
     * its portal ($everyone, said so: an empty list ticked by mistake must not open it). Those
     * who no longer hold one stop at their next request.
     *
     * The roles deleted since stay in the list, whatever is ticked: a form can't show them, and
     * dropping them could leave the list empty, which is everyone. Only $everyone clears them.
     *
     * The workspace's own application (first-party, allowed without its consent page) is a super
     * admin's, as when it was registered.
     *
     * @param list<string> $roles
     *
     * @throws \InvalidArgumentException no such application, a members' one, a revoked one, the workspace's own one for whoever isn't a super admin, no such portal role, no role and not everyone
     */
    public function keepToRoles(string $id, array $roles, bool $everyone = false): void
    {
        $client = $this->storage->findClient($id);
        if (null === $client || $client->isRevoked()) {
            throw new \InvalidArgumentException('No such application.');
        }
        if ($client->firstParty && !$this->access->canGrant(Permissions::SUPER_ADMIN_ROLE)) {
            throw new \InvalidArgumentException('Only a super admin changes who uses the workspace\'s own application.');
        }
        if (null === $client->portalObject) {
            throw new \InvalidArgumentException('Only a portal\'s application is kept to portal roles.');
        }
        if ($everyone) {
            $this->storage->changePortalRoles($id, []);

            return;
        }
        $this->assertPortalRoles($client->portalObject, $roles);
        $kept = array_values(array_unique([...$roles, ...array_diff($client->portalRoles, array_keys($this->roles->roles(RoleAudience::Portal)))]));
        if ([] === $kept) {
            throw new \InvalidArgumentException('Tick a role, or open the application to every person of its portal.');
        }
        $this->storage->changePortalRoles($id, $kept);
    }

    /**
     * The portal roles an application may be kept to.
     *
     * @return array<string, string> name => description (the name when it has none)
     */
    public function portalRoles(): array
    {
        $roles = [];
        foreach ($this->roles->roles(RoleAudience::Portal) as $name => $description) {
            $roles[$name] = $description ?? $name;
        }

        return $roles;
    }

    #[AsEventListener]
    public function onRoleRenamed(RoleRenamed $event): void
    {
        $this->storage->renamePortalRole($event->role, $event->newName);
    }

    /**
     * @param list<string> $roles
     */
    private function assertPortalRoles(?string $portalObject, array $roles): void
    {
        if ([] === $roles) {
            return;
        }
        if (null === $portalObject) {
            throw new \InvalidArgumentException('Only a portal\'s application is kept to portal roles.');
        }
        foreach ($roles as $role) {
            if (!\array_key_exists($role, $this->roles->roles(RoleAudience::Portal))) {
                throw new \InvalidArgumentException(\sprintf('"%s" is not a portal role.', $role));
            }
        }
    }

    /**
     * An application registering itself (RFC 7591): its metadata as it sends them; public, unless
     * it asks for a secret.
     *
     * @param array<mixed> $metadata
     *
     * @throws ClientRegistrationRefused
     */
    public function registerDynamic(array $metadata): RegisteredApp
    {
        $uris = RedirectUris::parse($metadata['redirect_uris'] ?? null) ?? throw ClientRegistrationRefused::redirectUris();
        $method = $metadata['token_endpoint_auth_method'] ?? 'none';
        if (!\in_array($method, ['none', 'client_secret_basic', 'client_secret_post'], true)) {
            throw ClientRegistrationRefused::metadata('token_endpoint_auth_method: none, client_secret_basic or client_secret_post.');
        }
        if (!self::onlyAmong($metadata['grant_types'] ?? ['authorization_code'], ['authorization_code', 'refresh_token'])) {
            throw ClientRegistrationRefused::metadata('grant_types: authorization_code and refresh_token only.');
        }
        if (!self::onlyAmong($metadata['response_types'] ?? ['code'], ['code'])) {
            throw ClientRegistrationRefused::metadata('response_types: code only.');
        }
        $name = \is_string($metadata['client_name'] ?? null) ? trim($metadata['client_name']) : '';
        if ('' === $name) {
            $name = (string) parse_url($uris[0], \PHP_URL_HOST);
        }

        return $this->add(mb_substr($name, 0, self::NAME_MAX_LENGTH), OAuthClientKind::Dynamic, $uris, 'none' !== $method, null);
    }

    /**
     * The application of an authorization request, for the consent page of a signed-in member:
     * one known, or, when its client_id is the URL of its metadata document, that document read
     * (again after a day; kept as it was when unreadable then). Null for none, or one revoked.
     */
    public function forConsent(string $clientId): ?OAuthClient
    {
        $client = $this->storage->findClientByClientId($clientId);
        if (null !== $client && $client->isRevoked()) {
            return null;
        }
        if (!$this->documents->isDocumentUrl($clientId) || (null !== $client && OAuthClientKind::Metadata !== $client->kind)) {
            return $client;
        }
        $now = $this->now();
        if (null !== $client && null !== $client->metadataFetchedAt && $client->metadataFetchedAt > $now->modify(self::METADATA_TTL)) {
            return $client;
        }
        $document = $this->documents->read($clientId);
        if (null === $document) {
            return $client;
        }
        if (null === $client) {
            $client = new OAuthClient(Uuid::v7()->toRfc4122(), $clientId, $document['name'], OAuthClientKind::Metadata, $document['redirect_uris'], false, null, $now, $now);
            $this->storage->addClient($client, null);

            return $client;
        }
        $this->storage->refreshClient($client->id, $document['name'], $document['redirect_uris'], $now);

        return $this->storage->findClient($client->id);
    }

    /**
     * Whoever is signed in may allow applications at all ($client null), or this one: a member a
     * members' application, a portal user their portal's (OAuthMembers).
     */
    public function memberAllowed(string $identifier, ?OAuthClient $client = null): bool
    {
        return $this->members->allowed($identifier, $client);
    }

    /**
     * The portal object of a registered application of the workspace, live, before anyone signs
     * in: never fetching a metadata document (an application of a document is a members'). Null
     * for a members' application, or none.
     */
    public function portalObjectOf(string $clientId): ?string
    {
        return $this->known($clientId)?->portalObject;
    }

    /**
     * A registered application of the workspace, live, by its client_id: never fetching a
     * metadata document. Null for none, or one revoked.
     */
    public function known(string $clientId): ?OAuthClient
    {
        $client = '' === $clientId ? null : $this->storage->findClientByClientId($clientId);

        return null === $client || $client->isRevoked() ? null : $client;
    }

    /**
     * The origins whose browsers may call the API and the token endpoint (CORS): those of the
     * redirect URIs of the workspace's live portal applications, an admin's choice each. Not the
     * members' applications: anyone may register one by itself (RFC 7591), and its address would
     * open the API to any site. None while the applications are off.
     *
     * @return list<string> scheme://host[:port], lower-case
     */
    public function corsOrigins(): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $origins = [];
        foreach ($this->storage->portalRedirectUris() as $uri) {
            $parts = parse_url($uri);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            if (!\in_array($scheme, ['https', 'http'], true) || !isset($parts['host'])) {
                continue;
            }
            $origins[] = $scheme.'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
        }

        return array_values(array_unique($origins));
    }

    /**
     * The portal objects an application may be registered for.
     *
     * @return array<string, string> name => label
     */
    public function portalObjects(): array
    {
        return $this->portal->objects();
    }

    /**
     * A portal identity may act no longer (deactivated, removed): what it allowed goes, at once,
     * rather than at its tokens' next use.
     */
    #[AsEventListener]
    public function onPortalAccessEnded(PortalAccessEnded $event): void
    {
        $this->storage->forgetMember($event->identifier);
    }

    /**
     * A portal identity's password set, changed or reset: what it allowed goes, as a reset is
     * how an account is taken back from whoever held it. The person allows them again.
     */
    #[AsEventListener]
    public function onPortalPasswordChanged(PortalPasswordChanged $event): void
    {
        $this->storage->forgetMember($event->identifier);
    }

    #[AsEventListener]
    public function onPortalObjectRenamed(PortalObjectRenamed $event): void
    {
        $this->storage->renamePortalObject($event->object, $event->newName);
    }

    /**
     * @return list<OAuthClient> newest first
     */
    public function clients(): array
    {
        return $this->storage->clients();
    }

    public function find(string $id): ?OAuthClient
    {
        return $this->storage->findClient($id);
    }

    /**
     * Revokes the application, and every grant it holds: no member's tokens work any more.
     *
     * @return bool false for no such application, or one revoked already
     */
    public function revoke(string $id): bool
    {
        return null !== $this->storage->findClient($id) && $this->storage->revokeClient($id, $this->now());
    }

    /**
     * @return list<AllowedApp> newest first
     */
    public function allowedBy(string $member): array
    {
        return $this->storage->allowedBy($member, $this->now());
    }

    /**
     * The member takes their permission back: the application's tokens for them revoked.
     *
     * @return bool false for no grant of theirs to revoke
     */
    public function revokeFor(string $member, string $id): bool
    {
        return null !== $this->storage->findClient($id) && $this->storage->revokeGrants($member, $id, $this->now()) > 0;
    }

    /** A deleted account, or a member's new password: its grants, every application's, deleted. */
    public function forgetAccount(string $email): void
    {
        $this->storage->forgetMember($email);
    }

    /**
     * The expired codes and tokens deleted, and the applications that came by themselves left
     * unused for app.oauth.unused_client_days.
     *
     * @return array{tokens: int, clients: int}
     */
    public function collect(): array
    {
        $now = $this->now();

        return $this->storage->collect($now, $now->modify(\sprintf('-%d days', $this->unusedClientDays)));
    }

    /**
     * An access token's grant, checked: the door of every /api/ request bearing one.
     *
     * @param string $tokenHash the SHA-256 of its identifier
     *
     * @throws ApiKeyRefused
     */
    public function authenticate(string $tokenHash): OAuthAccess
    {
        if (!$this->enabled()) {
            throw ApiKeyRefused::appToken('applications are turned off in this workspace');
        }
        $access = $this->storage->findAccess($tokenHash) ?? throw ApiKeyRefused::appToken('unknown');
        $now = $this->now();
        if (null !== $access->revokedAt || $access->client->isRevoked()) {
            throw ApiKeyRefused::appToken('revoked');
        }
        if ($access->expiresAt <= $now) {
            throw ApiKeyRefused::appToken('expired');
        }
        if (!$this->members->allowed($access->member, $access->client)) {
            throw ApiKeyRefused::appToken($access->client->isPortal() ? 'its portal user may no longer sign in (their access was deactivated or removed)' : 'its member may no longer allow applications (they lost the permission api.tokens, left the workspace, or their account was deactivated)');
        }
        $this->storage->touchClient($access->client->id, $now);

        return $access;
    }

    /**
     * @param list<string> $redirectUris
     * @param list<string> $portalRoles
     */
    private function add(string $name, OAuthClientKind $kind, array $redirectUris, bool $confidential, ?string $createdBy, ?string $portalObject = null, bool $firstParty = false, array $portalRoles = []): RegisteredApp
    {
        $secret = $confidential ? 'mdos_'.bin2hex(random_bytes(32)) : null;
        $client = new OAuthClient(
            Uuid::v7()->toRfc4122(),
            'mdc_'.bin2hex(random_bytes(16)),
            $name,
            $kind,
            $redirectUris,
            $confidential,
            $createdBy,
            $this->now(),
            portalObject: $portalObject,
            firstParty: $firstParty,
            portalRoles: array_values(array_unique($portalRoles)),
        );
        $this->storage->addClient($client, null === $secret ? null : hash('sha256', $secret));

        return new RegisteredApp($client, $secret);
    }

    /**
     * A list of strings, each one of $allowed.
     *
     * @param list<string> $allowed
     */
    private static function onlyAmong(mixed $values, array $allowed): bool
    {
        if (!\is_array($values)) {
            return false;
        }
        foreach ($values as $value) {
            if (!\in_array($value, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    private function now(): \DateTimeImmutable
    {
        // To the second, as the tables keep it.
        $now = $this->clock->now();

        return $now->setTime((int) $now->format('H'), (int) $now->format('i'), (int) $now->format('s'));
    }
}
