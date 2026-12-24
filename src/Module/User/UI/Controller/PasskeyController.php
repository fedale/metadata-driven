<?php

declare(strict_types=1);

namespace App\Module\User\UI\Controller;

use App\Module\User\Application\Passkey\PasskeyCeremony;
use App\Module\User\Application\Passkey\PasskeyManager;
use App\Module\User\Application\Passkey\PendingCeremony;
use App\Module\User\Contract\Dto\Profile;
use App\Module\User\Contract\Exception\UserException;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Domain\Exception\InvalidUser;
use App\Shared\Mail\Mail;
use App\Shared\Mail\Mailer;
use App\Shared\Mail\MailNotSent;
use App\Shared\Message\MessageTranslator;
use App\Shared\Workspace\WorkspaceUrls;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Passkeys (docs/access.md): adding, renaming and removing them on the account's security page,
 * and the options of a sign-in. The passkey controller of the page (passkey_controller.js) talks
 * to the browser; the sign-in itself is PasskeyAuthenticator's.
 */
final class PasskeyController extends AbstractController
{
    public function __construct(
        private readonly PasskeyManager $passkeys,
        private readonly PasskeyCeremony $ceremony,
        private readonly ClockInterface $clock,
        private readonly TranslatorInterface $translator,
        private readonly MessageTranslator $messages,
        private readonly UserManagerInterface $users,
        private readonly Mailer $mailer,
        private readonly WorkspaceUrls $urls,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/login/passkey/options', name: 'app_login_passkey_options', methods: ['POST'])]
    public function signInOptions(Request $request): JsonResponse
    {
        if (!$this->ceremony->isAvailableOn($request->getHost())) {
            throw $this->createNotFoundException('No passkey on this host.');
        }
        $options = $this->ceremony->requestOptions();
        PendingCeremony::storeSignIn($request->getSession(), $options, $this->clock->now());

        return self::options($options);
    }

    #[Route('/login/passkey', name: 'app_login_passkey', methods: ['POST'])]
    public function signIn(): never
    {
        throw new \LogicException('Intercepted by the firewall (PasskeyAuthenticator).');
    }

    /**
     * The password first: only then the browser may make a passkey.
     */
    #[Route('/account/passkeys/options', name: 'app_account_passkey_options', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function creationOptions(Request $request): JsonResponse
    {
        try {
            if (!$this->ceremony->isAvailableOn($request->getHost())) {
                throw InvalidUser::passkeyUnavailable();
            }
            $options = $this->passkeys->creationOptions($this->email(), $request->getPayload()->getString('password'));
        } catch (UserException $e) {
            return new JsonResponse(['error' => $this->messages->trans($e->text)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        PendingCeremony::storeCreation($request->getSession(), $options, $this->email(), $this->clock->now());

        return self::options($options);
    }

    #[Route('/account/passkeys', name: 'app_account_passkey_add', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function add(Request $request): Response
    {
        return $this->change('account.passkeys.added', function () use ($request): void {
            $payload = $request->getPayload();
            $this->passkeys->add(
                $this->email(),
                $payload->getString('credential'),
                PendingCeremony::takeCreation($request->getSession(), $this->email(), $this->clock->now()) ?? throw InvalidUser::passkeyExpired(),
                $request->getSchemeAndHttpHost(),
                $payload->getString('name'),
            );
            $this->notifyOwner(trim($payload->getString('name')), $request);
        });
    }

    #[Route('/account/passkeys/{id}/rename', name: 'app_account_passkey_rename', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function rename(string $id, Request $request): Response
    {
        return $this->change('account.passkeys.renamed', fn () => $this->passkeys->rename($this->email(), $id, $request->getPayload()->getString('name')));
    }

    #[Route('/account/passkeys/{id}/remove', name: 'app_account_passkey_remove', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function remove(string $id): Response
    {
        return $this->change('account.passkeys.removed', fn () => $this->passkeys->remove($this->email(), $id));
    }

    /**
     * @param \Closure(): void $change
     */
    private function change(string $done, \Closure $change): Response
    {
        try {
            $change();
            $this->addFlash('success', $this->translator->trans($done));
        } catch (UserException $e) {
            $this->addFlash('error', $this->messages->trans($e->text));
        }

        return $this->redirectToRoute('app_account_security', ['_fragment' => 'passkeys'], Response::HTTP_SEE_OTHER);
    }

    /**
     * The account's address learns of a new way to sign in: if someone else added it, its owner
     * knows at once.
     */
    private function notifyOwner(string $name, Request $request): void
    {
        $email = $this->email();
        $locale = $this->users->profile($email)->locale;
        try {
            $this->mailer->send(new Mail(
                $email,
                'passkey_added',
                'passkey_added.subject',
                context: ['account_email' => $email, 'name' => $name, 'link' => $this->urls->ofCurrent($this->generateUrl('app_account_security', ['_fragment' => 'passkeys']))],
                locale: null === $locale || Profile::AUTO_LOCALE === $locale ? $request->getLocale() : $locale,
            ));
        } catch (MailNotSent $e) {
            // The passkey is added all the same: the operator finds it here.
            $this->logger->error('The notice of a new passkey could not be sent: {message}', ['message' => $e->getMessage()]);
        }
    }

    private static function options(string $json): JsonResponse
    {
        $response = JsonResponse::fromJsonString($json);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function email(): string
    {
        return $this->getUser()?->getUserIdentifier() ?? throw $this->createAccessDeniedException();
    }
}
