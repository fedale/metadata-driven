<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Admin\UI\InvitationMail;
use App\Module\User\Contract\Dto\Member;
use App\Module\User\Contract\Dto\NewAccount;
use App\Module\User\Contract\Exception\UserException;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Contract\WelcomeMailInterface;
use App\Shared\Mail\MailNotSent;
use App\Shared\Message\MessageTranslator;
use App\Shared\Workspace\CurrentWorkspace;
use App\Shared\Workspace\Workspaces;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The members of the current workspace: who may sign in to it, with which of its roles
 * (docs/internal/tenant-admin-ui-plan.md, parts A and A2). New members come by invitation, or
 * with an account created for them (docs/internal/user-creation-plan.md, phase 3). A page each,
 * under Members in the admin's sidebar: Members, Invitations, Invite, Create account.
 *
 * A member is named in the forms by a short hash of their email, not the email: no address in
 * a URL, and an id of its own for each row's forms.
 *
 * No way to more power: an admin gives and takes only the roles they could hold themselves
 * (AccessCheckerInterface::canGrant(): they hold the role, or every permission it gives; the
 * super admin holds them all), and leaves alone a member holding a role they don't: their roles and
 * membership don't change, and once removed (their roles stay) they aren't added back. Else the
 * right to manage members would be the right to make anyone, an account of one's own included,
 * super admin, or to take from those above.
 */
#[Route('/admin/members', name: 'admin_member_')]
final class AdminMemberController extends AbstractController
{
    public function __construct(
        private readonly UserManagerInterface $users,
        private readonly WorkspaceRolesInterface $roles,
        private readonly AccessCheckerInterface $access,
        private readonly CurrentWorkspace $workspace,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly InvitationMail $invitationMail,
        private readonly Workspaces $workspaces,
        private readonly WelcomeMailInterface $welcomeMail,
    ) {
    }

    /**
     * The members, their roles: the first page of the members.
     */
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessAllowed();

        return $this->membersPage();
    }

    /**
     * Inviting someone (the form, posted to add), then the invitations not accepted yet, and the
     * link of the one just sent.
     */
    #[Route('/invitations', name: 'invitations', methods: ['GET'])]
    public function invitations(): Response
    {
        $this->denyUnlessAllowed();

        return $this->invitePage($this->addForm());
    }

    /** The invitation form's former page: the invitations' now. */
    #[Route('/invite', name: 'invite', methods: ['GET'])]
    public function invite(): Response
    {
        return $this->redirectToRoute('admin_member_invitations', [], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/add', name: 'add', methods: ['POST'])]
    public function add(Request $request, MessageTranslator $messages): Response
    {
        $this->denyUnlessAllowed();
        $form = $this->addForm()->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->invitePage($form, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $email = self::text($form, 'email');
        // The same answer whether the email has an account or not: an invitation, accepted by
        // whoever the email belongs to (tenant-admin-ui-plan.md, part A2). If it names an account
        // holding assignments here you don't hold (a former member above you), the invitation
        // takes them away on acceptance: nothing told, no escalation.
        // The assignments are keyed by the email, account or not: one given a role ahead of its
        // account (the console invites a workspace's admin so) is weighed all the same.
        $existing = $this->users->canonicalEmail($email);
        $keepAssignments = $this->outranks($existing ?? mb_strtolower(trim($email)));
        if (!$this->invitationMail->allow($this->yourEmail())) {
            $this->addFlash('error', $this->translator->trans('admin.members.invitation_limit'));

            return $this->redirectToRoute('admin_member_invitations', [], Response::HTTP_SEE_OTHER);
        }
        $workspace = $this->workspaces->byId($this->workspace->id()) ?? throw new \LogicException('The current workspace is gone.');
        try {
            $token = $this->users->invite($email, $workspace->id, $this->yourEmail(), $keepAssignments);
        } catch (UserException $e) {
            $this->addFlash('error', $messages->trans($e->text));

            return $this->redirectToRoute('admin_member_invitations', [], Response::HTTP_SEE_OTHER);
        }
        // The link is shown once whatever the email does: for an address that receives no mail.
        $this->addFlash('invitation', $this->invitationMail->link($workspace, $token));
        try {
            $this->invitationMail->send($workspace, $email, $token, $this->yourEmail(), $request->getLocale());
            $this->addFlash('success', $this->translator->trans('admin.members.invited', ['%email%' => $email]));
        } catch (MailNotSent) {
            $this->addFlash('error', $this->translator->trans('admin.members.invitation_not_sent', ['%email%' => $email]));
        }

        // Among the invitations, with its link.
        return $this->redirectToRoute('admin_member_invitations', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * An account made for someone, a member of this workspace only, with roles you may give: a
     * welcome link, or a password you give, changed at its first sign-in. An address that has an
     * account already (anywhere in the installation) gets an invitation instead, with the same
     * roles, and the page says so: its account appearing among the members or not would tell it
     * anyway. Nothing of that account changes; its password is never yours to set.
     */
    #[Route('/create', name: 'create', methods: ['GET', 'POST'])]
    public function create(Request $request, MessageTranslator $messages): Response
    {
        $this->denyUnlessAllowed();
        $form = $this->newAccountForm($this->grantable())->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->createPage($form, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
        }
        $password = 'password' === self::text($form, 'mode') ? self::password($form) : null;
        if ('' === $password) {
            $form->get('password')->addError(new FormError($this->translator->trans('console.accounts.password_required')));

            return $this->createPage($form, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        /** @var list<string> $roles */
        $roles = array_values(array_filter((array) $form->get('roles')->getData(), \is_string(...)));
        // Counted with the invitations: either way an email leaves for the address.
        if (!$this->invitationMail->allow($this->yourEmail())) {
            $this->addFlash('error', $this->translator->trans('admin.members.invitation_limit'));

            return $this->redirectToRoute('admin_member_create', [], Response::HTTP_SEE_OTHER);
        }
        $workspace = $this->workspaces->byId($this->workspace->id()) ?? throw new \LogicException('The current workspace is gone.');
        $email = mb_strtolower(trim(self::text($form, 'email')));
        $existing = $this->users->canonicalEmail($email);

        if (null !== $existing) {
            try {
                $token = $this->users->invite($existing, $workspace->id, $this->yourEmail(), $this->outranks($existing), roles: $roles);
            } catch (UserException $e) {
                $this->addFlash('error', $messages->trans($e->text));

                return $this->redirectToRoute('admin_member_create', [], Response::HTTP_SEE_OTHER);
            }
            $this->addFlash('success', $this->translator->trans('admin.members.create_existing', ['%email%' => $existing]));
            $this->addFlash('invitation', $this->invitationMail->link($workspace, $token));
            try {
                $this->invitationMail->send($workspace, $existing, $token, $this->yourEmail(), $request->getLocale());
            } catch (MailNotSent) {
                $this->addFlash('error', $this->translator->trans('admin.members.invitation_not_sent', ['%email%' => $existing]));
            }

            return $this->redirectToRoute('admin_member_invitations', [], Response::HTTP_SEE_OTHER);
        }

        // Assignments keyed by the address before it had an account (a console's invitation
        // revoked, say) that you don't hold all of: none of them comes with it, as an invitation
        // of yours would take them away on acceptance.
        $outranks = $this->outranks($email);
        try {
            $account = $this->users->createAccount(new NewAccount($email, self::nullable($form, 'first_name'), self::nullable($form, 'last_name'), $password, [$workspace->id]));
        } catch (UserException $e) {
            $form->get('user.password_too_short' === $e->text->key ? 'password' : 'email')->addError(new FormError($messages->trans($e->text)));

            return $this->createPage($form, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!$outranks) {
            $this->roles->revokeAll($account->email);
        }
        if ([] !== $roles) {
            $this->roles->setRoles($account->email, $outranks ? array_values(array_unique([...$this->roles->rolesOf($account->email), ...$roles])) : $roles);
        }
        $this->addFlash('success', $this->translator->trans('admin.members.created', ['%email%' => $account->email]));
        if (null !== $account->welcomeLink) {
            $this->addFlash('welcome_link', $this->welcomeMail->link($account->welcomeLink, $workspace));
            try {
                $this->welcomeMail->send($account->welcomeLink, $workspace, $request->getLocale());
            } catch (MailNotSent) {
                $this->addFlash('error', $this->translator->trans('console.accounts.link_not_sent', ['%email%' => $account->email]));
            }
        }

        return $this->redirectToRoute('admin_member_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/invitations/{id}/revoke', name: 'invitation_revoke', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['POST'])]
    public function revokeInvitation(string $id, Request $request): Response
    {
        $this->denyUnlessAllowed();
        $invited = null;
        foreach ($this->users->invitations($this->workspace->id()) as $pending) {
            if ($pending->id === $id) {
                $invited = $pending->email;
            }
        }
        $form = $this->revokeForm($id)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->users->revokeInvitation($this->workspace->id(), $id)) {
            // The super admin role the console gives to an invited admin ahead of their account
            // goes with the invitation, as it does when the console revokes it: left on the
            // email, the next invitation by an admin holding it would hand it over unseen.
            // Only an admin who could give the role takes it: one who couldn't would be taking
            // from those above (a former member's role, say, through an invitation of their own
            // revoked at once); what they invite with loses it on acceptance anyway. A member's
            // roles are not touched.
            if (null !== $invited
                && $this->access->canGrant(Permissions::SUPER_ADMIN_ROLE)
                && !\in_array($invited, $this->users->membersOf($this->workspace->id()), true)) {
                $roles = $this->roles->rolesOf($invited);
                if (\in_array(Permissions::SUPER_ADMIN_ROLE, $roles, true)) {
                    $this->roles->setRoles($invited, array_values(array_diff($roles, [Permissions::SUPER_ADMIN_ROLE])));
                }
            }
            $this->addFlash('success', $this->translator->trans('admin.members.invitation_revoked'));
        }

        return $this->redirectToRoute('admin_member_invitations', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{key}/roles', name: 'roles', requirements: ['key' => '[0-9a-f]{12}'], methods: ['POST'])]
    public function roles(string $key, Request $request): Response
    {
        $this->denyUnlessAllowed();
        $member = $this->memberOr404($key);
        $this->denyIfYourself($member);
        if (!$this->outranks($member->email)) {
            throw $this->createAccessDeniedException('This member holds a role you don\'t: another admin changes their roles.');
        }
        // Every role a choice here, so that a forged one is refused below rather than dropped.
        $form = $this->rolesForm($member, array_keys($this->roles->roles()))->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $grantable = $this->grantable();
            /** @var list<string> $submitted */
            $submitted = array_values(array_filter((array) $form->get('roles')->getData(), \is_string(...)));
            if ([] !== array_diff($submitted, $grantable)) {
                throw $this->createAccessDeniedException('You may give only the roles you hold.');
            }
            // You outrank them: every role they hold is one you may take.
            $this->roles->setRoles($member->email, $submitted);
            $this->addFlash('success', $this->translator->trans('admin.members.roles_saved', ['%name%' => $member->displayName]));
        }

        return $this->redirectToRoute('admin_member_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{key}/remove', name: 'remove', requirements: ['key' => '[0-9a-f]{12}'], methods: ['POST'])]
    public function remove(string $key, Request $request): Response
    {
        $this->denyUnlessAllowed();
        $member = $this->memberOr404($key);
        $this->denyIfYourself($member);
        if (!$this->outranks($member->email)) {
            throw $this->createAccessDeniedException('This member holds a role you don\'t: another admin removes them.');
        }
        $form = $this->removeForm($member)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->users->removeFromWorkspace($member->email, $this->workspace->id());
            $this->addFlash('success', $this->translator->trans('admin.members.removed', ['%name%' => $member->displayName]));
        }

        return $this->redirectToRoute('admin_member_index', [], Response::HTTP_SEE_OTHER);
    }

    private function membersPage(): Response
    {
        $you = $this->yourEmail();
        $grantable = $this->grantable();
        $rows = [];
        foreach ($this->users->members($this->workspace->id()) as $member) {
            $yourself = $member->email === $you;
            $roles = $this->roles->rolesOf($member->email);
            $rows[] = [
                'member' => $member,
                'roles' => $roles,
                'yourself' => $yourself,
                // Your own row is another admin's to change (no lockout), and so is the row of
                // a member holding a role you don't (no escalation, nor taking from above).
                'roles_form' => $yourself || [] === $grantable || !$this->outranks($member->email) ? null : $this->rolesForm($member, $grantable)->createView(),
                'remove_form' => $yourself || !$this->outranks($member->email) ? null : $this->removeForm($member)->createView(),
            ];
        }

        return $this->render('admin/members.html.twig', ['rows' => $rows]);
    }

    /**
     * @param FormInterface<mixed> $add
     */
    private function invitePage(FormInterface $add, int $status = Response::HTTP_OK): Response
    {
        $invitations = [];
        foreach ($this->users->invitations($this->workspace->id()) as $invitation) {
            $invitations[] = ['invitation' => $invitation, 'revoke_form' => $this->revokeForm($invitation->id)->createView()];
        }

        return $this->render('admin/member_invitations.html.twig', ['add_form' => $add->createView(), 'invitations' => $invitations], new Response(status: $status));
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function createPage(FormInterface $form, int $status = Response::HTTP_OK): Response
    {
        return $this->render('admin/member_create.html.twig', ['form' => $form->createView()], new Response(status: $status));
    }

    /**
     * Only the roles you may give are choices: a forged one makes the form invalid.
     *
     * @param list<string> $roles
     *
     * @return FormInterface<mixed>
     */
    private function newAccountForm(array $roles): FormInterface
    {
        return $this->forms->createNamedBuilder('create_member', FormType::class, ['mode' => 'link'], [
            'action' => $this->generateUrl('admin_member_create'),
        ])
            ->add('email', EmailType::class, ['label' => 'admin.members.email', 'help' => 'admin.members.create_email_help'])
            ->add('first_name', TextType::class, ['label' => 'console.accounts.first_name', 'required' => false])
            ->add('last_name', TextType::class, ['label' => 'console.accounts.last_name', 'required' => false])
            ->add('mode', ChoiceType::class, [
                'label' => 'console.accounts.mode',
                'expanded' => true,
                'choices' => ['console.accounts.mode_link' => 'link', 'console.accounts.mode_password' => 'password'],
            ])
            ->add('password', PasswordType::class, [
                'label' => 'console.accounts.password',
                'help' => 'admin.members.create_password_help',
                'required' => false,
                'always_empty' => false,
                'attr' => ['autocomplete' => 'new-password', 'data-password-generator-target' => 'input'],
            ])
            ->add('roles', ChoiceType::class, [
                'label' => 'admin.members.roles',
                'choices' => array_combine($roles, $roles),
                'choice_translation_domain' => false,
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
            ->getForm();
    }

    /**
     * The password as typed: spaces are part of it.
     *
     * @param FormInterface<mixed> $form
     */
    private static function password(FormInterface $form): string
    {
        $value = $form->get('password')->getData();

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
     * @return FormInterface<mixed>
     */
    private function addForm(): FormInterface
    {
        return $this->forms->createNamedBuilder('add_member', FormType::class, null, [
            'action' => $this->generateUrl('admin_member_add'),
        ])
            ->add('email', EmailType::class, ['label' => 'admin.members.email', 'help' => 'admin.members.email_help'])
            ->getForm();
    }

    /**
     * @param list<string> $roles the choices
     *
     * @return FormInterface<mixed>
     */
    private function rolesForm(Member $member, array $roles): FormInterface
    {
        $key = self::key($member);

        return $this->forms->createNamedBuilder('roles_'.$key, FormType::class, ['roles' => array_values(array_intersect($this->roles->rolesOf($member->email), $roles))], [
            'action' => $this->generateUrl('admin_member_roles', ['key' => $key]),
        ])
            ->add('roles', ChoiceType::class, [
                'label' => 'admin.members.roles',
                'choices' => array_combine($roles, $roles),
                'choice_translation_domain' => false,
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
            ->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function removeForm(Member $member): FormInterface
    {
        $key = self::key($member);

        return $this->forms->createNamedBuilder('remove_'.$key, FormType::class, null, [
            'action' => $this->generateUrl('admin_member_remove', ['key' => $key]),
        ])->getForm();
    }

    /**
     * The roles of the workspace you hold, so may give and take.
     *
     * @return list<string>
     */
    private function grantable(): array
    {
        return array_values(array_filter(array_keys($this->roles->roles()), $this->access->canGrant(...)));
    }

    /**
     * Whether you hold everything assigned to the user in this workspace, roles and permissions
     * assigned directly alike: then you may change their roles, remove them, or add them back.
     *
     * @param string $email the account's canonical email (UserManagerInterface::canonicalEmail())
     */
    private function outranks(string $email): bool
    {
        foreach ($this->roles->assignmentsOf($email) as $item) {
            if (!$this->access->canGrant($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return FormInterface<mixed>
     */
    private function revokeForm(string $id): FormInterface
    {
        return $this->forms->createNamedBuilder('revoke_'.substr(str_replace('-', '', $id), -12), FormType::class, null, [
            'action' => $this->generateUrl('admin_member_invitation_revoke', ['id' => $id]),
        ])->getForm();
    }

    private function memberOr404(string $key): Member
    {
        foreach ($this->users->members($this->workspace->id()) as $member) {
            if (self::key($member) === $key) {
                return $member;
            }
        }

        throw $this->createNotFoundException('No such member.');
    }

    private function denyIfYourself(Member $member): void
    {
        if ($member->email === $this->yourEmail()) {
            throw $this->createAccessDeniedException('Your own roles and membership are another admin\'s to change.');
        }
    }

    private function denyUnlessAllowed(): void
    {
        if (!$this->access->canManageMembers()) {
            throw $this->createAccessDeniedException('No permission to manage the members.');
        }
    }

    private function yourEmail(): string
    {
        return $this->getUser()?->getUserIdentifier() ?? '';
    }

    private static function key(Member $member): string
    {
        return substr(hash('sha256', $member->email), 0, 12);
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function text(FormInterface $form, string $child): string
    {
        $value = $form->get($child)->getData();

        return \is_string($value) ? trim($value) : '';
    }
}
