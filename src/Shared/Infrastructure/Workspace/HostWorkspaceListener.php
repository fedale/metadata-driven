<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace;

use App\Shared\Workspace\SystemConsole;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Selects the workspace a request is for, from its host: <slug>.<base host> (acme.example.com,
 * acme.localhost). The base host itself, and any other host, is the default workspace's, when one
 * is configured (app.workspace.default).
 *
 * An unknown or suspended workspace, or no workspace at all, is a 404 before anything else runs:
 * above the firewall (priority 8), so no session or user is loaded for it.
 *
 * The system console, <console label>.<base host>, is no workspace's: its requests run
 * in the system session. Its paths (/console…) answer there only, and the workspaces' paths
 * nowhere else than on a workspace's host.
 *
 * A host outside the base host is first looked up as a workspace's own domain (crm.acme.com),
 * which answers only once verified (WorkspaceDomains), and never for the console. A workspace
 * that has one redirects its subdomain there, for GET and HEAD: one host, so one session and one
 * set of cookies. The other methods are still served on the subdomain, so that a webhook or a
 * form posted to the old address keeps working (a redirect would turn a POST into a GET).
 *
 * The redirect carries the request's path and query, a password reset's or an invitation's token
 * included, to a host the installation doesn't control: so it is temporary (302), never cached by
 * a browser past the domain's removal, and it stops as soon as the domain's TXT record is found
 * missing (the domain may have changed hands), the grace period keeping only the domain itself
 * answering.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 40)]
final class HostWorkspaceListener
{
    /**
     * The account's pages that answer on the console. Its other routes (turning the second factor
     * on or off, the sessions' sign-out, the deletion, the API tokens) do not.
     */
    private const array ACCOUNT_PAGES = ['/account', '/account/preferences', '/account/security', '/account/sessions', '/account/password/change'];

    /**
     * Signing in to the console: the form, the code of the second factor and where it posts, the
     * confirmation of one session per account (SessionTakeoverAuthenticator), a passkey
     * (PasskeyAuthenticator), signing out.
     */
    private const array SIGN_IN_PAGES = ['/login', '/2fa', '/2fa_check', '/login/takeover', '/login/passkey', '/login/passkey/options', '/logout'];

    public function __construct(
        private readonly WorkspaceRegistry $registry,
        private readonly WorkspaceSwitcher $switcher,
        #[Autowire('%app.workspace.base_host%')]
        private readonly string $baseHost,
        #[Autowire('%app.workspace.default%')]
        private readonly string $default,
        #[Autowire('%app.workspace.console_label%')]
        private readonly string $consoleLabel,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $path = rawurldecode($request->getPathInfo());
        $console = str_starts_with($path, SystemConsole::PATH_PREFIX.'/') || SystemConsole::PATH_PREFIX === $path;

        if ($this->isConsoleHost($request->getHost())) {
            // The system console: the system session, the console's paths and
            // signing in only. Its home is the list of workspaces.
            if ('/' === $path) {
                $event->setResponse(new RedirectResponse(SystemConsole::PATH_PREFIX));

                return;
            }
            // The system admin's own account (global, as every account: its pages, its forms
            // posting to them) answers there too, its password reset included, and so do the
            // pages' styles and scripts: in development AssetMapper serves them through the
            // application, under /assets/ (in production the web server does, from public/).
            if (!$console && !\in_array($path, [...self::SIGN_IN_PAGES, ...self::ACCOUNT_PAGES], true) && !str_starts_with($path, '/password/') && !str_starts_with($path, '/_') && !str_starts_with($path, '/assets/')) {
                throw new NotFoundHttpException(\sprintf('No page "%s" on the console.', $path));
            }
            $request->attributes->set(SystemConsole::REQUEST_ATTRIBUTE, true);
            $this->switcher->system();

            return;
        }
        if ($console) {
            throw new NotFoundHttpException('The console is on a host of its own.');
        }

        $host = strtolower($request->getHost());
        $ownHost = $this->isOwnHost($host);
        $workspace = $ownHost ? null : $this->registry->byDomain($host);
        if (null === $workspace) {
            $slug = $this->slug($host);
            $workspace = null === $slug ? null : $this->registry->bySlug($slug);
        }
        if (null === $workspace || !$workspace->active) {
            throw new NotFoundHttpException(\sprintf('No workspace at "%s".', $request->getHost()));
        }
        if ($ownHost && null !== $workspace->domain && !$workspace->domainFailing && \in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            $event->setResponse(new RedirectResponse('https://'.$workspace->domain.$request->getRequestUri(), Response::HTTP_FOUND));

            return;
        }
        $this->switcher->switchTo($workspace);
    }

    /** The base host, or a host under it: never a workspace's own domain. */
    private function isOwnHost(string $host): bool
    {
        $baseHost = strtolower($this->baseHost);

        return '' !== $baseHost && ($host === $baseHost || str_ends_with($host, '.'.$baseHost));
    }

    private function isConsoleHost(string $host): bool
    {
        return '' !== $this->consoleLabel && '' !== $this->baseHost
            && strtolower($host) === strtolower($this->consoleLabel.'.'.$this->baseHost);
    }

    /**
     * The slug a host names, null for none: a subdomain of the base host must be one label.
     */
    public function slug(string $host): ?string
    {
        $suffix = '.'.strtolower($this->baseHost);
        $host = strtolower($host);
        if ('.' !== $suffix && str_ends_with($host, $suffix)) {
            $label = substr($host, 0, -\strlen($suffix));

            return '' === $label || str_contains($label, '.') ? null : $label;
        }

        return '' === $this->default ? null : $this->default;
    }
}
