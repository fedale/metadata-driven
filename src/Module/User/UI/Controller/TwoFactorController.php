<?php

declare(strict_types=1);

namespace App\Module\User\UI\Controller;

use App\Module\User\Application\Session\SignedInSession;
use App\Module\User\Application\TwoFactor\TwoFactorManager;
use App\Module\User\Contract\Exception\UserException;
use App\Module\User\Domain\Exception\InvalidUser;
use App\Shared\Message\MessageTranslator;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\SvgWriter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Two-factor authentication on the account page (docs/access.md): turning it on (a key for an
 * authenticator app, as a QR code and in text, confirmed by a first code), new backup codes,
 * forgetting the trusted devices, turning it off. The sign-in's code page is scheb/2fa-bundle's
 * (security/2fa_form.html.twig).
 */
final class TwoFactorController extends AbstractController
{
    /** The key being set up, in the session until confirmed: ten minutes. */
    private const string PENDING = '_app_totp_setup';
    private const int PENDING_SECONDS = 600;

    public function __construct(
        private readonly TwoFactorManager $twoFactor,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * The key for the app, and the field for its first code. A key is made once per setup: a reload
     * shows the same one, so the app's entry stays right.
     */
    #[Route('/account/2fa/setup', name: 'app_account_2fa_setup', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    public function setup(Request $request, MessageTranslator $messages): Response
    {
        $email = $this->email();
        if ($this->twoFactor->status($email)->enabled) {
            return $this->redirectToRoute('app_account_security', ['_fragment' => 'two-factor'], Response::HTTP_SEE_OTHER);
        }
        $session = $request->getSession();
        try {
            $secret = $this->pendingSecret($session) ?? $this->startSetup($session);
        } catch (UserException $e) {
            // No key to encrypt with, or a setup left too long.
            $this->addFlash('error', $messages->trans($e->text));

            return $this->redirectToRoute('app_account_security', ['_fragment' => 'two-factor'], Response::HTTP_SEE_OTHER);
        }

        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('submit', $request->getPayload()->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }
            try {
                $user = $this->getUser();
                $codes = $this->twoFactor->enable(
                    $email,
                    $request->getPayload()->getString('password'),
                    $secret,
                    $request->getPayload()->getString('code'),
                    $user instanceof SignedInSession ? $user->getSessionId() : null,
                );
                $session->remove(self::PENDING);

                return $this->render('account/two_factor_backup_codes.html.twig', ['codes' => $codes, 'first' => true]);
            } catch (UserException $e) {
                $error = $messages->trans($e->text);
            }
        }

        $uri = $this->twoFactor->provisioningUri($email, $secret);

        return $this->render('account/two_factor_setup.html.twig', [
            'qr_code' => (new Builder(writer: new SvgWriter(), data: $uri, size: 200, margin: 0))->build()->getDataUri(),
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/account/2fa/backup-codes', name: 'app_account_2fa_backup_codes', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function backupCodes(Request $request, MessageTranslator $messages): Response
    {
        try {
            $codes = $this->twoFactor->regenerateBackupCodes($this->email(), $request->getPayload()->getString('password'));
        } catch (UserException $e) {
            $this->addFlash('error', $messages->trans($e->text));

            return $this->redirectToRoute('app_account_security', ['_fragment' => 'two-factor'], Response::HTTP_SEE_OTHER);
        }

        return $this->render('account/two_factor_backup_codes.html.twig', ['codes' => $codes, 'first' => false]);
    }

    #[Route('/account/2fa/forget-devices', name: 'app_account_2fa_forget_devices', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function forgetDevices(): Response
    {
        $this->twoFactor->forgetTrustedDevices($this->email());
        $this->addFlash('success', $this->translator->trans('account.two_factor.devices_forgotten'));

        return $this->redirectToRoute('app_account_security', ['_fragment' => 'two-factor'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/account/2fa/disable', name: 'app_account_2fa_disable', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function disable(Request $request, MessageTranslator $messages): Response
    {
        try {
            $this->twoFactor->disable($this->email(), $request->getPayload()->getString('password'));
            $this->addFlash('success', $this->translator->trans('account.two_factor.disabled'));
        } catch (UserException $e) {
            $this->addFlash('error', $messages->trans($e->text));
        }

        return $this->redirectToRoute('app_account_security', ['_fragment' => 'two-factor'], Response::HTTP_SEE_OTHER);
    }

    private function startSetup(SessionInterface $session): string
    {
        $secret = $this->twoFactor->newSecret();
        $session->set(self::PENDING, ['secret' => $secret, 'expires_at' => time() + self::PENDING_SECONDS]);

        return $secret;
    }

    private function pendingSecret(SessionInterface $session): ?string
    {
        $pending = $session->get(self::PENDING);
        if (!\is_array($pending) || !\is_string($pending['secret'] ?? null) || !\is_int($pending['expires_at'] ?? null)) {
            return null;
        }
        if ($pending['expires_at'] <= time()) {
            $session->remove(self::PENDING);

            throw InvalidUser::twoFactorSetupExpired();
        }

        return $pending['secret'];
    }

    private function email(): string
    {
        return $this->getUser()?->getUserIdentifier() ?? throw $this->createAccessDeniedException();
    }
}
