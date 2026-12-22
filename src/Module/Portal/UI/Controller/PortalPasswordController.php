<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Controller;

use App\Module\Portal\Application\PortalAccess;
use App\Module\Portal\Application\PortalLinks;
use App\Module\Portal\Application\PortalMails;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Portal\Domain\Model\PortalIdentityStatus;
use App\Shared\Mail\MailNotSent;
use App\Shared\Message\MessageTranslator;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\Email as EmailConstraint;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A portal's "Forgot your password?" (/portal/<object>/password/forgot: the address is looked up
 * in that portal only), and the page every link mailed to a portal identity opens (global: the
 * token names its identity, and so its portal): an invitation's and a reset's ask for a password, a verification's confirms the
 * address. The answer to a forgotten password is the same whether an identity has the address or
 * not, and the requests are limited per address and per IP before anything is looked up, as for
 * the members (PasswordResetController).
 */
final class PortalPasswordController extends AbstractController
{
    public function __construct(
        private readonly PortalAccess $access,
        private readonly PortalLinks $links,
        private readonly PortalObjects $objects,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        // config/packages/rate_limiter.yaml: the members' limits, with keys of the portal's own.
        private readonly RateLimiterFactoryInterface $passwordResetRequestLimiter,
    ) {
    }

    #[Route('/portal/{object}/password/forgot', name: 'portal_password_forgot', requirements: ['object' => PortalSecurityController::OBJECT], methods: ['GET', 'POST'])]
    public function forgot(string $object, Request $request): Response
    {
        if (null === $this->objects->find($object)) {
            throw $this->createNotFoundException('There is no such portal.');
        }
        $form = $this->forms->createNamedBuilder('portal_password_forgot', FormType::class)
            ->add('email', EmailType::class, ['label' => 'login.email', 'constraints' => [new NotBlank(), new EmailConstraint()]])
            ->getForm()
            ->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->render('portal/password_forgot.html.twig', ['form' => $form, 'object' => $object], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        }
        $email = self::text($form, 'email');
        // Both tries taken, whatever the first says: a refused address still counts for the IP.
        $byAddress = $this->passwordResetRequestLimiter->create('portal-email:'.$object.'/'.mb_strtolower(trim($email)))->consume()->isAccepted();
        $byIp = $this->passwordResetRequestLimiter->create('portal-ip:'.$request->getClientIp())->consume()->isAccepted();
        if (!$byAddress || !$byIp) {
            $this->addFlash('error', $this->translator->trans('password_reset.too_many'));

            return $this->redirectToRoute('portal_password_forgot', ['object' => $object], Response::HTTP_SEE_OTHER);
        }
        $identity = $this->access->byEmail($object, $email);
        if (null !== $identity && PortalIdentityStatus::Active === $identity->status()) {
            try {
                $this->access->sendReset($identity);
            } catch (MailNotSent $e) {
                // Told to no one asking: the answer stays the same. The operator finds it here.
                $this->logger->error('The email of a portal password reset could not be sent: {message}', ['message' => $e->getMessage()]);
            }
        }
        $this->addFlash('success', $this->translator->trans('portal.password.sent'));

        return $this->redirectToRoute('portal_login', ['object' => $object], Response::HTTP_SEE_OTHER);
    }

    #[Route('/portal/link/{token}', name: PortalMails::LINK_ROUTE, requirements: ['token' => '[A-Za-z0-9_-]{43}'], methods: ['GET', 'POST'])]
    public function link(string $token, Request $request, MessageTranslator $messages): Response
    {
        $link = $this->links->open($token)
            ?? throw $this->createNotFoundException('This link is no longer valid.');
        $kind = $link['kind'];
        // A verification needs no form: the page asks to confirm (a POST, so that a mail
        // scanner opening the link verifies nothing).
        $form = $kind->setsPassword() ? $this->passwordForm() : $this->forms->createNamedBuilder('portal_verify', FormType::class)->getForm();
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                if ($kind->setsPassword()) {
                    $this->links->choosePassword($token, self::text($form, 'password'));
                } else {
                    $this->links->verify($token);
                }
                $this->addFlash('success', $this->translator->trans('portal.link.done_'.$kind->value));

                return $this->redirectToRoute('portal_login', ['object' => $link['identity']->object], Response::HTTP_SEE_OTHER);
            } catch (PortalRefused $e) {
                $form->addError(new FormError($messages->trans($e->text)));
            }
        }

        $response = $this->render('portal/link.html.twig', [
            'kind' => $kind->value,
            'email' => $link['identity']->email(),
            'object' => $link['identity']->object,
            'form' => $form,
            'sets_password' => $kind->setsPassword(),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        // The token is in this page's address: no link of it tells it to another site.
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /**
     * @return FormInterface<mixed>
     */
    private function passwordForm(): FormInterface
    {
        return $this->forms->createNamedBuilder('portal_password', FormType::class)
            ->add('password', RepeatedType::class, [
                'type' => PasswordType::class,
                'first_options' => ['label' => 'password_reset.new_password', 'help' => 'password_reset.password_help'],
                'second_options' => ['label' => 'password_reset.repeat'],
                'invalid_message' => 'password_reset.mismatch',
            ])
            ->getForm();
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
