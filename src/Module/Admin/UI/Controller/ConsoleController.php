<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Controller;

use App\Module\Access\Contract\AccessSetupInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Admin\Application\WorkspaceReset;
use App\Module\Admin\UI\InvitationMail;
use App\Module\User\Contract\Dto\Member;
use App\Module\User\Contract\Exception\UserException;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\Workflow\Contract\WorkflowUsageInterface;
use App\Shared\Mail\MailNotSent;
use App\Shared\Message\MessageTranslator;
use App\Shared\SystemLog\SystemAdminLog;
use App\Shared\SystemLog\SystemAdminOutcome;
use App\Shared\Workspace\Plan;
use App\Shared\Workspace\Plans;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\WorkspaceAdministration;
use App\Shared\Workspace\WorkspaceCreated;
use App\Shared\Workspace\WorkspaceDomains;
use App\Shared\Workspace\Workspaces;
use App\Shared\Workspace\WorkspaceSessions;
use App\Shared\Workspace\WorkspaceUrls;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The system console (docs/internal/tenant-admin-ui-plan.md, part B): its workspaces,
 * for its system admins. On its own host, in the system session (HostWorkspaceListener); every path
 * needs ROLE_SYSTEM_ADMIN (security.yaml). The counterpart of the workspace:* commands.
 *
 * A workspace's first admin, or another one, is invited: they accept the link on the workspace's host,
 * with their account or a new one, and hold the workspace's super admin role there. The system admin
 * chooses no one's password.
 */
#[Route('/console', name: 'console_')]
final class ConsoleController extends AbstractController
{
    public function __construct(
        private readonly WorkspaceAdministration $administration,
        private readonly Workspaces $workspaces,
        private readonly WorkspaceSessions $sessions,
        private readonly AccessSetupInterface $accessSetup,
        private readonly WorkspaceRolesInterface $roles,
        private readonly UserManagerInterface $users,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly SystemAdminLog $log,
        private readonly EventDispatcherInterface $events,
        #[Autowire('%app.workspace.default%')]
        private readonly string $default,
        private readonly Plans $plans,
        private readonly WorkflowUsageInterface $usage,
        private readonly InvitationMail $invitationMail,
        private readonly WorkspaceUrls $urls,
        private readonly WorkspaceDomains $domains,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('console/workspaces.html.twig', ['overview' => $this->administration->overview()]);
    }

    #[Route('/workspaces/new', name: 'workspace_new', methods: ['GET', 'POST'])]
    public function new(Request $request, MessageTranslator $messages): Response
    {
        $form = $this->forms->createNamedBuilder('new_workspace', FormType::class)
            ->add('slug', TextType::class, ['label' => 'console.slug', 'help' => 'console.slug_help'])
            ->add('name', TextType::class, ['label' => 'console.name'])
            ->add('admin_email', EmailType::class, ['label' => 'console.admin_email', 'help' => 'console.admin_email_help', 'required' => false])
            ->getForm()
            ->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $workspace = $this->administration->create(self::text($form, 'slug'), self::text($form, 'name'));
            } catch (\InvalidArgumentException $e) {
                $form->get('slug')->addError(new FormError($e->getMessage()));
            }
            if (isset($workspace)) {
                // Its permissions and super admin role, as access:sync makes them.
                $this->sessions->within($workspace, fn () => $this->accessSetup->syncAll());
                $this->log->record('workspace.created', $workspace);
                $email = self::text($form, 'admin_email');
                if ('' !== $email) {
                    $this->inviteAdmin($workspace, $email, $request, $messages);
                }
                // The system admin's workflows run on it, once the response is sent.
                $this->events->dispatch(new WorkspaceCreated($workspace));
                $this->addFlash('success', $this->translator->trans('console.created', ['%slug%' => $workspace->slug]));

                return $this->redirectToRoute('console_workspace_show', ['slug' => $workspace->slug], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('console/workspace_new.html.twig', ['form' => $form->createView()], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/workspaces/{slug}', name: 'workspace_show', methods: ['GET'])]
    public function show(string $slug, Request $request): Response
    {
        $workspace = $this->workspaceOr404($slug);
        $members = $this->users->members($workspace->id);
        // Who holds the super admin role there: read in the workspace's session, its RBAC tables.
        $admins = $this->sessions->within($workspace, fn (): array => array_values(array_filter(
            array_map(static fn (Member $member): string => $member->email, $members),
            fn (string $email): bool => \in_array(Permissions::SUPER_ADMIN_ROLE, $this->roles->rolesOf($email), true),
        )));
        $rows = [];
        foreach ($members as $member) {
            $rows[] = [
                'member' => $member,
                'admin' => \in_array($member->email, $admins, true),
                // Never on yourself: the console would lose the session doing it.
                'activation_form' => $member->email === $this->systemAdmin() ? null : $this->actionForm('activation_'.self::key($member), 'console_member_activation', $workspace, ['key' => self::key($member)])->createView(),
                'admin_form' => $this->actionForm('admin_'.self::key($member), 'console_member_admin', $workspace, ['key' => self::key($member)])->createView(),
                'remove_form' => $this->actionForm('remove_'.self::key($member), 'console_member_remove', $workspace, ['key' => self::key($member)])->createView(),
            ];
        }

        $invitations = [];
        foreach ($this->users->invitations($workspace->id) as $invitation) {
            $invitations[] = [
                'invitation' => $invitation,
                'revoke_form' => $this->actionForm('revoke_'.$invitation->id, 'console_invitation_revoke', $workspace, ['id' => $invitation->id])->createView(),
            ];
        }

        $domain = $this->domains->of($workspace);

        return $this->render('console/workspace_show.html.twig', [
            'workspace' => $workspace,
            // Its own domain, if any, and where it stands: ConsoleDomainController's section.
            'domain' => $domain,
            'domain_state' => $domain?->state($this->clock->now()),
            'rename_form' => $this->renameForm($workspace)->createView(),
            'invitations' => $invitations,
            'url' => $this->urls->ofWorkspace($workspace),
            'is_default' => $workspace->slug === $this->default,
            'rows' => $rows,
            'status_form' => $this->actionForm('status', 'console_workspace_status', $workspace)->createView(),
            'invite_form' => $this->inviteForm($workspace)->createView(),
            'delete_form' => $this->deleteForm($workspace)->createView(),
            // What a reset empties, counted on request only (?contents=1): it counts every
            // record table.
            'contents' => $request->query->getBoolean('contents') ? $this->administration->contents($workspace) : null,
            'reset_form' => $this->resetForm($workspace)->createView(),
            'plan' => $this->plans->of($workspace),
            'plan_form' => $this->planForm($workspace)->createView(),
            // Its workflow steps this month: read in its session, its rows.
            'usage' => $this->sessions->within($workspace, $this->usage->thisMonth(...)),
        ]);
    }

    /**
     * The name only: the slug is the workspace's address, which its links, invitations and
     * webhooks carry.
     */
    #[Route('/workspaces/{slug}/rename', name: 'workspace_rename', methods: ['POST'])]
    public function rename(string $slug, Request $request): Response
    {
        $workspace = $this->workspaceOr404($slug);
        $form = $this->renameForm($workspace)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $name = self::text($form, 'name');
            try {
                $this->administration->rename($workspace, $name);
                $this->log->record('workspace.renamed', $workspace, details: ['name' => $name]);
                $this->addFlash('success', $this->translator->trans('console.renamed', ['%slug%' => $workspace->slug, '%name%' => $name]));
            } catch (\InvalidArgumentException) {
                $this->log->record('workspace.renamed', $workspace, outcome: SystemAdminOutcome::Refused, details: ['name' => $name, 'reason' => 'name_invalid']);
                $this->addFlash('error', $this->translator->trans('console.name_invalid'));
            }
        }

        return $this->redirectToRoute('console_workspace_show', ['slug' => $workspace->slug], Response::HTTP_SEE_OTHER);
    }

    #[Route('/workspaces/{slug}/plan', name: 'workspace_plan', methods: ['POST'])]
    public function plan(string $slug, Request $request): Response
    {
        $workspace = $this->workspaceOr404($slug);
        $form = $this->planForm($workspace)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $plan = self::text($form, 'plan');
            $this->administration->assignPlan($workspace, $plan);
            $this->log->record('workspace.plan_changed', $workspace, details: ['plan' => $plan]);
            $this->addFlash('success', $this->translator->trans('console.plan_changed', ['%slug%' => $workspace->slug, '%plan%' => $this->plans->get($plan)->label ?? $plan]));
        }

        return $this->redirectToRoute('console_workspace_show', ['slug' => $workspace->slug], Response::HTTP_SEE_OTHER);
    }

    #[Route('/workspaces/{slug}/status', name: 'workspace_status', methods: ['POST'])]
    public function status(string $slug, Request $request): Response
    {
        $workspace = $this->workspaceOr404($slug);
        if ($this->isValidSubmission($this->actionForm('status', 'console_workspace_status', $workspace), $request)) {
            $workspace->active ? $this->administration->suspend($workspace) : $this->administration->resume($workspace);
            $this->log->record($workspace->active ? 'workspace.suspended' : 'workspace.resumed', $workspace);
            $this->addFlash('success', $this->translator->trans($workspace->active ? 'console.suspended' : 'console.resumed', ['%slug%' => $workspace->slug]));
        }

        return $this->redirectToRoute('console_workspace_show', ['slug' => $workspace->slug], Response::HTTP_SEE_OTHER);
    }

    #[Route('/workspaces/{slug}/delete', name: 'workspace_delete', methods: ['POST'])]
    public function delete(string $slug, Request $request): Response
    {
        $workspace = $this->workspaceOr404($slug);
        if ($workspace->slug === $this->default) {
            throw $this->createAccessDeniedException('The default workspace can\'t be deleted.');
        }
        $form = $this->deleteForm($workspace)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            // Irreversible: confirmed by typing the slug back, as workspace:delete.
            if (self::text($form, 'confirm') !== $workspace->slug) {
                $this->log->record('workspace.deleted', $workspace, outcome: SystemAdminOutcome::Refused, details: ['reason' => 'not_confirmed']);
                $this->addFlash('error', $this->translator->trans('console.not_confirmed'));

                return $this->redirectToRoute('console_workspace_show', ['slug' => $workspace->slug], Response::HTTP_SEE_OTHER);
            }
            $this->administration->delete($workspace);
            $this->log->record('workspace.deleted', $workspace);
            $this->addFlash('success', $this->translator->trans('console.deleted', ['%slug%' => $workspace->slug]));
        }

        return $this->redirectToRoute('console_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * Empties the workspace and keeps it (WorkspaceReset): irreversible, so confirmed by typing
     * the slug back, as workspace:reset. The default workspace may be reset.
     */
    #[Route('/workspaces/{slug}/reset', name: 'workspace_reset', methods: ['POST'])]
    public function reset(string $slug, Request $request, WorkspaceReset $reset): Response
    {
        $workspace = $this->workspaceOr404($slug);
        $form = $this->resetForm($workspace)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if (self::text($form, 'confirm') !== $workspace->slug) {
                $this->log->record('workspace.reset', $workspace, outcome: SystemAdminOutcome::Refused, details: ['reason' => 'not_confirmed']);
                $this->addFlash('error', $this->translator->trans('console.reset_not_confirmed'));

                return $this->redirectToRoute('console_workspace_show', ['slug' => $workspace->slug], Response::HTTP_SEE_OTHER);
            }
            $reprovision = true === $form->get('reprovision')->getData();
            $contents = $this->administration->contents($workspace);
            $result = $reset->reset($workspace, $reprovision);
            $this->log->record('workspace.reset', $workspace, details: [
                'emptied' => $contents->toArray(),
                'super_admins' => $result['super_admins'],
                'invitations_revoked' => $result['invitations_revoked'],
                'reprovision' => $reprovision,
            ]);
            $this->addFlash('success', $this->translator->trans('console.reset_done', ['%slug%' => $workspace->slug]));
        }

        return $this->redirectToRoute('console_workspace_show', ['slug' => $workspace->slug], Response::HTTP_SEE_OTHER);
    }

    #[Route('/workspaces/{slug}/invite', name: 'workspace_invite', methods: ['POST'])]
    public function invite(string $slug, Request $request, MessageTranslator $messages): Response
    {
        $workspace = $this->workspaceOr404($slug);
        $form = $this->inviteForm($workspace)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->inviteAdmin($workspace, self::text($form, 'email'), $request, $messages);
        }

        return $this->redirectToRoute('console_workspace_show', ['slug' => $workspace->slug], Response::HTTP_SEE_OTHER);
    }

    #[Route('/workspaces/{slug}/invitations/{id}/revoke', name: 'invitation_revoke', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['POST'])]
    public function revokeInvitation(string $slug, string $id, Request $request): Response
    {
        $workspace = $this->workspaceOr404($slug);
        $invitation = null;
        foreach ($this->users->invitations($workspace->id) as $pending) {
            if ($pending->id === $id) {
                $invitation = $pending;
            }
        }
        if (null === $invitation) {
            throw $this->createNotFoundException('No such invitation.');
        }
        if ($this->isValidSubmission($this->actionForm('revoke_'.$id, 'console_invitation_revoke', $workspace, ['id' => $id]), $request)
            && $this->users->revokeInvitation($workspace->id, $id)) {
            // The super admin role an invitation gave ahead of its acceptance, keyed by the email,
            // goes with it. Whoever sent it: asking whether the inviter is a system admin today
            // would leave the role behind once they are not, for the next invitation of the
            // email to hand over unseen. A member's roles are not the console's to take here.
            if (!\in_array($invitation->email, $this->users->membersOf($workspace->id), true)) {
                $this->sessions->within($workspace, function () use ($invitation): void {
                    $roles = $this->roles->rolesOf($invitation->email);
                    if (\in_array(Permissions::SUPER_ADMIN_ROLE, $roles, true)) {
                        $this->roles->setRoles($invitation->email, array_values(array_diff($roles, [Permissions::SUPER_ADMIN_ROLE])));
                    }
                });
            }
            $this->log->record('invitation.revoked', $workspace, ['email' => $invitation->email]);
            $this->addFlash('success', $this->translator->trans('admin.members.invitation_revoked'));
        }

        return $this->redirectToRoute('console_workspace_show', ['slug' => $workspace->slug], Response::HTTP_SEE_OTHER);
    }

    /**
     * Deactivates the member's account, or brings it back: in every workspace, accounts being
     * global. Not the system admin's own.
     */
    #[Route('/workspaces/{slug}/members/{key}/activation', name: 'member_activation', requirements: ['key' => '[0-9a-f]{12}'], methods: ['POST'])]
    public function toggleActivation(string $slug, string $key, Request $request, MessageTranslator $messages): Response
    {
        $workspace = $this->workspaceOr404($slug);
        $member = $this->memberOr404($workspace, $key);
        if ($member->email === $this->systemAdmin()) {
            throw $this->createAccessDeniedException('A system admin doesn\'t deactivate their own account.');
        }
        if ($this->isValidSubmission($this->actionForm('activation_'.$key, 'console_member_activation', $workspace, ['key' => $key]), $request)) {
            try {
                $member->active ? $this->users->deactivate($member->email) : $this->users->activate($member->email);
                $this->log->record($member->active ? 'account.deactivated' : 'account.activated', $workspace, ['email' => $member->email]);
                $this->addFlash('success', $this->translator->trans($member->active ? 'console.account_deactivated' : 'console.account_activated', ['%name%' => $member->displayName]));
            } catch (UserException $e) {
                $this->log->record($member->active ? 'account.deactivated' : 'account.activated', $workspace, ['email' => $member->email], SystemAdminOutcome::Refused, ['reason' => $e->text->key]);
                $this->addFlash('error', $messages->trans($e->text));
            }
        }

        return $this->redirectToRoute('console_workspace_show', ['slug' => $workspace->slug], Response::HTTP_SEE_OTHER);
    }

    #[Route('/workspaces/{slug}/members/{key}/admin', name: 'member_admin', requirements: ['key' => '[0-9a-f]{12}'], methods: ['POST'])]
    public function toggleAdmin(string $slug, string $key, Request $request): Response
    {
        $workspace = $this->workspaceOr404($slug);
        $member = $this->memberOr404($workspace, $key);
        if ($this->isValidSubmission($this->actionForm('admin_'.$key, 'console_member_admin', $workspace, ['key' => $key]), $request)) {
            $made = $this->sessions->within($workspace, function () use ($member): bool {
                // The role exists even where access:sync never ran.
                $this->accessSetup->syncAll();
                $roles = $this->roles->rolesOf($member->email);
                $admin = \in_array(Permissions::SUPER_ADMIN_ROLE, $roles, true);
                $this->roles->setRoles($member->email, $admin
                    ? array_values(array_diff($roles, [Permissions::SUPER_ADMIN_ROLE]))
                    : [...$roles, Permissions::SUPER_ADMIN_ROLE]);

                return !$admin;
            });
            $this->log->record($made ? 'member.super_admin_given' : 'member.super_admin_taken', $workspace, ['email' => $member->email]);
        }

        return $this->redirectToRoute('console_workspace_show', ['slug' => $workspace->slug], Response::HTTP_SEE_OTHER);
    }

    #[Route('/workspaces/{slug}/members/{key}/remove', name: 'member_remove', requirements: ['key' => '[0-9a-f]{12}'], methods: ['POST'])]
    public function removeMember(string $slug, string $key, Request $request): Response
    {
        $workspace = $this->workspaceOr404($slug);
        $member = $this->memberOr404($workspace, $key);
        if ($this->isValidSubmission($this->actionForm('remove_'.$key, 'console_member_remove', $workspace, ['key' => $key]), $request)) {
            $this->users->removeFromWorkspace($member->email, $workspace->id);
            $this->log->record('member.removed', $workspace, ['email' => $member->email]);
            $this->addFlash('success', $this->translator->trans('admin.members.removed', ['%name%' => $member->displayName]));
        }

        return $this->redirectToRoute('console_workspace_show', ['slug' => $workspace->slug], Response::HTTP_SEE_OTHER);
    }

    /**
     * An admin of the workspace, invited: they hold its super admin role once they accept.
     */
    private function inviteAdmin(Workspace $workspace, string $email, Request $request, MessageTranslator $messages): void
    {
        $email = $this->users->canonicalEmail($email) ?? mb_strtolower(trim($email));
        if (!$this->invitationMail->allow($this->systemAdmin())) {
            $this->log->record('admin.invited', $workspace, ['email' => $email], SystemAdminOutcome::Refused, ['reason' => 'invitation_limit']);
            $this->addFlash('error', $this->translator->trans('admin.members.invitation_limit'));

            return;
        }
        try {
            // The system admin is above every admin: their invitation replaces a pending one.
            $token = $this->users->invite($email, $workspace->id, $this->systemAdmin(), true, true);
        } catch (UserException $e) {
            $this->log->record('admin.invited', $workspace, ['email' => $email], SystemAdminOutcome::Refused, ['reason' => $e->text->key]);
            $this->addFlash('error', $messages->trans($e->text));

            return;
        }
        // The role is keyed by the email: theirs as soon as they accept, with an account or a new one.
        $this->sessions->within($workspace, function () use ($email): void {
            // The role exists even where access:sync never ran.
            $this->accessSetup->syncAll();
            $this->roles->setRoles($email, array_values(array_unique([...$this->roles->rolesOf($email), Permissions::SUPER_ADMIN_ROLE])));
        });
        $this->log->record('admin.invited', $workspace, ['email' => $email]);
        // The link is shown once whatever the email does: for an address that receives no mail.
        $this->addFlash('invitation', $this->invitationMail->link($workspace, $token));
        try {
            $this->invitationMail->send($workspace, $email, $token, $this->systemAdmin(), $request->getLocale());
            $this->addFlash('success', $this->translator->trans('admin.members.invited', ['%email%' => $email]));
        } catch (MailNotSent) {
            // Invited all the same (the link is on the page): the email alone failed.
            $this->log->record('admin.invitation_email', $workspace, ['email' => $email], SystemAdminOutcome::Failed);
            $this->addFlash('error', $this->translator->trans('admin.members.invitation_not_sent', ['%email%' => $email]));
        }
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return FormInterface<mixed>
     */
    private function actionForm(string $name, string $route, Workspace $workspace, array $parameters = []): FormInterface
    {
        return $this->forms->createNamedBuilder($name, FormType::class, null, [
            'action' => $this->generateUrl($route, ['slug' => $workspace->slug, ...$parameters]),
        ])->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function inviteForm(Workspace $workspace): FormInterface
    {
        return $this->forms->createNamedBuilder('invite_admin', FormType::class, null, [
            'action' => $this->generateUrl('console_workspace_invite', ['slug' => $workspace->slug]),
        ])->add('email', EmailType::class, ['label' => 'admin.members.email'])->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function renameForm(Workspace $workspace): FormInterface
    {
        return $this->forms->createNamedBuilder('rename_workspace', FormType::class, ['name' => $workspace->name], [
            'action' => $this->generateUrl('console_workspace_rename', ['slug' => $workspace->slug]),
        ])->add('name', TextType::class, ['label' => 'console.name', 'attr' => ['maxlength' => 255]])->getForm();
    }

    /**
     * The plans to choose from, the workspace's own selected.
     *
     * @return FormInterface<mixed>
     */
    private function planForm(Workspace $workspace): FormInterface
    {
        return $this->forms->createNamedBuilder('workspace_plan', FormType::class, ['plan' => $this->plans->of($workspace)->name], [
            'action' => $this->generateUrl('console_workspace_plan', ['slug' => $workspace->slug]),
        ])->add('plan', ChoiceType::class, [
            'label' => 'console.plan',
            'choices' => array_combine(
                array_map(static fn (Plan $plan): string => \sprintf('%s (%s)', $plan->label, null === $plan->workflowStepsPerMonth ? '∞' : number_format($plan->workflowStepsPerMonth, 0, '', ' ')), $this->plans->all()),
                array_keys($this->plans->all()),
            ),
            'choice_translation_domain' => false,
        ])->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function deleteForm(Workspace $workspace): FormInterface
    {
        return $this->forms->createNamedBuilder('delete_workspace', FormType::class, null, [
            'action' => $this->generateUrl('console_workspace_delete', ['slug' => $workspace->slug]),
        ])->add('confirm', TextType::class, ['label' => 'console.confirm', 'help' => 'console.confirm_help'])->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function resetForm(Workspace $workspace): FormInterface
    {
        return $this->forms->createNamedBuilder('reset_workspace', FormType::class, null, [
            'action' => $this->generateUrl('console_workspace_reset', ['slug' => $workspace->slug]),
        ])
            ->add('reprovision', CheckboxType::class, ['label' => 'console.reset_reprovision', 'help' => 'console.reset_reprovision_help', 'required' => false])
            ->add('confirm', TextType::class, ['label' => 'console.confirm', 'help' => 'console.confirm_help'])
            ->getForm();
    }

    private function workspaceOr404(string $slug): Workspace
    {
        return $this->workspaces->bySlug($slug) ?? throw $this->createNotFoundException(\sprintf('No workspace "%s".', $slug));
    }

    private function memberOr404(Workspace $workspace, string $key): Member
    {
        foreach ($this->users->members($workspace->id) as $member) {
            if (self::key($member) === $key) {
                return $member;
            }
        }

        throw $this->createNotFoundException('No such member.');
    }

    private function systemAdmin(): string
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

    /**
     * Submitted, and valid: its CSRF token checked. An action of the console runs on nothing less.
     *
     * @param FormInterface<mixed> $form
     */
    private function isValidSubmission(FormInterface $form, Request $request): bool
    {
        $form->handleRequest($request);

        return $form->isSubmitted() && $form->isValid();
    }
}
