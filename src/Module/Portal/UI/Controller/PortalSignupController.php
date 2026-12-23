<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Controller;

use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Portal\Application\PortalMails;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Application\PortalSignups;
use App\Module\Portal\Application\Security\PortalUser;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\UI\Security\PortalLoginAuthenticator;
use App\Module\Record\Contract\Exception\FormValidationFailed;
use App\Module\Record\Contract\FormSheetsInterface;
use App\Shared\Mail\MailNotSent;
use App\Shared\Message\MessageTranslator;
use App\Shared\Workspace\CurrentWorkspace;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A portal's sign-up (docs/portal.md#signing-up), while the portal object has one: the page
 * with its sign-up form, and the page the link mailed to the address opens, where the password
 * is chosen, which makes the account and signs it in.
 *
 * The answer to a sign-up is the same whether the address is taken or not (PortalSignups), and
 * the sign-ups are limited per address and per IP before anything is looked up. Confirmed in the
 * browser that started it, the sign-up goes on where the portal's sign-in was asked: an
 * application's authorization, for one.
 */
final class PortalSignupController extends AbstractController
{
    /** The firewall whose target path a confirmed sign-up goes on to (security.yaml). */
    private const string FIREWALL = 'portal';

    public function __construct(
        private readonly PortalObjects $objects,
        private readonly PortalSignups $signups,
        private readonly FormSheetsInterface $sheets,
        private readonly FormFactoryInterface $forms,
        // The labels in the visitor's language.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly TranslatorInterface $translator,
        private readonly MessageTranslator $messages,
        private readonly LoggerInterface $logger,
        // config/packages/rate_limiter.yaml.
        private readonly RateLimiterFactoryInterface $portalSignupIpLimiter,
        private readonly RateLimiterFactoryInterface $portalSignupEmailLimiter,
    ) {
    }

    #[Route('/portal/{object}/register', name: 'portal_signup', requirements: ['object' => PortalSecurityController::OBJECT], methods: ['GET', 'POST'])]
    public function register(string $object, Request $request): Response
    {
        $portalObject = $this->objects->find($object);
        $form = null === $portalObject || !$this->metadata->hasObject($object) ? null : $this->signups->form($portalObject);
        if (null === $portalObject || null === $form) {
            throw $this->createNotFoundException('This portal takes no sign-up.');
        }
        $user = $this->getUser();
        if ($user instanceof PortalUser && $user->getObject() === $object) {
            return $this->redirectToRoute('portal_home', ['object' => $object]);
        }
        // No field of its own: the CSRF token of the sheet's controls, posted in the same HTML form.
        // The password is chosen on the confirmation's page, by whoever holds the mailbox.
        $guard = $this->forms->createNamedBuilder('portal_signup', FormType::class)->getForm()->handleRequest($request);
        $data = $guard->isSubmitted() ? $request->request->all(FormSheetsInterface::NAME) : null;
        $failure = null;

        if (null !== $data && $guard->isValid()) {
            $values = \is_array($data['values'] ?? null) ? $data['values'] : [];
            $email = null === $portalObject->emailField ? null : ($values[$portalObject->emailField] ?? null);
            // Both tries taken, whatever the first says: a refused address still counts for the IP.
            $byAddress = $this->portalSignupEmailLimiter->create('portal-signup:'.$object.'/'.PortalIdentity::normalize(\is_string($email) ? $email : ''))->consume()->isAccepted();
            $byIp = $this->portalSignupIpLimiter->create('portal-signup-ip:'.$request->getClientIp())->consume()->isAccepted();
            if (!$byAddress || !$byIp) {
                $this->addFlash('error', $this->translator->trans('portal.signup.too_many'));

                return $this->redirectToRoute('portal_signup', ['object' => $object], Response::HTTP_SEE_OTHER);
            }
            try {
                $this->signups->register($object, $data);
                $this->addFlash('success', $this->translator->trans('portal.signup.sent'));

                return $this->redirectToRoute('portal_login', ['object' => $object], Response::HTTP_SEE_OTHER);
            } catch (FormValidationFailed $e) {
                $failure = $e;
            } catch (PortalRefused $refused) {
                $guard->addError(new FormError($this->messages->trans($refused->text)));
            } catch (MailNotSent $e) {
                // Told to no one asking: the answer stays the same (signing up again sends a new
                // link). The operator finds it here.
                $this->logger->error('The email of a portal sign-up could not be sent: {message}', ['message' => $e->getMessage()]);
                $this->addFlash('success', $this->translator->trans('portal.signup.sent'));

                return $this->redirectToRoute('portal_login', ['object' => $object], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('portal/signup.html.twig', [
            'object' => $object,
            'portal_name' => $this->metadata->getObject($object)->labelPlural,
            'description' => $form->root->description,
            'sheet' => $this->sheets->render($form->name, $data, $failure),
            'guard_form' => $guard,
        ], new Response(status: null !== $data ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * The page of a sign-up's link: the password is chosen here, by whoever holds the mailbox (not
     * whoever typed the address on the sign-up), and confirming (a POST: a mail scanner opening
     * the link makes nothing) makes the account and signs it in.
     */
    #[Route('/portal/{object}/register/{token}', name: PortalMails::SIGNUP_ROUTE, requirements: ['object' => PortalSecurityController::OBJECT, 'token' => '[A-Za-z0-9_-]{43}'], methods: ['GET', 'POST'])]
    public function confirm(string $object, string $token, Request $request, Security $security, CurrentWorkspace $workspace): Response
    {
        $signup = $this->signups->pending($token);
        if (null === $signup || $signup->object !== $object) {
            throw $this->createNotFoundException('This link is no longer valid.');
        }
        $form = $this->forms->createNamedBuilder('portal_signup_confirm', FormType::class)
            ->add('password', RepeatedType::class, [
                'type' => PasswordType::class,
                'first_options' => ['label' => 'login.password', 'help' => 'password_reset.password_help', 'attr' => ['autocomplete' => 'new-password']],
                'second_options' => ['label' => 'password_reset.repeat', 'attr' => ['autocomplete' => 'new-password']],
                'invalid_message' => 'password_reset.mismatch',
            ])
            ->getForm()
            ->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $password = $form->get('password')->getData();
            try {
                $identity = $this->signups->confirm($token, \is_string($password) ? $password : '');
                $this->addFlash('success', $this->translator->trans('portal.signup.confirmed'));

                // The sign-in's own answer: where the portal's sign-in was asked, if it was this
                // portal's (an application's authorization waiting), else the portal's home.
                return $security->login(PortalUser::of($identity, $workspace->id()), PortalLoginAuthenticator::class, self::FIREWALL)
                    ?? $this->redirectToRoute('portal_home', ['object' => $object], Response::HTTP_SEE_OTHER);
            } catch (PortalRefused $e) {
                $form->addError(new FormError($this->messages->trans($e->text)));
            }
        }

        $response = $this->render('portal/signup_confirm.html.twig', [
            'object' => $object,
            'portal_name' => $this->metadata->getObject($object)->labelPlural,
            'email' => $signup->email,
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        // The token is in this page's address: no link of it tells it to another site.
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
