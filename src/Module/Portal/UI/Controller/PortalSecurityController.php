<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Controller;

use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Portal\Application\PortalAccess;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Application\PortalSignups;
use App\Module\Portal\Application\Security\PortalUser;
use App\Module\Portal\Contract\PortalIdentitiesInterface;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Portal\Domain\Model\PortalObject;
use App\Module\Portal\UI\Security\PortalLoginAuthenticator;
use App\Shared\Message\MessageTranslator;
use App\Shared\Workspace\CurrentWorkspace;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Each portal object's portal (docs/portal.md): its sign-in (PortalLoginAuthenticator), its
 * sign-out, the page a portal user lands on, and the change of a password an admin gave; plus
 * /portal/login, which leads to the portals there are. The frontends that use the portal come
 * with the next phases (docs/internal/portal-plan.md): for now the landing page says who is
 * signed in.
 */
final class PortalSecurityController extends AbstractController
{
    /**
     * A portal object's name in a portal's address: an object's name, but those of the portal's
     * own pages (PortalObjects::RESERVED_NAMES).
     */
    public const string OBJECT = PortalIdentitiesInterface::OBJECT_REQUIREMENT;

    public function __construct(
        private readonly PortalObjects $objects,
        private readonly MetadataRegistryInterface $metadata,
        private readonly TranslatorInterface $translator,
        private readonly PortalSignups $signups,
    ) {
    }

    /**
     * The portals there are: the only one's sign-in, or their list (their names only).
     */
    #[Route('/portal', name: 'portal_index', methods: ['GET'])]
    #[Route('/portal/login', name: 'portal_index_login', methods: ['GET'])]
    public function index(): Response
    {
        $portals = [];
        foreach ($this->objects->all() as $name => $portalObject) {
            if ($this->metadata->hasObject($name)) {
                $portals[$name] = $this->metadata->getObject($name)->labelPlural;
            }
        }
        if ([] === $portals) {
            throw $this->createNotFoundException('This workspace has no portal.');
        }
        if (1 === \count($portals)) {
            return $this->redirectToRoute(PortalLoginAuthenticator::LOGIN_ROUTE, ['object' => array_key_first($portals)]);
        }

        return $this->render('portal/index.html.twig', ['portals' => $portals]);
    }

    #[Route('/portal/{object}/login', name: PortalLoginAuthenticator::LOGIN_ROUTE, requirements: ['object' => self::OBJECT], methods: ['GET', 'POST'])]
    public function login(string $object, AuthenticationUtils $authentication): Response
    {
        $portalObject = $this->portalObject($object);
        $user = $this->getUser();
        if ($user instanceof PortalUser && $user->getObject() === $object) {
            return $this->redirectToRoute('portal_home', ['object' => $object]);
        }

        return $this->render('portal/login.html.twig', [
            'object' => $object,
            'portal_name' => $this->metadata->getObject($object)->labelPlural,
            'login_label' => $this->loginLabel($portalObject),
            'last_login' => $authentication->getLastUsername(),
            'error' => $authentication->getLastAuthenticationError(),
            // Signed in to another portal: signing in here signs out of it (one session).
            'other_portal' => $user instanceof PortalUser && $this->metadata->hasObject($user->getObject()) ? $this->metadata->getObject($user->getObject())->labelPlural : null,
            'signup_open' => null !== $this->signups->form($portalObject),
        ]);
    }

    #[Route('/portal/{object}', name: 'portal_home', requirements: ['object' => self::OBJECT], methods: ['GET'])]
    public function home(string $object): Response
    {
        $this->portalObject($object);

        return $this->render('portal/home.html.twig', [
            'object' => $object,
            'portal_name' => $this->metadata->getObject($object)->labelPlural,
            'email' => $this->portalUser($object)->getEmail(),
        ]);
    }

    #[Route('/portal/{object}/logout', name: 'portal_logout', requirements: ['object' => self::OBJECT], methods: ['GET'])]
    public function logout(): never
    {
        throw new \LogicException('Intercepted by the portal firewall\'s logout.');
    }

    /**
     * The change of a password: the one an admin gave, before anything else (every page sends
     * here, PortalRequestGuard). The session is signed in again afterwards, as the members' is:
     * the new hash ends every session (PortalUser::isEqualTo()), this one included.
     */
    #[Route('/portal/{object}/password/change', name: 'portal_password_change', requirements: ['object' => self::OBJECT], methods: ['GET', 'POST'])]
    public function changePassword(string $object, Request $request, PortalAccess $access, FormFactoryInterface $forms, MessageTranslator $messages, Security $security, CurrentWorkspace $workspace): Response
    {
        $this->portalObject($object);
        $user = $this->portalUser($object);
        $identity = $access->find($user->getId()) ?? throw $this->createAccessDeniedException('The identity is gone.');
        $form = $forms->createNamedBuilder('portal_password_change', FormType::class)
            ->add('current', PasswordType::class, ['label' => $identity->isPasswordChangeRequired() ? 'account.given_password' : 'account.current_password'])
            ->add('new', RepeatedType::class, [
                'type' => PasswordType::class,
                'invalid_message' => $this->translator->trans('account.passwords_differ'),
                'first_options' => ['label' => 'account.new_password', 'help' => 'password_reset.password_help'],
                'second_options' => ['label' => 'account.repeat_password'],
            ])
            ->getForm()
            ->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $current = $form->get('current')->getData();
            $new = $form->get('new')->getData();
            try {
                $access->changePassword($identity, \is_string($current) ? $current : '', \is_string($new) ? $new : '');
                $security->login(PortalUser::of($identity, $workspace->id()), PortalLoginAuthenticator::class, 'portal');
                $this->addFlash('success', $this->translator->trans('account.password_chosen'));

                return $this->redirectToRoute('portal_home', ['object' => $object], Response::HTTP_SEE_OTHER);
            } catch (PortalRefused $e) {
                $form->addError(new FormError($messages->trans($e->text)));
            }
        }

        return $this->render('portal/password_change.html.twig', [
            'object' => $object,
            'form' => $form,
            'required' => $identity->isPasswordChangeRequired(),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function portalObject(string $object): PortalObject
    {
        $portalObject = $this->objects->find($object);
        if (null === $portalObject || !$this->metadata->hasObject($object)) {
            throw $this->createNotFoundException('There is no such portal.');
        }

        return $portalObject;
    }

    /** The portal user of this portal (PortalRequestGuard sent anyone else to its sign-in). */
    private function portalUser(string $object): PortalUser
    {
        $user = $this->getUser();
        if (!$user instanceof PortalUser || $user->getObject() !== $object) {
            throw $this->createAccessDeniedException('The portal is for its own users.');
        }

        return $user;
    }

    /**
     * What the sign-in box asks for: the labels of the sign-in fields, "Username, phone or
     * email".
     */
    private function loginLabel(PortalObject $portalObject): string
    {
        $definition = $this->metadata->getObject($portalObject->object);
        $labels = [];
        foreach ($portalObject->signInFields() as $field) {
            if ($definition->hasField($field)) {
                $labels[] = $definition->field($field)->label;
            }
        }
        if ([] === $labels) {
            return $this->translator->trans('login.email');
        }
        $last = array_pop($labels);

        return [] === $labels ? $last : $this->translator->trans('portal.login.fields', ['%fields%' => implode(', ', $labels), '%last%' => $last]);
    }
}
