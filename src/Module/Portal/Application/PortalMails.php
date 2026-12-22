<?php

declare(strict_types=1);

namespace App\Module\Portal\Application;

use App\Module\Portal\Domain\Model\PortalLinkKind;
use App\Module\Preference\Contract\FormatsInterface;
use App\Shared\Mail\Mail;
use App\Shared\Mail\Mailer;
use App\Shared\Mail\MailNotSent;
use App\Shared\Workspace\WorkspaceUrls;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The portal's emails, each carrying a link of PortalLinks: an invitation, a reset, a
 * verification of a new address. The link names the current workspace's host as the
 * configuration has it (WorkspaceUrls), never the request's: a request sent with another Host
 * would otherwise mail someone a link handing their token to that host.
 */
final class PortalMails
{
    /** The route of the page each link opens (PortalPasswordController). */
    public const string LINK_ROUTE = 'portal_link';

    public function __construct(
        private readonly Mailer $mailer,
        private readonly WorkspaceUrls $urls,
        private readonly UrlGeneratorInterface $router,
        private readonly FormatsInterface $formats,
        private readonly RequestStack $requests,
        #[Autowire('%kernel.default_locale%')]
        private readonly string $defaultLocale,
    ) {
    }

    /**
     * @throws MailNotSent
     */
    public function send(string $email, PortalLinkKind $kind, string $token, \DateTimeImmutable $expiresAt): void
    {
        // The language of the page that caused it (the back office's, or the portal's), else the
        // installation's: a portal identity has no language of its own yet.
        $locale = $this->requests->getCurrentRequest()?->getLocale() ?? $this->defaultLocale;
        $this->mailer->send(new Mail(
            $email,
            'portal_'.$kind->value,
            'portal_'.$kind->value.'.subject',
            context: [
                'portal_email' => $email,
                'link' => $this->urls->ofCurrent($this->router->generate(self::LINK_ROUTE, ['token' => $token])),
                'expires_at' => $expiresAt,
                'formats' => $this->formats->forAccount([], $locale),
            ],
            locale: $locale,
        ));
    }
}
