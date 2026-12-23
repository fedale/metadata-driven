<?php

declare(strict_types=1);

namespace App\Module\User\UI\Controller;

use App\Module\Preference\Contract\FormatsInterface;
use App\Module\User\Contract\Dto\Profile;
use App\Module\User\Contract\Exception\UserException;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Mail\Mail;
use App\Shared\Mail\Mailer;
use App\Shared\Mail\MailNotSent;
use App\Shared\Message\MessageTranslator;
use App\Shared\Workspace\WorkspaceUrls;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\Email as EmailConstraint;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A member's change of email: asked for on the account's security page with the password, a link
 * mailed to the new address, the change made when it is followed (its page posts, so that a mail
 * scanner opening the link changes nothing), and a notice to the old address.
 *
 * The answer to a request is the same whether another account has the address or not: the page
 * tells no member who else has an account.
 */
final class EmailChangeController extends AbstractController
{
    public function __construct(
        private readonly UserManagerInterface $users,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly Mailer $mailer,
        private readonly WorkspaceUrls $urls,
        private readonly FormatsInterface $formats,
        private readonly LoggerInterface $logger,
        private readonly Security $security,
    ) {
    }

    /**
     * The form, on the security page (AccountController::security()) and here.
     *
     * @return FormInterface<mixed>
     */
    public static function form(FormFactoryInterface $forms, string $action): FormInterface
    {
        return $forms->createNamedBuilder('email_change', FormType::class, null, ['action' => $action])
            ->add('new_email', EmailType::class, [
                'label' => 'account.email_change.new',
                'constraints' => [new NotBlank(), new EmailConstraint()],
            ])
            ->add('password', PasswordType::class, ['label' => 'account.current_password', 'constraints' => [new NotBlank()]])
            ->getForm();
    }

    #[Route('/account/email', name: 'app_account_email', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    public function request(Request $request, MessageTranslator $messages): Response
    {
        $form = self::form($this->forms, $this->generateUrl('app_account_email'))->handleRequest($request);
        $back = $this->redirectToRoute('app_account_security', ['_fragment' => 'email'], Response::HTTP_SEE_OTHER);
        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', $this->translator->trans('account.email_change.invalid'));

            return $back;
        }
        $newEmail = self::text($form, 'new_email');
        try {
            $change = $this->users->requestEmailChange($this->getUser()?->getUserIdentifier() ?? '', self::text($form, 'password'), $newEmail);
        } catch (UserException $e) {
            $this->addFlash('error', $messages->trans($e->text));

            return $back;
        }
        $email = $this->getUser()?->getUserIdentifier() ?? '';
        $newEmail = mb_strtolower(trim($newEmail));
        $locale = $this->users->profile($email)->locale;
        $locale = null === $locale || Profile::AUTO_LOCALE === $locale ? $request->getLocale() : $locale;
        // Whatever the new address, the same mails to the old one and the same answer: a failure
        // is the operator's to see in the log (the mails are queued), never a different page.
        if (null !== $change) {
            $this->send(new Mail(
                $change->newEmail,
                'email_change',
                'email_change.subject',
                context: [
                    'link' => $this->urls->ofCurrent($this->generateUrl('email_change_confirm', ['token' => $change->token])),
                    'old_email' => $change->email,
                    'new_email' => $change->newEmail,
                    'expires_at' => $change->expiresAt,
                    'formats' => $this->formats->forAccount($change->formats, $locale),
                ],
                locale: $locale,
            ));
        }
        // The old address learns of the request at once: if the password was someone else's to
        // type, its owner changes it, and the request goes (UserManager::changePassword()).
        $this->send(new Mail($email, 'email_change_requested', 'email_change_requested.subject', context: ['old_email' => $email, 'new_email' => $newEmail], locale: $locale));
        $this->addFlash('success', $this->translator->trans('account.email_change.sent', ['%email%' => $newEmail]));

        return $back;
    }

    #[Route('/email/change/{token}', name: 'email_change_confirm', requirements: ['token' => '[A-Za-z0-9_-]{43}'], methods: ['GET', 'POST'])]
    public function confirm(string $token, Request $request, MessageTranslator $messages): Response
    {
        $pending = $this->users->openEmailChange($token)
            ?? throw $this->createNotFoundException('This link to change the email is no longer valid.');
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('email_change', $request->getPayload()->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }
            try {
                $changed = $this->users->confirmEmailChange($token);
                $this->notifyOldAddress($changed->email, $changed->newEmail, $changed->locale ?? $request->getLocale());
                // Whoever was signed in was signed in by the old address: that session is over.
                if (null !== $this->security->getUser()) {
                    $this->security->logout(false);
                }
                $this->addFlash('success', $this->translator->trans('account.email_change.done', ['%email%' => $changed->newEmail]));

                return $this->redirectToRoute('app_login', [], Response::HTTP_SEE_OTHER);
            } catch (UserException $e) {
                $error = $messages->trans($e->text);
            }
        }

        $response = $this->render('security/email_change.html.twig', [
            'email' => $pending['email'],
            'new_email' => $pending['new_email'],
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
        // The token is in this page's address: no link of it tells it to another site.
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /**
     * The old address learns of the change: if someone else made it, its owner knows at once.
     */
    private function notifyOldAddress(string $email, string $newEmail, string $locale): void
    {
        try {
            $this->mailer->send(new Mail($email, 'email_changed', 'email_changed.subject', context: ['old_email' => $email, 'new_email' => $newEmail], locale: $locale));
        } catch (MailNotSent $e) {
            // The change is made all the same: the notice is a courtesy, the operator finds it here.
            $this->logger->error('The notice of a change of email could not be sent to the old address: {message}', ['message' => $e->getMessage()]);
        }
    }

    private function send(Mail $mail): void
    {
        try {
            $this->mailer->send($mail);
        } catch (MailNotSent $e) {
            $this->logger->error('An email of a change of email ({template}) could not be sent: {message}', ['template' => $mail->template, 'message' => $e->getMessage()]);
        }
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function text(FormInterface $form, string $child): string
    {
        $value = $form->get($child)->getData();

        return \is_string($value) ? $value : '';
    }
}
