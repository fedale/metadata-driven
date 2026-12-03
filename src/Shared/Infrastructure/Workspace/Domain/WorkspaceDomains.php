<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace\Domain;

use App\Shared\Workspace\Workspace;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A workspace's own domain (docs/workspaces.md, "A domain of its own"): set, proved with a DNS TXT
 * record, checked again every day, removed. core.workspace_domain holds one per workspace;
 * WorkspaceRegistry reads it, and a domain answers while verified and not lapsed.
 *
 * A domain is proved by _md-verify.<domain> holding the token generated when it was set: whoever
 * controls the domain's DNS asked for it. Pointing a domain at the server (a CNAME) proves nothing
 * of the sort, anyone can.
 */
final class WorkspaceDomains
{
    /** The name of the TXT record, before the domain. */
    public const string RECORD_PREFIX = '_md-verify.';

    /**
     * The days a verified domain keeps answering once its record is missing: a DNS change gone
     * wrong is fixed before its links break. WorkspaceRegistry's query says the same.
     */
    public const int GRACE_DAYS = 7;

    public function __construct(
        private readonly Connection $connection,
        private readonly DomainVerifier $verifier,
        private readonly ClockInterface $clock,
        #[Autowire('%app.workspace.base_host%')]
        private readonly string $baseHost,
    ) {
    }

    public function of(Workspace $workspace): ?WorkspaceDomain
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM core.workspace_domain WHERE workspace_id = ?', [$workspace->id]);

        return false === $row ? null : self::domain($row);
    }

    /**
     * Gives a workspace a domain, replacing the one it had: a new token, not verified yet, so it
     * answers once its record is published and verify() finds it.
     *
     * @throws InvalidDomain
     */
    public function set(Workspace $workspace, string $domain): WorkspaceDomain
    {
        $domain = $this->normalized($domain);
        $owner = $this->connection->fetchOne('SELECT workspace_id FROM core.workspace_domain WHERE domain = ?', [$domain]);
        if (false !== $owner && $owner !== $workspace->id) {
            throw new InvalidDomain(\sprintf('The domain "%s" is another workspace\'s.', $domain));
        }
        $current = $this->of($workspace);
        if (null !== $current && $current->domain === $domain) {
            return $current;
        }
        $this->connection->executeStatement(
            'INSERT INTO core.workspace_domain (workspace_id, domain, token) VALUES (?, ?, ?)'
            .' ON CONFLICT (workspace_id) DO UPDATE SET domain = EXCLUDED.domain, token = EXCLUDED.token,'
            .' verified_at = NULL, last_checked_at = NULL, failing_since = NULL',
            [$workspace->id, $domain, 'md-verify='.bin2hex(random_bytes(16))],
        );

        return $this->of($workspace) ?? throw new \LogicException('The domain just set is gone.');
    }

    /**
     * Looks the TXT record up now: found, the domain answers (again); missing, a verified domain
     * starts its grace period, if not started yet. Null when the workspace has no domain.
     */
    public function verify(Workspace $workspace): ?WorkspaceDomain
    {
        $domain = $this->of($workspace);
        if (null === $domain) {
            return null;
        }
        $now = $this->clock->now();
        if ($this->verifier->hasTxtRecord($domain->recordName(), $domain->token)) {
            $this->connection->executeStatement(
                'UPDATE core.workspace_domain SET verified_at = COALESCE(verified_at, :now), last_checked_at = :now, failing_since = NULL WHERE workspace_id = :id',
                ['now' => $now->format(\DATE_ATOM), 'id' => $workspace->id],
            );
        } else {
            $this->connection->executeStatement(
                'UPDATE core.workspace_domain SET last_checked_at = :now,'
                .' failing_since = CASE WHEN verified_at IS NULL THEN NULL ELSE COALESCE(failing_since, :now) END WHERE workspace_id = :id',
                ['now' => $now->format(\DATE_ATOM), 'id' => $workspace->id],
            );
        }

        return $this->of($workspace);
    }

    /** Whether the workspace had a domain to remove. Its subdomain answers again. */
    public function remove(Workspace $workspace): bool
    {
        return 0 < $this->connection->executeStatement('DELETE FROM core.workspace_domain WHERE workspace_id = ?', [$workspace->id]);
    }

    /**
     * The workspaces' ids with a domain, for the daily check: the verified ones (still there?)
     * and the pending ones (published since?).
     *
     * @return list<string>
     */
    public function workspaceIds(): array
    {
        return array_values(array_filter(
            $this->connection->fetchFirstColumn('SELECT workspace_id FROM core.workspace_domain ORDER BY domain'),
            \is_string(...),
        ));
    }

    /**
     * The domain as it is stored: lower case, no final dot, punycode for an international one.
     *
     * @throws InvalidDomain when it can't be a workspace's
     */
    public function normalized(string $domain): string
    {
        $domain = rtrim(strtolower(trim($domain)), '.');
        if (1 === preg_match('/[^\x20-\x7e]/', $domain)) {
            if (!\function_exists('idn_to_ascii')) {
                throw new InvalidDomain(\sprintf('The domain "%s" is international, and PHP\'s intl extension, which converts it, is missing.', $domain));
            }
            $ascii = idn_to_ascii($domain, \IDNA_NONTRANSITIONAL_TO_ASCII, \INTL_IDNA_VARIANT_UTS46);
            if (false === $ascii) {
                throw new InvalidDomain(\sprintf('"%s" is no domain name.', $domain));
            }
            $domain = $ascii;
        }
        if (false !== filter_var(trim($domain, '[]'), \FILTER_VALIDATE_IP)) {
            throw new InvalidDomain(\sprintf('"%s" is an IP address: a workspace\'s domain is a name.', $domain));
        }
        $baseHost = strtolower($this->baseHost);
        if ('localhost' === $domain || str_ends_with($domain, '.localhost')
            || ('' !== $baseHost && ($domain === $baseHost || str_ends_with($domain, '.'.$baseHost)))) {
            throw new InvalidDomain(\sprintf('The domain "%s" is the installation\'s own: a workspace\'s subdomain answers there already.', $domain));
        }
        if (\strlen($domain) > 253 || !str_contains($domain, '.')
            || 1 !== preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $domain)) {
            throw new InvalidDomain(\sprintf('"%s" is no domain name.', $domain));
        }

        return $domain;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function domain(array $row): WorkspaceDomain
    {
        if (!\is_string($row['workspace_id'] ?? null) || !\is_string($row['domain'] ?? null) || !\is_string($row['token'] ?? null)) {
            throw new \UnexpectedValueException('A row of core.workspace_domain is malformed.');
        }

        return new WorkspaceDomain(
            $row['workspace_id'],
            $row['domain'],
            $row['token'],
            self::time($row['verified_at'] ?? null),
            self::time($row['last_checked_at'] ?? null),
            self::time($row['failing_since'] ?? null),
        );
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        return \is_string($value) ? new \DateTimeImmutable($value) : null;
    }
}
