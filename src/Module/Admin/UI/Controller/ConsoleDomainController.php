<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Controller;

use App\Shared\SystemLog\SystemAdminLog;
use App\Shared\SystemLog\SystemAdminOutcome;
use App\Shared\Workspace\InvalidWorkspaceDomain;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\WorkspaceDomains;
use App\Shared\Workspace\WorkspaceDomainState;
use App\Shared\Workspace\Workspaces;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A workspace's own domain on the system console (docs/workspaces.md, "A domain of its own"): set,
 * verify, remove, from the section of its page (console/_workspace_domain.html.twig). The
 * counterpart of the workspace:domain:* commands, recorded in the system admins' log as they are.
 */
#[Route('/console/workspaces/{slug}/domain', name: 'console_domain_')]
final class ConsoleDomainController extends AbstractController
{
    public function __construct(
        private readonly Workspaces $workspaces,
        private readonly WorkspaceDomains $domains,
        private readonly SystemAdminLog $log,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('', name: 'set', methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function set(string $slug, Request $request): Response
    {
        $workspace = $this->workspaceOr404($slug);
        $domain = trim($request->getPayload()->getString('domain'));
        try {
            $set = $this->domains->set($workspace, $domain);
            $this->log->record('workspace.domain_set', $workspace, details: ['domain' => $set->domain]);
            $this->addFlash('success', $this->translator->trans('console.domain.set_done', ['%domain%' => $set->domain]));
        } catch (InvalidWorkspaceDomain $e) {
            $this->log->record('workspace.domain_set', $workspace, outcome: SystemAdminOutcome::Refused, details: ['domain' => $domain, 'reason' => $e->getMessage()]);
            $this->addFlash('error', $this->translator->trans('console.domain.invalid', ['%domain%' => $domain]));
        }

        return $this->back($workspace);
    }

    #[Route('/verify', name: 'verify', methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function verify(string $slug): Response
    {
        $workspace = $this->workspaceOr404($slug);
        $domain = $this->domains->verify($workspace) ?? throw $this->createNotFoundException('The workspace has no domain.');
        if (WorkspaceDomainState::Verified === $domain->state($this->clock->now())) {
            $this->log->record('workspace.domain_verified', $workspace, details: ['domain' => $domain->domain]);
            $this->addFlash('success', $this->translator->trans('console.domain.verified', ['%domain%' => $domain->domain]));
        } else {
            $this->log->record('workspace.domain_verified', $workspace, outcome: SystemAdminOutcome::Refused, details: ['domain' => $domain->domain, 'reason' => 'record_missing']);
            $this->addFlash('error', $this->translator->trans('console.domain.not_found', ['%record%' => $domain->recordName()]));
        }

        return $this->back($workspace);
    }

    #[Route('/remove', name: 'remove', methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function remove(string $slug): Response
    {
        $workspace = $this->workspaceOr404($slug);
        $domain = $workspace->domain ?? $this->domains->of($workspace)?->domain;
        if ($this->domains->remove($workspace)) {
            $this->log->record('workspace.domain_removed', $workspace, details: ['domain' => $domain]);
            $this->addFlash('success', $this->translator->trans('console.domain.removed', ['%slug%' => $workspace->slug]));
        }

        return $this->back($workspace);
    }

    private function back(Workspace $workspace): Response
    {
        return $this->redirectToRoute('console_workspace_show', ['slug' => $workspace->slug, '_fragment' => 'domain'], Response::HTTP_SEE_OTHER);
    }

    private function workspaceOr404(string $slug): Workspace
    {
        return $this->workspaces->bySlug($slug) ?? throw $this->createNotFoundException(\sprintf('No workspace "%s".', $slug));
    }
}
