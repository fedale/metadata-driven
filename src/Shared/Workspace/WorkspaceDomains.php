<?php

declare(strict_types=1);

namespace App\Shared\Workspace;

/**
 * A workspace's own domain (docs/workspaces.md, "A domain of its own"): set, proved with a DNS TXT
 * record, checked again every day, removed. One per workspace; Workspaces resolves a domain while
 * it answers: verified, and not lapsed.
 *
 * A domain is proved by _md-verify.<domain> holding the token generated when it was set: whoever
 * controls the domain's DNS asked for it. Pointing a domain at the server (a CNAME) proves nothing
 * of the sort, anyone can.
 */
interface WorkspaceDomains
{
    /** The name of the TXT record, before the domain. */
    public const string RECORD_PREFIX = '_md-verify.';

    /**
     * The days a verified domain keeps answering once its record is missing: a DNS change gone
     * wrong is fixed before its links break. WorkspaceRegistry's query says the same.
     */
    public const int GRACE_DAYS = 7;

    public function of(Workspace $workspace): ?WorkspaceDomain;

    /**
     * Gives a workspace a domain, replacing the one it had: a new token, not verified yet, so it
     * answers once its record is published and verify() finds it. The same domain again keeps its
     * token and its state.
     *
     * @throws InvalidWorkspaceDomain
     */
    public function set(Workspace $workspace, string $domain): WorkspaceDomain;

    /**
     * Looks the TXT record up now: found, the domain answers (again); missing, a verified domain
     * starts its grace period, if not started yet. Null when the workspace has no domain.
     */
    public function verify(Workspace $workspace): ?WorkspaceDomain;

    /** Whether the workspace had a domain to remove. Its subdomain answers again. */
    public function remove(Workspace $workspace): bool;

    /**
     * The workspaces' ids with a domain, for the daily check: the verified ones (still there?)
     * and the pending ones (published since?).
     *
     * @return list<string>
     */
    public function workspaceIds(): array;
}
