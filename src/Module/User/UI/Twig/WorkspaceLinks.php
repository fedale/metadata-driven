<?php

declare(strict_types=1);

namespace App\Module\User\UI\Twig;

use App\Module\User\Domain\Repository\MembershipRepository;
use App\Shared\Workspace\CurrentWorkspace;
use App\Shared\Workspace\Workspaces;
use App\Shared\Workspace\WorkspaceUrls;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;
use Twig\Attribute\AsTwigFunction;

/**
 * The workspaces a user may sign in to, for the workspace switcher of the top bar: each a link to its
 * address, as WorkspaceUrls builds it (its own domain, or its subdomain). Users sign in to each
 * workspace on its own: a session is per host. And the address of the system console, for the
 * account menu of a system admin.
 */
final class WorkspaceLinks
{
    public function __construct(
        private readonly MembershipRepository $memberships,
        private readonly Workspaces $workspaces,
        private readonly CurrentWorkspace $current,
        private readonly RequestStack $requests,
        private readonly WorkspaceUrls $urls,
    ) {
    }

    /**
     * @return list<array{name: string, url: string, current: bool}> empty unless the user may
     *                                                               sign in to two workspaces or more
     */
    #[AsTwigFunction('workspace_links')]
    public function links(string $userId): array
    {
        $ids = $this->memberships->workspacesOf(Uuid::fromString($userId));
        if (null === $this->requests->getCurrentRequest() || \count($ids) < 2) {
            return [];
        }
        $current = $this->current->isSelected() ? $this->current->id() : null;

        $links = [];
        foreach ($ids as $id) {
            $workspace = $this->workspaces->byId($id);
            if (null === $workspace || !$workspace->active) {
                continue;
            }
            $links[] = [
                'name' => $workspace->name,
                'url' => $this->urls->ofWorkspace($workspace),
                'current' => $workspace->id === $current,
            ];
        }
        usort($links, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return \count($links) < 2 ? [] : $links;
    }

    /**
     * The console's home, on its own host (WorkspaceUrls::ofConsole()): signing in there is a
     * session of its own.
     */
    #[AsTwigFunction('console_url')]
    public function consoleUrl(): string
    {
        return $this->urls->ofConsole('/console');
    }
}
