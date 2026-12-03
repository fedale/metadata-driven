<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace;

use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\Workspaces;
use Doctrine\DBAL\Connection;

/**
 * The workspaces of core.workspace, read with DBAL: before any workspace is selected, by the request's
 * host or the command's --workspace, and by the schema tools.
 */
final class WorkspaceRegistry implements Workspaces
{
    /**
     * A workspace's columns, with its own domain while it answers: verified, and its TXT record not
     * missing for longer than the grace period (WorkspaceDomains::GRACE_DAYS).
     */
    private const string SELECT = 'SELECT w.id, w.slug, w.name, w.number, w.data_schema, w.rbac_schema, w.status, w.plan, d.domain, d.failing_since IS NOT NULL AS domain_failing'
        .' FROM core.workspace w LEFT JOIN core.workspace_domain d ON d.workspace_id = w.id AND d.verified_at IS NOT NULL'
        ." AND (d.failing_since IS NULL OR d.failing_since > now() - INTERVAL '7 days')";

    /** What a schema name of the registry may be: it goes into SQL and the search_path unquoted. */
    private const string SCHEMA_NAME = '/^[a-z_][a-z0-9_]{0,62}$/';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function bySlug(string $slug): ?Workspace
    {
        $row = $this->connection->fetchAssociative(self::SELECT.' WHERE w.slug = ?', [$slug]);

        return false === $row ? null : self::workspace($row);
    }

    public function byId(string $id): ?Workspace
    {
        $row = $this->connection->fetchAssociative(self::SELECT.' WHERE w.id::text = ?', [$id]);

        return false === $row ? null : self::workspace($row);
    }

    public function byDomain(string $domain): ?Workspace
    {
        $row = $this->connection->fetchAssociative(self::SELECT.' WHERE d.domain = ?', [strtolower(rtrim($domain, '.'))]);

        return false === $row ? null : self::workspace($row);
    }

    /**
     * @return list<Workspace> by slug
     */
    public function all(): array
    {
        return array_map(
            self::workspace(...),
            $this->connection->fetchAllAssociative(self::SELECT.' ORDER BY w.slug'),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function workspace(array $row): Workspace
    {
        $id = $row['id'];
        $slug = $row['slug'];
        $name = $row['name'];
        $number = $row['number'];
        $dataSchema = $row['data_schema'];
        $rbacSchema = $row['rbac_schema'];
        if (!\is_string($id) || !\is_string($slug) || !\is_string($name) || !(\is_int($number) || is_numeric($number))
            || !\is_string($dataSchema) || 1 !== preg_match(self::SCHEMA_NAME, $dataSchema)
            || !\is_string($rbacSchema) || 1 !== preg_match(self::SCHEMA_NAME, $rbacSchema)) {
            throw new \UnexpectedValueException(\sprintf('The row of workspace "%s" in core.workspace is malformed.', \is_string($slug) ? $slug : '?'));
        }

        return new Workspace($id, $slug, $name, (int) $number, $dataSchema, $rbacSchema, 'active' === $row['status'], \is_string($row['plan'] ?? null) ? $row['plan'] : null, \is_string($row['domain'] ?? null) ? $row['domain'] : null, true === $row['domain_failing'] || 't' === $row['domain_failing']);
    }
}
