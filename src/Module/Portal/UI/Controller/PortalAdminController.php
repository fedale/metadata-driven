<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Portal\Application\PortalAccess;
use App\Module\Portal\Application\PortalLinks;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Application\PortalSignups;
use App\Module\Portal\Application\PortalUserLimit;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Portal\Domain\Model\PortalObject;
use App\Module\Record\Contract\FieldAccessInterface;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Shared\Mail\MailNotSent;
use App\Shared\Message\MessageTranslator;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The back office's side of the portal, for whoever holds admin.portal:
 *
 * - the Portal access card of a portal object's record (a Turbo frame on the record's page,
 *   PortalRecordPanels), with its actions: give access (by an invitation mailed, or with a
 *   password the admin types or generates, to change at the first sign-in), resend the
 *   invitation, set a password, deactivate, activate, send a password reset, remove the access,
 *   choose its portal roles. Each posts inside the frame and is answered with the card again,
 *   its message in it;
 * - the portal settings of an object (/admin/objects/<object>/portal): whether its records sign
 *   in to their portal, its email field, the fields they sign in with, and the portal role each
 *   is given with its access; and its sign-up (PortalSignups): the form strangers fill, the
 *   role they are given, the email domains they must be of.
 *
 * A portal role is granted, as a default role or to an identity, only by whoever could grant it
 * to a member (AccessCheckerInterface::canGrant()): admin.portal alone gives no records.
 */
final class PortalAdminController extends AbstractController
{
    /** The id of the card on the record's page, and of its frame ("record-panel-portal"). */
    public const string PANEL_ID = 'portal';

    /** The flash of the card's messages: not the page's (base.html.twig shows those). */
    private const string FLASH = 'portal_panel';
    private const string CSRF = 'portal_access';
    private const array IDENTITY_ACTIONS = ['resend', 'deactivate', 'activate', 'reset', 'remove'];

    public function __construct(
        private readonly PortalAccess $portal,
        private readonly PortalObjects $objects,
        private readonly PortalLinks $links,
        private readonly AccessCheckerInterface $access,
        private readonly MetadataRegistryInterface $metadata,
        private readonly TranslatorInterface $translator,
        private readonly MessageTranslator $messages,
        private readonly LoggerInterface $logger,
        private readonly FormFactoryInterface $forms,
        private readonly RecordFinderInterface $records,
        private readonly FieldAccessInterface $fields,
        private readonly PortalSignups $signups,
        private readonly PortalUserLimit $limit,
    ) {
    }

    #[Route('/admin/objects/{object}/portal', name: 'portal_admin_object', methods: ['GET', 'POST'])]
    public function objectSettings(string $object, Request $request): Response
    {
        if (!$this->access->holds(Permissions::PORTAL)) {
            throw $this->createAccessDeniedException('The portal needs the admin.portal permission.');
        }
        if (!$this->metadata->hasObject($object)) {
            throw $this->createNotFoundException('There is no such object.');
        }
        $definition = $this->metadata->getObject($object);
        $portalObject = $this->objects->find($object);
        $emailFields = $this->objects->emailFields($object);
        $loginFields = $this->objects->loginFields($object);
        $defaultRoles = $this->grantableRoles(null === $portalObject?->defaultRole ? [] : [$portalObject->defaultRole]);

        $settings = $this->forms->createNamedBuilder('portal_object', FormType::class, [
            'email_field' => $portalObject?->emailField,
            // None ticked signs in with the email field (PortalObject::signInFields()).
            'login_fields' => $portalObject->loginFields ?? [],
            'default_role' => $portalObject?->defaultRole,
        ])
            ->add('email_field', ChoiceType::class, [
                'label' => 'portal.object.email_field',
                'help' => 'portal.object.email_field_help',
                'choices' => array_flip($emailFields),
                'placeholder' => [] === $emailFields ? 'portal.object.no_email_field' : false,
                'constraints' => [new NotBlank()],
            ])
            ->add('login_fields', ChoiceType::class, [
                'label' => 'portal.object.login_fields',
                'help' => 'portal.object.login_fields_help',
                'choices' => array_flip($loginFields),
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
            ->add('default_role', ChoiceType::class, [
                'label' => 'portal.object.default_role',
                'help' => 'portal.object.default_role_help',
                'choices' => array_combine($defaultRoles, $defaultRoles),
                'placeholder' => 'portal.object.no_default_role',
                'required' => false,
            ])
            ->getForm()
            ->handleRequest($request);
        if ($settings->isSubmitted() && $settings->isValid()) {
            $field = $settings->get('email_field')->getData();
            $chosen = $settings->get('login_fields')->getData();
            $role = $settings->get('default_role')->getData();
            try {
                $this->objects->enable($object, \is_string($field) ? $field : '', \is_array($chosen) ? array_values(array_filter($chosen, \is_string(...))) : []);
                // The choices are the roles the member may grant, and the current one: kept, not re-checked.
                $this->objects->setDefaultRole($object, \is_string($role) && '' !== $role ? $role : null);
                $this->addFlash('success', $this->translator->trans(null === $portalObject ? 'portal.object.enabled' : 'portal.object.saved'));

                return $this->redirectToRoute('portal_admin_object', ['object' => $object], Response::HTTP_SEE_OTHER);
            } catch (PortalRefused $refused) {
                $settings->addError(new FormError($this->messages->trans($refused->text)));
            }
        }

        $signup = null === $portalObject ? null : $this->signupForm($portalObject)->handleRequest($request);
        if (null !== $signup && $signup->isSubmitted() && $signup->isValid()) {
            $form = $signup->get('form')->getData();
            $role = $signup->get('role')->getData();
            $domains = $signup->get('domains')->getData();
            try {
                $this->signups->configure(
                    $object,
                    \is_string($form) && '' !== $form ? $form : null,
                    \is_string($role) && '' !== $role ? $role : null,
                    preg_split('/[\s,;]+/', \is_string($domains) ? $domains : '', -1, \PREG_SPLIT_NO_EMPTY) ?: [],
                );
                $this->addFlash('success', $this->translator->trans('portal.signup.saved'));

                return $this->redirectToRoute('portal_admin_object', ['object' => $object], Response::HTTP_SEE_OTHER);
            } catch (PortalRefused $refused) {
                $signup->addError(new FormError($this->messages->trans($refused->text)));
            }
        }

        $disable = $this->forms->createNamedBuilder('portal_object_disable', FormType::class)->getForm()->handleRequest($request);
        if (null !== $portalObject && $disable->isSubmitted() && $disable->isValid()) {
            try {
                $this->objects->disable($object);
                $this->addFlash('success', $this->translator->trans('portal.object.disabled'));
            } catch (PortalRefused $refused) {
                $this->addFlash('error', $this->messages->trans($refused->text));
            }

            return $this->redirectToRoute('portal_admin_object', ['object' => $object], Response::HTTP_SEE_OTHER);
        }

        return $this->render('portal/admin/object.html.twig', [
            'object' => $definition,
            'current' => 'portal',
            'portal_object' => $portalObject,
            'settings_form' => $settings,
            'signup_form' => $signup,
            // Open, but its form changed since and no longer fit: closed until fixed.
            'signup_broken' => null !== $portalObject && $portalObject->isSignupOpen() && null === $this->signups->form($portalObject),
            'disable_form' => $disable,
            'identities' => null === $portalObject ? 0 : \count($this->portal->all($object)),
            // Every portal object's, against the plan's portal_users (shown when there's a limit).
            'portal_users' => $this->limit->usage(),
        ], new Response(status: ($settings->isSubmitted() && !$settings->isValid()) || (null !== $signup && $signup->isSubmitted() && !$signup->isValid()) ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * The sign-up's settings: its form among the fit ones (none: closed), the portal role it
     * gives among those the member could grant (and the current one, kept), its email domains.
     *
     * @return FormInterface<mixed>
     */
    private function signupForm(PortalObject $portalObject): FormInterface
    {
        $forms = $this->signups->fitForms($portalObject);
        // The current one, unfit since, stays a choice: saving it says why it no longer fits.
        if (null !== $portalObject->signupForm && !\array_key_exists($portalObject->signupForm, $forms)) {
            $forms[$portalObject->signupForm] = $portalObject->signupForm;
        }
        $roles = $this->grantableRoles(null === $portalObject->signupRole ? [] : [$portalObject->signupRole]);

        return $this->forms->createNamedBuilder('portal_signup_settings', FormType::class, [
            'form' => $portalObject->signupForm,
            'role' => $portalObject->signupRole,
            'domains' => implode("\n", $portalObject->signupDomains),
        ])
            ->add('form', ChoiceType::class, [
                'label' => 'portal.signup.form',
                'help' => 'portal.signup.form_help',
                'choices' => array_flip($forms),
                'placeholder' => 'portal.signup.closed_choice',
                'required' => false,
            ])
            ->add('role', ChoiceType::class, [
                'label' => 'portal.signup.role',
                'help' => 'portal.signup.role_help',
                'choices' => array_combine($roles, $roles),
                'placeholder' => 'portal.object.no_default_role',
                'required' => false,
            ])
            ->add('domains', TextareaType::class, [
                'label' => 'portal.signup.domains',
                'help' => 'portal.signup.domains_help',
                'required' => false,
                'attr' => ['rows' => 3, 'placeholder' => 'acme.com'],
            ])
            ->getForm();
    }

    #[Route('/admin/portal/records/{object}/{id}', name: 'portal_admin_record', requirements: ['id' => KeyType::ROUTE_REQUIREMENT], methods: ['GET'])]
    public function record(string $object, string $id): Response
    {
        $this->denyUnlessPortalRecord($object, $id);
        $identity = $this->portal->ofRecord($object, $id);

        return $this->render('portal/admin/record_panel.html.twig', [
            'object' => $this->metadata->getObject($object),
            'record_id' => $id,
            'identity' => $identity,
            'status' => $identity?->status()->value ?? 'none',
            'pending_invitation' => null !== $identity && $this->links->hasPendingInvitation($identity),
            'roles' => null === $identity ? [] : $this->roleChoices($this->portal->rolesOf($identity)),
            'email_field' => $this->objects->find($object)?->emailField,
            'frame_id' => 'record-panel-'.self::PANEL_ID,
        ]);
    }

    #[Route('/admin/portal/records/{object}/{id}/give', name: 'portal_admin_give', requirements: ['id' => KeyType::ROUTE_REQUIREMENT], methods: ['POST'])]
    public function give(string $object, string $id, Request $request): Response
    {
        $this->denyUnlessPortalRecord($object, $id);
        $this->checkToken($request);
        // A password typed (or generated) by the admin, or an invitation mailed: the person
        // chooses theirs either way, at once through the link, or at their first sign-in.
        if ('password' === $request->request->getString('mode')) {
            $password = $request->request->getString('password');
            $this->attempt(fn () => $this->portal->give($object, $id, $password), 'portal.panel.given_password');
        } else {
            $this->attempt(fn () => $this->portal->give($object, $id), 'portal.panel.given');
        }

        return $this->backToCard($object, $id);
    }

    #[Route('/admin/portal/identities/{identity}/password', name: 'portal_admin_password', methods: ['POST'])]
    public function password(string $identity, Request $request): Response
    {
        $found = $this->portal->find($identity) ?? throw $this->createNotFoundException('There is no such portal access.');
        $this->denyUnlessPortalRecord($found->object, $found->recordId);
        $this->checkToken($request);
        $password = $request->request->getString('password');
        $this->attempt(fn () => $this->portal->setPassword($found, $password), 'portal.panel.password_set');

        return $this->backToCard($found->object, $found->recordId);
    }

    /**
     * The identity's portal roles, as ticked: a role the member may not grant keeps its state
     * whatever was posted, held or not, as the members page does.
     */
    #[Route('/admin/portal/identities/{identity}/roles', name: 'portal_admin_roles', methods: ['POST'])]
    public function roles(string $identity, Request $request): Response
    {
        $found = $this->portal->find($identity) ?? throw $this->createNotFoundException('There is no such portal access.');
        $this->denyUnlessPortalRecord($found->object, $found->recordId);
        $this->checkToken($request);
        $held = $this->portal->rolesOf($found);
        $ticked = array_values(array_filter($request->request->all('roles'), \is_string(...)));
        $grantable = $this->grantableRoles([]);
        $roles = array_values(array_unique([
            ...array_intersect($ticked, $grantable),
            ...array_diff($held, $grantable),
        ]));
        $this->attempt(fn () => $this->portal->setRoles($found, $roles), 'portal.panel.roles_saved');

        return $this->backToCard($found->object, $found->recordId);
    }

    #[Route('/admin/portal/identities/{identity}/{action}', name: 'portal_admin_identity', requirements: ['action' => 'resend|deactivate|activate|reset|remove'], methods: ['POST'])]
    public function identity(string $identity, string $action, Request $request): Response
    {
        $found = $this->portal->find($identity) ?? throw $this->createNotFoundException('There is no such portal access.');
        $this->denyUnlessPortalRecord($found->object, $found->recordId);
        $this->checkToken($request);
        \assert(\in_array($action, self::IDENTITY_ACTIONS, true));
        $this->attempt(fn () => match ($action) {
            'resend' => $this->portal->resendInvitation($found),
            'deactivate' => $this->portal->deactivate($found),
            'activate' => $this->portal->activate($found),
            'reset' => $this->portal->sendReset($found),
            'remove' => $this->portal->remove($found),
        }, 'portal.panel.done_'.$action);

        return $this->backToCard($found->object, $found->recordId);
    }

    /**
     * The card's address, as the frame loads it: a POST inside the frame is answered with it.
     */
    private function backToCard(string $object, string $id): Response
    {
        return $this->redirectToRoute('portal_admin_record', ['object' => $object, 'id' => $id], Response::HTTP_SEE_OTHER);
    }

    /**
     * Runs a change, its outcome told in the card: done, refused (why), or done with its mail
     * not sent (sending it again from the card retries).
     */
    private function attempt(callable $change, string $done): void
    {
        try {
            $change();
            $this->addFlash(self::FLASH, ['success', $this->translator->trans($done)]);
        } catch (PortalRefused $refused) {
            $this->addFlash(self::FLASH, ['error', $this->messages->trans($refused->text)]);
        } catch (MailNotSent $e) {
            $this->logger->error('A portal email could not be sent: {message}', ['message' => $e->getMessage()]);
            $this->addFlash(self::FLASH, ['error', $this->translator->trans('portal.panel.mail_failed')]);
        }
    }

    /**
     * admin.portal, the object a portal object, and the record readable by the member, its email
     * field too: the card shows the record's address and its access, which the member must be
     * allowed to see. The record's object readable is not enough: a read policy may leave this
     * very row out (RecordFinderInterface::find() applies it), or hide the email field. Either
     * way the card is not found, as the record's page is, never forbidden: the row's existence
     * isn't told.
     */
    private function denyUnlessPortalRecord(string $object, string $id): void
    {
        if (!$this->access->holds(Permissions::PORTAL)) {
            throw $this->createAccessDeniedException('The portal needs the admin.portal permission.');
        }
        $emailField = $this->objects->find($object)?->emailField;
        if (null === $emailField || !$this->metadata->hasObject($object) || !$this->access->canRecords($object, RecordAction::Read)) {
            throw $this->createNotFoundException('This object is no portal object.');
        }
        $definition = $this->metadata->getObject($object);
        if (null === $this->records->find($object, $id) || !$definition->hasField($emailField) || !$this->fields->canRead($definition, $definition->field($emailField))) {
            throw $this->createNotFoundException('There is no such record.');
        }
    }

    /**
     * The portal roles the member may grant, by name, and those given ($kept) whatever they are,
     * so that a form shows them.
     *
     * @param list<string> $kept
     *
     * @return list<string>
     */
    private function grantableRoles(array $kept): array
    {
        $roles = [];
        foreach (array_keys($this->objects->portalRoles()) as $role) {
            if (\in_array($role, $kept, true) || $this->access->canGrant($role)) {
                $roles[] = $role;
            }
        }

        return $roles;
    }

    /**
     * The card's portal roles: each with its description, whether the identity holds it, and
     * whether the member may change that.
     *
     * @param list<string> $held
     *
     * @return list<array{name: string, description: string|null, held: bool, grantable: bool}>
     */
    private function roleChoices(array $held): array
    {
        $choices = [];
        foreach ($this->objects->portalRoles() as $role => $description) {
            $choices[] = ['name' => $role, 'description' => $description, 'held' => \in_array($role, $held, true), 'grantable' => $this->access->canGrant($role)];
        }

        return $choices;
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::CSRF, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }
}
