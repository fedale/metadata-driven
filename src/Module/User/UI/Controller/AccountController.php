<?php

declare(strict_types=1);

namespace App\Module\User\UI\Controller;

use App\Module\User\Application\Deletion\AccountDeletion;
use App\Module\User\Application\Photo\AccountPhotos;
use App\Module\User\Application\Photo\PhotoSize;
use App\Module\User\Application\Session\DeviceLabel;
use App\Module\User\Application\Session\SessionRecord;
use App\Module\User\Application\Session\SignedInSession;
use App\Module\User\Application\Session\UserSessions;
use App\Module\User\Application\TwoFactor\TwoFactorManager;
use App\Module\User\Contract\Dto\Profile;
use App\Module\User\Contract\Exception\UserException;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Message\MessageTranslator;
use App\Shared\Workspace\Workspaces;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The signed-in user's own account: their profile (photo and name), their preferences (theme and
 * notifications, saved as they change), their password and second factor, their sessions, any of
 * which but this one they can sign out, and the deletion of the account.
 * Accounts are global: the same page in every workspace, and on the console.
 */
final class AccountController extends AbstractController
{
    /** The browser's copy of the theme, read by base.html.twig before anyone signs in. */
    private const string THEME_COOKIE = 'md_theme';

    /**
     * @param UserProviderInterface<UserInterface> $userProvider
     */
    public function __construct(
        private readonly UserManagerInterface $users,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly Security $security,
        #[Autowire(service: 'security.user.provider.concrete.app_users')]
        private readonly UserProviderInterface $userProvider,
        private readonly UserSessions $sessions,
        private readonly Workspaces $workspaces,
        private readonly AccountPhotos $photos,
        private readonly TwoFactorManager $twoFactor,
        private readonly AccountDeletion $deletion,
    ) {
    }

    #[Route('/account', name: 'app_account', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    public function show(Request $request, MessageTranslator $messages): Response
    {
        $email = $this->getUser()?->getUserIdentifier() ?? '';
        $profile = $this->users->profile($email);

        // The photo and the name, in one form: a photo chosen is saved first, and a refused one
        // leaves the name unsaved too, so that nothing of the form is lost.
        $profileForm = $this->forms->createNamedBuilder('profile', FormType::class, ['first_name' => $profile->firstName, 'last_name' => $profile->lastName])
            ->add('photo', FileType::class, [
                'label' => 'account.photo.file',
                'required' => false,
                'attr' => ['accept' => 'image/jpeg,image/png,image/webp'],
                'constraints' => [
                    new Image(maxSize: '5M', mimeTypes: ['image/jpeg', 'image/png', 'image/webp'], mimeTypesMessage: 'account_photo.wrong_type'),
                ],
            ])
            ->add('first_name', TextType::class, ['label' => 'account.first_name', 'required' => false])
            ->add('last_name', TextType::class, ['label' => 'account.last_name', 'required' => false])
            ->getForm()
            ->handleRequest($request);
        if ($profileForm->isSubmitted() && $profileForm->isValid()) {
            $file = $profileForm->get('photo')->getData();
            try {
                if ($file instanceof UploadedFile) {
                    $this->users->changePhoto($email, $file->getPathname());
                }
                $this->users->rename($email, self::nullable($profileForm, 'first_name'), self::nullable($profileForm, 'last_name'));
                $this->addFlash('success', $this->translator->trans('account.profile_saved'));

                return $this->signedInAgain($email);
            } catch (UserException $e) {
                $profileForm->get('photo')->addError(new FormError($messages->trans($e->text)));
            }
        }

        $notifications = $this->forms->createNamedBuilder('notifications', FormType::class, ['by_email' => $profile->notifyByEmail])
            ->add('by_email', CheckboxType::class, ['label' => 'account.by_email', 'help' => 'account.by_email_help', 'required' => false])
            ->getForm()
            ->handleRequest($request);
        if ($notifications->isSubmitted() && $notifications->isValid()) {
            $this->users->chooseNotificationsByEmail($email, true === $notifications->get('by_email')->getData());

            return $this->saved($request, 'account.notifications_saved');
        }

        $appearance = $this->forms->createNamedBuilder('appearance', FormType::class, ['theme' => $profile->theme ?? ''])
            ->add('theme', ChoiceType::class, [
                'label' => 'account.theme',
                'help' => 'account.theme_help',
                'choices' => ['account.theme_system' => '', 'account.theme_light' => 'light', 'account.theme_dark' => 'dark'],
                'expanded' => true,
                'placeholder' => false,
                'attr' => ['class' => 'gv-segmented'],
            ])
            ->getForm()
            ->handleRequest($request);
        if ($appearance->isSubmitted() && $appearance->isValid()) {
            $theme = self::nullable($appearance, 'theme');
            $this->users->changeTheme($email, $theme);

            return self::withThemeCookie($this->saved($request, 'account.theme_saved'), $theme);
        }

        $password = $this->forms->createNamedBuilder('password', FormType::class)
            ->add('current', PasswordType::class, ['label' => 'account.current_password'])
            ->add('new', RepeatedType::class, [
                'type' => PasswordType::class,
                'invalid_message' => $this->translator->trans('account.passwords_differ'),
                'first_options' => ['label' => 'account.new_password', 'help' => 'account.new_password_help'],
                'second_options' => ['label' => 'account.repeat_password'],
            ])
            ->getForm()
            ->handleRequest($request);
        if ($password->isSubmitted() && $password->isValid()) {
            try {
                $this->users->changePassword($email, self::text($password, 'current'), self::text($password, 'new'));
                $this->addFlash('success', $this->translator->trans('account.password_changed'));

                return $this->signedInAgain($email);
            } catch (UserException $e) {
                $password->get('current')->addError(new FormError($messages->trans($e->text)));
            }
        }

        return $this->render('account/show.html.twig', [
            'email' => $profile->email,
            'profile' => $profile,
            'profile_form' => $profileForm->createView(),
            'notifications_form' => $notifications->createView(),
            'appearance_form' => $appearance->createView(),
            'password_form' => $password->createView(),
            'sessions' => $this->sessionRows(),
            'two_factor' => $this->twoFactor->status($email),
        ], new Response(status: ($profileForm->isSubmitted() || $notifications->isSubmitted() || $appearance->isSubmitted() || $password->isSubmitted()) ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * Deleting the account, for good: the email typed again and the password. The account page
     * asks in a dialog; this page is the same form without JavaScript, and where a refusal shows.
     * Once deleted, the session is signed out, on the login page.
     */
    #[Route('/account/delete', name: 'app_account_delete', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    public function delete(Request $request, MessageTranslator $messages): Response
    {
        $email = $this->getUser()?->getUserIdentifier() ?? '';
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('submit', $request->getPayload()->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }
            try {
                $this->deletion->deleteOwn($email, $request->getPayload()->getString('email'), $request->getPayload()->getString('password'));
            } catch (UserException $e) {
                $error = $messages->trans($e->text);
            }
            if (null === $error) {
                $response = $this->security->logout(false) ?? $this->redirectToRoute('app_login');
                $this->addFlash('success', $this->translator->trans('account.delete.done'));

                return $response;
            }
        }

        return $this->render('account/delete.html.twig', ['email' => $email, 'error' => $error], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/account/photo/remove', name: 'app_account_photo_remove', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function removePhoto(): Response
    {
        $this->users->removePhoto($this->getUser()?->getUserIdentifier() ?? '');
        $this->addFlash('success', $this->translator->trans('account.photo.removed'));

        return $this->redirectToRoute('app_account', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * A profile photo, for any signed-in user (the members' list shows the others'). Its version is
     * in the URL and changes with the photo: the browser keeps it for good.
     */
    #[Route('/account/photo/{user}/{version}/{size}', name: 'app_account_photo', requirements: ['user' => '[0-9a-f-]{36}', 'version' => '[0-9a-f]{16}', 'size' => 'large|small'], methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED')]
    public function photo(string $user, string $version, string $size): Response
    {
        $bytes = $this->photos->read($user, $version, PhotoSize::from($size)) ?? throw $this->createNotFoundException('No such photo.');
        $response = new Response($bytes, Response::HTTP_OK, ['Content-Type' => 'image/webp']);
        $response->setPrivate();
        $response->setMaxAge(31536000);
        $response->setImmutable();

        return $response;
    }

    /**
     * Signs out one of the account's other sessions: at its next request, with its "keep me signed
     * in" cookie. Another account's session, or this one, is not found.
     */
    #[Route('/account/sessions/{id}/revoke', name: 'app_account_session_revoke', requirements: ['id' => '[0-9a-f]{32}'], methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function revokeSession(string $id): Response
    {
        $user = $this->signedInSession();
        if (!$this->sessions->revokeOwn($user->getId(), $id, $user->getSessionId())) {
            throw $this->createNotFoundException('No such session of yours.');
        }
        $this->addFlash('success', $this->translator->trans('account.sessions.signed_out'));

        return $this->redirectToRoute('app_account', ['_fragment' => 'sessions'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/account/sessions/revoke-others', name: 'app_account_sessions_revoke_others', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function revokeOtherSessions(): Response
    {
        $user = $this->signedInSession();
        // Without an id of its own (no record yet), this session has nothing to keep: it goes on all the same.
        $this->sessions->revokeAll($user->getId(), $user->getSessionId() ?? '');
        $this->addFlash('success', $this->translator->trans('account.sessions.others_signed_out'));

        return $this->redirectToRoute('app_account', ['_fragment' => 'sessions'], Response::HTTP_SEE_OTHER);
    }

    /**
     * Saves the language picked in the top bar ("" goes back to the browser's), then returns
     * to the page it was picked on.
     */
    #[Route('/account/locale', name: 'app_account_locale', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function locale(Request $request, MessageTranslator $messages): Response
    {
        $locale = $request->getPayload()->getString('locale');
        try {
            $this->users->changeLocale($this->getUser()?->getUserIdentifier() ?? '', '' === $locale ? null : $locale);
        } catch (UserException $e) {
            $this->addFlash('error', $messages->trans($e->text));
        }

        return $this->redirect($this->backTo($request), Response::HTTP_SEE_OTHER);
    }

    /**
     * Saves the theme forced by the toggle of the top bar ("" goes back to the system's). Sent in
     * the background (theme-toggle Stimulus controller), which has switched the page already.
     */
    #[Route('/account/theme', name: 'app_account_theme', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED')]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function theme(Request $request, MessageTranslator $messages): Response
    {
        $theme = $request->getPayload()->getString('theme');
        try {
            $this->users->changeTheme($this->getUser()?->getUserIdentifier() ?? '', '' === $theme ? null : $theme);
        } catch (UserException $e) {
            return new Response($messages->trans($e->text), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return self::withThemeCookie(new Response(status: Response::HTTP_NO_CONTENT), '' === $theme ? null : $theme);
    }

    /**
     * A preference saved. The page saves them in the background as they change (autosave Stimulus
     * controller, an XMLHttpRequest-marked fetch), and shows "Saved" by itself: no flash, no page.
     * Without JavaScript the form is sent with its button, and the page comes back with a flash.
     */
    private function saved(Request $request, string $message): Response
    {
        if ($request->isXmlHttpRequest()) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }
        $this->addFlash('success', $this->translator->trans($message));

        return $this->redirectToRoute('app_account', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * The account's sessions in use, as the page lists them: this one first.
     *
     * @return list<array{id: string, current: bool, browser: ?string, system: ?string, ip: ?string, console: bool, where: ?string, started: \DateTimeImmutable, last_seen: \DateTimeImmutable}>
     */
    private function sessionRows(): array
    {
        $user = $this->signedInSession();
        $names = [];
        $rows = array_map(function (SessionRecord $session) use ($user, &$names): array {
            $where = null;
            if (null !== $session->workspaceId) {
                $names[$session->workspaceId] ??= $this->workspaces->byId($session->workspaceId)?->name;
                $where = $names[$session->workspaceId];
            }

            return [
                'id' => $session->id,
                'current' => $session->id === $user->getSessionId(),
                'browser' => DeviceLabel::browser($session->userAgent),
                'system' => DeviceLabel::system($session->userAgent),
                'ip' => $session->ip,
                'console' => null === $session->workspaceId,
                // The workspace's name; null on the console, or for a workspace deleted since.
                'where' => $where,
                'started' => $session->createdAt,
                'last_seen' => $session->lastSeenAt,
            ];
        }, $this->sessions->of($user->getId()));
        usort($rows, static fn (array $a, array $b): int => $b['current'] <=> $a['current']);

        return $rows;
    }

    private function signedInSession(): SignedInSession
    {
        $user = $this->getUser();

        return $user instanceof SignedInSession ? $user : throw $this->createAccessDeniedException();
    }

    /**
     * The browser keeps a copy of the theme for the pages before signing in (the sign-in page):
     * the profile's, set; the system's, removed.
     */
    private static function withThemeCookie(Response $response, ?string $theme): Response
    {
        null !== $theme && \in_array($theme, Profile::THEMES, true)
            ? $response->headers->setCookie(Cookie::create(self::THEME_COOKIE, $theme, new \DateTimeImmutable('+1 year'), httpOnly: false, sameSite: Cookie::SAMESITE_LAX))
            : $response->headers->clearCookie(self::THEME_COOKIE, httpOnly: false, sameSite: Cookie::SAMESITE_LAX);

        return $response;
    }

    /**
     * The session goes on with the account as changed. A new password changes the hash every
     * session holds (SecurityUser::isEqualTo()): the others end, this one is signed in again.
     * The name is part of the session's user too.
     */
    private function signedInAgain(string $email): Response
    {
        $this->security->login($this->userProvider->loadUserByIdentifier($email), 'form_login', 'main');

        return $this->redirectToRoute('app_account', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function text(FormInterface $form, string $child): string
    {
        $value = $form->get($child)->getData();

        return \is_string($value) ? $value : '';
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function nullable(FormInterface $form, string $child): ?string
    {
        $value = trim(self::text($form, $child));

        return '' === $value ? null : $value;
    }

    /**
     * The page the form was sent from, on this site only: the path of the Referer.
     */
    private function backTo(Request $request): string
    {
        $referer = (string) $request->headers->get('referer', '');
        $parts = parse_url($referer);
        if (false === $parts || ($parts['host'] ?? null) !== $request->getHost() || !str_starts_with($parts['path'] ?? '', '/')) {
            return $this->generateUrl('app_home');
        }

        return $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}
