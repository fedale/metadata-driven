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
 * The portal's emails, each carrying a link: of PortalLinks (an invitation, a reset, a
 * verification of a new address), or of a sign-up (its confirmation, or the forgotten password
 * when the address was taken). The link names the current workspace's host as the
 * configuration has it (WorkspaceUrls), never the request's: a request sent with another Host
 * would otherwise mail someone a link handing their token to that host.
 */
final class PortalMails
{
    /** The route of the page each link opens (PortalPasswordController). */
    public const string LINK_ROUTE = 'portal_link';

    /** The route confirming a sign-up's address (PortalSignupController). */
    public const string SIGNUP_ROUTE = 'portal_signup_confirm';

    /** A portal's "Forgot your password?" (PortalPasswordController). */
    public const string FORGOT_ROUTE = 'portal_password_forgot';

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
        $this->mail($email, 'portal_'.$kind->value, $this->router->generate(self::LINK_ROUTE, ['token' => $token]), $expiresAt);
    }

    /**
     * The link confirming a sign-up's address (PortalSignups).
     *
     * @throws MailNotSent
     */
    public function sendSignup(string $email, string $object, string $token, \DateTimeImmutable $expiresAt): void
    {
        $this->mail($email, 'portal_signup', $this->router->generate(self::SIGNUP_ROUTE, ['object' => $object, 'token' => $token]), $expiresAt);
    }

    /**
     * Someone signed up with an address the portal knows already: no link, the way to the
     * forgotten password instead (the page said the same as for a new address).
     *
     * @throws MailNotSent
     */
    public function sendSignupTaken(string $email, string $object): void
    {
        $this->mail($email, 'portal_signup_taken', $this->router->generate(self::FORGOT_ROUTE, ['object' => $object]), null);
    }

    /**
     * @throws MailNotSent
     */
    private function mail(string $email, string $template, string $path, ?\DateTimeImmutable $expiresAt): void
    {
        // The language of the page that caused it (the back office's, or the portal's), else the
        // installation's: a portal identity has no language of its own yet.
        $locale = $this->requests->getCurrentRequest()?->getLocale() ?? $this->defaultLocale;
        $this->mailer->send(new Mail(
            $email,
            $template,
            $template.'.subject',
            context: [
                'portal_email' => $email,
                'link' => $this->urls->ofCurrent($path),
                'expires_at' => $expiresAt,
                'formats' => $this->formats->forAccount([], $locale),
            ],
            locale: $locale,
        ));
    }
}
